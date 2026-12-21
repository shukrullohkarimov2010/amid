<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;

/**
 * Проверка уточнения кодом: переспрашивать имеет смысл, только если варианты дают разные числа.
 *
 * Вместе с вариантами модель присылает готовый SQL на каждый (`option_sql`). Код считает их быстрыми запросами и сравнивает первую строку:
 * если все числа различаются не больше чем на `sqlchat.clarify_tolerance`, спрашивать не о чем, и ответ даётся по первому варианту с оговоркой.
 * Не удалось посчитать или посчитанное различается — уточнение остаётся: решает не догадка, а цифры.
 */
final class ClarificationReview
{
    /** Сколько вариантов считать. */
    private const MAX_OPTIONS = 3;

    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * Замечание модели, если уточнению не хватает проверяемых вариантов; null — проверять можно.
     */
    public function correction(SqlPlan $plan): ?string
    {
        $options = $plan->clarification['options'] ?? [];

        if (count($options) < 2) {
            return 'Уточнение с одним вариантом или без вариантов не принимается: не переспрашивай, ответь запросом sql с допущением и назови его в lead и assumptions.';
        }

        if (count($plan->clarification['sql'] ?? []) < 2) {
            return 'Перед уточнением код проверяет, что варианты дают разные числа. В clarification добавь option_sql: готовый SELECT на каждый вариант, в том же порядке (период, отборы и показатель — как в варианте). Если ответить можно с разумным допущением — ответь запросом sql и назови допущение в lead.';
        }

        return null;
    }

    /**
     * Различаются ли варианты. null — проверить не удалось, и уточнение показывается как есть.
     *
     * @return array{significant: bool, first_sql: string, values: list<string>}|null
     */
    public function compare(SqlPlan $plan, ?AccessScope $scope): ?array
    {
        $queries = array_slice($plan->clarification['sql'] ?? [], 0, self::MAX_OPTIONS);

        if (count($queries) < 2) {
            return null;
        }

        $rows = [];
        $validated = [];

        foreach ($queries as $sql) {
            try {
                $validated[] = $checked = $this->validator->validate($sql);
                $result = $this->executor->run($checked, $scope);
            } catch (\Throwable) {
                return null;
            }

            $rows[] = $this->headline($result);
        }

        // Без чисел в первой строке сравнивать нечего: уточнение остаётся.
        if (in_array([], $rows, true)) {
            return null;
        }

        $first = $rows[0];
        $significant = false;

        foreach (array_slice($rows, 1) as $other) {
            if (array_keys($other) !== array_keys($first)) {
                $significant = true;

                break;
            }

            foreach ($first as $column => $value) {
                if ($this->differs($value, $other[$column])) {
                    $significant = true;

                    break 2;
                }
            }
        }

        return [
            'significant' => $significant,
            'first_sql' => $validated[0]->sql,
            'values' => array_map(static fn (array $row): string => implode('; ', array_map(static fn (float $value): string => (string) $value, $row)), $rows),
        ];
    }

    /**
     * Числа первой строки результата по именам колонок; пустой результат — пустой ряд.
     *
     * @return array<string, float>
     */
    private function headline(SqlResult $result): array
    {
        $headline = [];

        foreach ($result->rows[0] ?? [] as $column => $value) {
            if (is_numeric($value)) {
                $headline[(string) $column] = (float) $value;
            }
        }

        return $headline;
    }

    private function differs(float $first, float $second): bool
    {
        $scale = max(abs($first), abs($second));

        return $scale > 0.0 && abs($first - $second) / $scale > (float) config('sqlchat.clarify_tolerance', 0.02);
    }
}
