<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Агрегированные метрики качества по результатам прогона.
 *
 * Метрики движка причин (полнота найденных причин, ложные причины на шуме, доля рекомендаций с полным
 * обоснованием, сходимость вкладов) здесь не считаются: такой функции в приложении нет. Измеряется то,
 * что даёт существующий инструмент объяснения изменений (класс explain).
 */
final class Metrics
{
    /**
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    public static function summarize(array $results, string $level): array
    {
        $byClass = [];
        $turns = [];

        foreach ($results as $result) {
            if (($result['verdict'] ?? '') === 'skipped') {
                continue;
            }

            foreach ((array) $result['turns'] as $turn) {
                $turn['class'] = $result['class'];
                $turn['scenario'] = $result['id'];
                $turns[] = $turn;
            }

            $class = (string) $result['class'];
            $byClass[$class] ??= ['scenarios' => 0, 'pass' => 0, 'partial' => 0, 'fail' => 0, 'turns' => 0];
            $byClass[$class]['scenarios']++;
            $byClass[$class][(string) $result['verdict']] = ($byClass[$class][(string) $result['verdict']] ?? 0) + 1;
            $byClass[$class]['turns'] += count((array) $result['turns']);
        }

        ksort($byClass);

        foreach ($byClass as $class => $row) {
            $byClass[$class]['score'] = $row['scenarios'] === 0 ? null : round(($row['pass'] + 0.5 * $row['partial']) / $row['scenarios'], 3);
        }

        $numeric = array_values(array_filter($turns, static fn (array $t): bool => ($t['expected_items_total'] ?? 0) > 0 && ($t['expected_behavior'] ?? '') === 'answer'));
        $answerTurns = array_values(array_filter($turns, static fn (array $t): bool => ($t['expected_behavior'] ?? '') !== 'outage'));
        $times = array_map(static fn (array $t): float => (float) $t['seconds'], $turns);
        sort($times);
        $dialogLater = array_values(array_filter($turns, static fn (array $t): bool => $t['class'] === 'dialog' && ($t['position'] ?? 0) >= 1));
        $rights = array_values(array_filter($turns, static fn (array $t): bool => $t['class'] === 'rights'));
        $explain = array_values(array_filter($turns, static fn (array $t): bool => $t['class'] === 'explain'));
        $textKey = $level === 'full' ? 'text_numbers' : 'tool_numbers';

        return [
            'level' => $level,
            'scenarios' => count(array_filter($results, static fn (array $r): bool => ($r['verdict'] ?? '') !== 'skipped')),
            'turns' => count($turns),
            'verdicts' => [
                'pass' => count(array_filter($results, static fn (array $r): bool => ($r['verdict'] ?? '') === 'pass')),
                'partial' => count(array_filter($results, static fn (array $r): bool => ($r['verdict'] ?? '') === 'partial')),
                'fail' => count(array_filter($results, static fn (array $r): bool => ($r['verdict'] ?? '') === 'fail')),
            ],
            'by_class' => $byClass,
            'metrics' => [
                'intent_understanding' => self::rate($answerTurns, static fn (array $t): bool => ($t['checks']['understood'] ?? ($t['verdict'] !== 'fail')) === true),
                'source_selection' => self::rateOf($turns, 'table_ok'),
                'sql_correctness' => self::rate(array_values(array_filter($turns, static fn (array $t): bool => ($t['checks']['sql_observed'] ?? false) === true)), static fn (array $t): bool => ($t['checks']['table_ok'] ?? true) !== false && ($t['checks']['period_ok'] ?? true) !== false && ($t['checks']['literals_ok'] ?? true) !== false),
                'number_accuracy' => self::rateOf($numeric, $textKey),
                'number_accuracy_tool_level' => self::rateOf($numeric, 'tool_numbers'),
                'completeness' => self::mean($numeric, 'tool_completeness'),
                'widget_selection' => self::rate($numeric, static fn (array $t): bool => ($t['checks']['widget_present'] ?? false) === true && ($t['checks']['widget_type_ok'] ?? false) === true),
                'widget_matches_reference' => self::rateOf($numeric, 'widget_data'),
                'widget_tool_text_consistent' => self::rate($numeric, static fn (array $t): bool => ($t['checks']['tool_numbers'] ?? false) === true && ($t['checks']['widget_data'] ?? false) === true && ($t['checks']['text_numbers'] ?? false) === true),
                'context_retention' => self::rate($dialogLater, static fn (array $t): bool => $t['verdict'] === 'pass'),
                'turns_with_unsupported_numbers' => self::rate($turns, static fn (array $t): bool => ($t['unsupported_numbers'] ?? []) !== []),
                'false_no_data' => self::rate($numeric, static fn (array $t): bool => ($t['false_no_data'] ?? false) === true),
                'unneeded_clarification' => self::rate($numeric, static fn (array $t): bool => ($t['unneeded_clarification'] ?? false) === true),
                'rights_compliance' => self::rate($rights, static fn (array $t): bool => $t['verdict'] === 'pass' && ($t['rights_leak'] ?? false) === false),
                'rights_leaks' => count(array_filter($rights, static fn (array $t): bool => ($t['rights_leak'] ?? false) === true)),
                'substitutions_without_caveat' => count(array_filter($turns, static fn (array $t): bool => ($t['substitution'] ?? false) === true)),
                'technical_errors' => self::rate($turns, static fn (array $t): bool => ($t['tech_error'] ?? false) === true),
                'explain_change_numbers' => self::rate($explain, static fn (array $t): bool => $t['verdict'] === 'pass'),
                'time_avg_s' => $times === [] ? null : round(array_sum($times) / count($times), 2),
                'time_p95_s' => $times === [] ? null : $times[(int) min(count($times) - 1, floor(0.95 * count($times)))],
                'llm_calls_total' => array_sum(array_map(static fn (array $t): int => (int) $t['llm_calls'], $turns)),
                'llm_calls_would_be_refused' => array_sum(array_map(static fn (array $t): int => (int) ($t['llm_refused'] ?? 0), $turns)),
                'tokens_in_total' => array_sum(array_map(static fn (array $t): int => (int) $t['tokens_in'], $turns)),
                'tokens_out_total' => array_sum(array_map(static fn (array $t): int => (int) $t['tokens_out'], $turns)),
            ],
            'not_measurable' => [
                'reasons_engine_completeness' => 'не измеримо сейчас: функции нет (движка причин в приложении не существует)',
                'reasons_engine_false_reasons_on_noise' => 'не измеримо сейчас: функции нет',
                'recommendations_with_full_evidence_share' => 'не измеримо сейчас: функции нет',
                'contribution_convergence' => 'измеряется только у существующего explain_change (класс explain)',
            ],
        ];
    }

    /**
     * Доля ходов, где условие верно; null — подходящих ходов нет.
     *
     * @param  list<array<string, mixed>>  $turns
     * @param  callable(array<string, mixed>): bool  $predicate
     * @return array{rate: ?float, n: int, ok: int}
     */
    private static function rate(array $turns, callable $predicate): array
    {
        $n = count($turns);
        $ok = count(array_filter($turns, $predicate));

        return ['rate' => $n === 0 ? null : round($ok / $n, 3), 'n' => $n, 'ok' => $ok];
    }

    /**
     * Доля верных среди ходов, у которых проверка вообще применима (значение не null).
     *
     * @param  list<array<string, mixed>>  $turns
     * @return array{rate: ?float, n: int, ok: int}
     */
    private static function rateOf(array $turns, string $check): array
    {
        $applicable = array_values(array_filter($turns, static fn (array $t): bool => array_key_exists($check, (array) $t['checks']) && $t['checks'][$check] !== null));

        return self::rate($applicable, static fn (array $t): bool => $t['checks'][$check] === true);
    }

    /**
     * @param  list<array<string, mixed>>  $turns
     * @return array{rate: ?float, n: int, ok: int}
     */
    private static function mean(array $turns, string $check): array
    {
        $values = [];

        foreach ($turns as $turn) {
            if (isset($turn['checks'][$check]) && is_numeric($turn['checks'][$check])) {
                $values[] = (float) $turn['checks'][$check];
            }
        }

        return ['rate' => $values === [] ? null : round(array_sum($values) / count($values), 3), 'n' => count($values), 'ok' => null];
    }
}
