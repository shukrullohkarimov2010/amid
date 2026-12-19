<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use Generator;

/**
 * Цикл ответа: планировщик пишет запрос, валидатор и исполнитель его проверяют, и ошибка один раз за попытку
 * возвращается модели текстом (не больше `chat.sql.max_fixes` исправлений).
 *
 * Сбой самой модели или витрины (`LlmConnectionException`, `DataSourceUnavailableException`) здесь не ловится:
 * это отказ источника, а не ошибка запроса, и отвечает на него вызывающий код.
 */
final class SqlRunLoop
{
    public function __construct(
        private readonly SqlPlanner $planner,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
        private readonly SemanticCatalog $catalog,
        private readonly ?DiagnosesEmptyResults $diagnostics = null,
    ) {}

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlRun>
     */
    public function run(SqlPlanRequest $request, ?AccessScope $scope): Generator
    {
        $maxFixes = min(2, max(0, (int) config('chat.sql.max_fixes', 2)));
        $corrections = [];
        $problems = [];
        $plan = null;
        $lastError = null;

        for ($attempt = 0; $attempt <= $maxFixes; $attempt++) {
            $final = $attempt === $maxFixes;

            yield ['id' => 'plan', 'title' => $attempt === 0 ? 'Составляю запрос к данным' : 'Исправляю запрос', 'status' => 'running'];

            $raw = $this->planner->raw($request, $corrections);

            try {
                $plan = SqlPlanner::parse($raw);
                if ($plan->forecast === null && $plan->clarification === null && $attempt === 0 && ! $final
                    && preg_match('/\b(?:прогноз\p{L}*|спрогноз\p{L}*|forecast\w*)\b/iu', $request->question)
                    && ($plan->hasQuery() || ($plan->refusal['kind'] ?? null) === SqlPlan::REFUSAL_FORECAST)) {
                    throw new PlanFormatException('В вопросе упомянут прогноз. Если запрошена оценка продаж, верни forecast с будущими датами и period для фактов. Для неподдерживаемой оценки сохрани SQL фактической части. Если прогноз не нужен, повтори исходный план.');
                }
            } catch (PlanFormatException $e) {
                $lastError = $e->getMessage();
                $problems[] = ['kind' => 'format', 'error' => $lastError];
                $corrections[] = ['raw' => $raw, 'error' => $lastError];

                continue;
            }

            yield ['id' => 'plan', 'title' => 'Запрос составлен', 'status' => 'done'];

            if (! $plan->hasQuery()) {
                return new SqlRun($plan, problems: $problems);
            }

            $errors = [];
            $validated = null;

            try {
                $validated = $this->validator->validate((string) $plan->sql);
            } catch (UnsafeSqlException $e) {
                $errors[] = ['kind' => 'validation', 'error' => $e->getMessage()];
            }

            $periodError = SqlPeriod::mismatch($plan, $request->periodOverride);

            if ($periodError !== null) {
                if ($final && ! $periodError['hard']) {
                    $plan = $plan->withPeriod(SqlPeriod::derivedFrom((string) $plan->sql));
                } else {
                    $errors[] = ['kind' => 'period', 'error' => $periodError['message']];
                }
            }

            if ($errors === [] && $validated !== null) {
                if ($scope?->isRestricted()) {
                    $this->catalog->withClause($validated->views, $scope);
                }
                $absent = $this->absentWindow($plan, $validated);

                if ($absent !== null) {
                    return new SqlRun($plan, $validated, absent: $absent, problems: $problems);
                }

                yield ['id' => 'fetch', 'title' => 'Выполняю запрос', 'status' => 'running'];

                try {
                    $result = $this->executor->run($validated, $scope);
                } catch (SqlExecutionException $e) {
                    yield ['id' => 'fetch', 'title' => 'Запрос не выполнился', 'status' => 'failed'];
                    $errors[] = ['kind' => 'execution', 'error' => $e->getMessage()];
                    $result = null;
                }

                if ($result !== null) {
                    yield ['id' => 'fetch', 'title' => 'Данные получены', 'status' => 'done'];

                    return new SqlRun($plan, $validated, $result, $this->diagnose($validated, $result, $scope), problems: $problems);
                }
            }

            $lastError = implode(' ', array_column($errors, 'error'));
            array_push($problems, ...$errors);
            $corrections[] = ['raw' => $raw, 'error' => $lastError];
        }

        return new SqlRun($plan ?? new SqlPlan('', null, null, [], [], [], null, null), failure: $lastError ?? 'ответ модели не принят', problems: $problems);
    }

    /**
     * Запрошенное окно целиком позже последнего загруженного дня всех представлений запроса, у которых есть дата.
     *
     * @return array{start: string, end: string, last: string}|null
     */
    private function absentWindow(SqlPlan $plan, ValidatedSql $validated): ?array
    {
        if ($plan->period === null) {
            return null;
        }

        $last = null;

        foreach ($validated->views as $view) {
            $date = $this->catalog->dataWindow($view)['last_date'] ?? null;

            if ($date !== null) {
                $last = $last === null ? $date : max($last, $date);
            }
        }

        if ($last === null || $plan->period['start'] <= $last) {
            return null;
        }

        return ['start' => $plan->period['start'], 'end' => $plan->period['end'], 'last' => $last];
    }

    /**
     * @return list<string>
     */
    private function diagnose(ValidatedSql $validated, SqlResult $result, ?AccessScope $scope): array
    {
        if ($this->diagnostics === null || (! $result->isEmpty() && ! self::isZero($result))) {
            return [];
        }

        return $this->diagnostics->diagnose($validated, $result, $scope);
    }

    /**
     * Все числа результата — нули (и хотя бы одно число есть): итог «0» без единой строки-основания.
     */
    public static function isZero(SqlResult $result): bool
    {
        $numbers = 0;

        foreach ($result->rows as $row) {
            foreach ($row as $value) {
                if (is_numeric($value)) {
                    $numbers++;

                    if ((float) $value !== 0.0) {
                        return false;
                    }
                }
            }
        }

        return $numbers > 0;
    }
}
