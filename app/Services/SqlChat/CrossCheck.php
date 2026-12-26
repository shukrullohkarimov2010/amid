<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Независимый второй расчёт: тот же вопрос решается заново, и числа двух запросов сравниваются.
 *
 * Не зависит от формулировки и от темы вопроса: ошибка одного запроса (не тот период, отбор или показатель) обычно не
 * повторяется во втором, и расхождение видно по самим числам. Оба расчёта делает модель, поэтому совпадение не доказывает
 * правоту, а расхождение — повод переписать запрос. Сбой второго расчёта на ответ не влияет.
 */
final class CrossCheck
{
    private const HINT = 'Это независимая перепроверка. Реши вопрос заново, с нуля: особенно внимательно выбери период, отборы, единицы и то, что именно спрошено.';

    /** Колонки, по значениям которых расчёты не сравнивают: идентификаторы, коды, номера и порядковые места. */
    private const NOT_MEASURES = '/(?:^|_)(?:id|sku|code|barcode|number|rank|place|position|rn|hour|weekday|month|year|day)(?:_|$)|^matches_total$/i';

    private const COMPARED_ROWS = 5;

    /** Второй расчёт с известной ошибкой один раз исправляется: иначе сравнивать было бы не с чем. */
    private const ATTEMPTS = 2;

    public function __construct(
        private readonly SqlPlanner $planner,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('chat.sql.cross_check', true);
    }

    /**
     * Второй расчёт того же вопроса; null — проверка выключена или второй запрос не получился.
     *
     * @param  (Closure(SqlPlan, ValidatedSql): list<string>)|null  $objections  те же проверки кодом, что и у основного запроса
     * @return array{sql: string, result: SqlResult}|null
     */
    public function second(SqlPlanRequest $request, ?AccessScope $scope, ?Closure $objections = null): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $corrections = [];

        try {
            for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
                $raw = $this->planner->raw($request, $corrections, self::HINT);
                $plan = SqlPlanner::parse($raw);

                if (! $plan->hasQuery()) {
                    return null;
                }

                $validated = $this->validator->validate((string) $plan->sql);
                $found = $objections === null ? [] : $objections($plan, $validated);

                if ($found === []) {
                    $result = $this->executor->run($validated, $scope);
                    $missing = (new QuestionConstraints($request->question))->missingMeasures(count($result->rows), count($result->columns));
                    if ($missing === null) {
                        return $result->isEmpty() ? null : ['sql' => (string) $plan->sql, 'result' => $result];
                    }
                    $found[] = $missing;
                }

                $corrections[] = ['raw' => $raw, 'error' => implode(' ', $found)];
            }
        } catch (Throwable $e) {
            Log::info('SQL-чат: второй расчёт не получен', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /** null — разные разрезы или неполные данные, подтвердить все значения нельзя. */
    public static function agree(SqlResult $first, SqlResult $second): ?bool
    {
        if ($first->truncated || $second->truncated || $first->isEmpty() || $second->isEmpty()
            || count($first->columns) !== count($second->columns)) {
            return null;
        }
        $left = self::measures($first);
        $right = self::measures($second);
        if ($left === [] || count($left) !== count($right)) {
            return null;
        }
        if (count($first->rows) !== count($second->rows)) {
            return false;
        }

        $labels = array_values(array_diff($first->columns, $left));
        $otherLabels = array_values(array_diff($second->columns, $right));
        $otherLabels = self::aligned($labels, $otherLabels);
        $right = self::aligned($left, $right);
        $a = self::groupedRows($first, $labels, $left);
        $b = self::groupedRows($second, $otherLabels, $right);
        foreach ($a as $key => $rows) {
            if (! isset($b[$key]) || count($rows) !== count($b[$key])) {
                return false;
            }
            foreach ($rows as $index => $values) {
                foreach ($values as $position => $value) {
                    $other = $b[$key][$index][$position];
                    if (($value === null) !== ($other === null) || abs((float) $value - (float) $other) > 0.00500001) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Замечание планировщику: что получилось вторым способом.
     */
    public static function complaint(string $sql, SqlResult $second): string
    {
        $rows = array_map(
            static fn (array $row): string => implode(' | ', array_map(static fn (mixed $value): string => (string) $value, $row)),
            array_slice($second->rows, 0, self::COMPARED_ROWS),
        );

        return 'Независимый второй расчёт того же вопроса дал другие числа. Его запрос: '.preg_replace('/\s+/u', ' ', $sql)
            .' Колонки: '.implode(' | ', $second->columns).'. Первые строки: '.implode('; ', $rows)
            .'. Сравни оба подхода (период, отборы, единицы, что именно считается) и верни план, который точно отвечает на вопрос. Если первый запрос был верен, повтори его без изменений.';
    }

    /**
     * @return list<string> числовые колонки без номеров и идентификаторов
     */
    private static function measures(SqlResult $result): array
    {
        $measures = [];

        foreach ($result->columns as $name) {
            $cells = array_values(array_filter(array_column($result->rows, $name), static fn (mixed $cell): bool => $cell !== null));

            if ($cells === [] || preg_match(self::NOT_MEASURES, $name) === 1 || array_filter($cells, static fn (mixed $cell): bool => ! is_numeric($cell)) !== []) {
                continue;
            }

            $measures[] = $name;
        }

        return $measures;
    }

    /**
     * @param  list<string>  $expected
     * @param  list<string>  $actual
     * @return list<string>
     */
    private static function aligned(array $expected, array $actual): array
    {
        $remaining = array_values(array_diff($actual, $expected));
        $aligned = [];
        foreach ($expected as $column) {
            $aligned[] = in_array($column, $actual, true) ? $column : array_shift($remaining);
        }

        return $aligned;
    }

    /**
     * @param  list<string>  $labels
     * @param  list<string>  $measures
     * @return array<string, list<list<float|null>>>
     */
    private static function groupedRows(SqlResult $result, array $labels, array $measures): array
    {
        $groups = [];
        foreach ($result->rows as $row) {
            $key = serialize(array_map(static fn (string $name): ?string => isset($row[$name]) ? (string) $row[$name] : null, $labels));
            $groups[$key][] = array_map(static fn (string $name): ?float => isset($row[$name]) ? (float) $row[$name] : null, $measures);
        }
        foreach ($groups as $key => $values) {
            sort($groups[$key]);
        }

        return $groups;
    }
}
