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

                    return $result->isEmpty() ? null : ['sql' => (string) $plan->sql, 'result' => $result];
                }

                $corrections[] = ['raw' => $raw, 'error' => implode(' ', $found)];
            }
        } catch (Throwable $e) {
            Log::info('SQL-чат: второй расчёт не получен', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Сходятся ли числа двух расчётов. Колонки и строки у них называются и идут по-разному, поэтому сравниваются значения:
     * главная величина одного расчёта должна найтись в другом (или совпасть их итоги) — хотя бы в одну из сторон.
     */
    public static function agree(SqlResult $first, SqlResult $second): bool
    {
        return self::covered($first, $second) || self::covered($second, $first);
    }

    private static function covered(SqlResult $first, SqlResult $second): bool
    {
        $measures = self::measures($first);

        if ($measures === []) {
            return true;
        }

        $others = self::values($second);
        $totals = array_map(static fn (array $column): float => array_sum($column), self::measures($second));
        $main = array_values($measures)[0];
        $checked = array_slice($main, 0, self::COMPARED_ROWS);
        $found = count(array_filter($checked, static fn (float $value): bool => self::contains($others, $value)));

        return $found >= (int) ceil(0.8 * count($checked))
            || self::contains([...$others, ...array_values($totals)], array_sum($main));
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
     * @return array<string, list<float>> числовые колонки без номеров и идентификаторов
     */
    private static function measures(SqlResult $result): array
    {
        $measures = [];

        foreach ($result->columns as $name) {
            $cells = array_values(array_filter(array_column($result->rows, $name), static fn (mixed $cell): bool => $cell !== null));

            if ($cells === [] || preg_match(self::NOT_MEASURES, $name) === 1 || array_filter($cells, static fn (mixed $cell): bool => ! is_numeric($cell)) !== []) {
                continue;
            }

            $measures[$name] = array_map('floatval', $cells);
        }

        return $measures;
    }

    /**
     * @return list<float>
     */
    private static function values(SqlResult $result): array
    {
        $values = [];

        foreach ($result->rows as $row) {
            foreach ($row as $cell) {
                if (is_numeric($cell)) {
                    $values[] = (float) $cell;
                }
            }
        }

        return $values;
    }

    /**
     * @param  list<float>  $values
     */
    private static function contains(array $values, float $wanted): bool
    {
        $tolerance = max(0.01, 0.005 * abs($wanted));

        foreach ($values as $value) {
            if (abs($value - $wanted) <= $tolerance) {
                return true;
            }
        }

        return false;
    }
}
