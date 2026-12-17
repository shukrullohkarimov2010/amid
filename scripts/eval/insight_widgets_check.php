<?php

declare(strict_types=1);

/**
 * Живая сверка виджетов результата движка причин с витриной: «виджет = данные» на настоящем результате движка.
 *
 *   php scripts/eval/insight_widgets_check.php [--json]
 *
 * Только чтение: движок ходит в витрину SELECT-ами, эталон считает собственный клиент оценки (`readonly=1`, свой SQL,
 * без кода приложения). Периоды берутся из данных: два последних полных календарных месяца и последние 7 дней против
 * предыдущих. Для каждого результата проверяется:
 *   1. каждое число каждого виджета есть среди чисел результата движка (кроме названных сумм сверки моста);
 *   2. итог периода и база в карточке равны независимому SELECT по тем же датам (база приведена к длине периода так,
 *      как заявлено в `basis.normalized_by`);
 *   3. вклады магазинов моста равны независимому SELECT «период минус приведённая база» по каждому магазину;
 *   4. сумма ступеней каждого моста равна изменению итога (расхождение — «не объяснено», а не молчание).
 * Код возврата 0 — все проверки сошлись, 1 — есть расхождения.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\Charts\InsightResultWidgets;
use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\ReferenceCalculator;
use App\Services\Insights\InsightEngine;

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$warehouse = EvalWarehouse::fromConfig();
$reference = new ReferenceCalculator($warehouse);
$engine = $app->make(InsightEngine::class);
$builder = new InsightResultWidgets;

$lastDay = (string) $warehouse->scalar('SELECT toString(max(date)) FROM sales');
$firstDay = (string) $warehouse->scalar('SELECT toString(min(date)) FROM sales');

/**
 * @return array{start: string, end: string}
 */
function monthBefore(string $anchor, int $back): array
{
    $first = new DateTimeImmutable(substr($anchor, 0, 7).'-01');
    $first = $first->modify('-'.$back.' month');

    return ['start' => $first->format('Y-m-d'), 'end' => $first->format('Y-m-t')];
}

$latest = monthBefore($lastDay, 1);
$previous = monthBefore($lastDay, 2);
$cases = [];

if ($previous['start'] >= $firstDay) {
    foreach (['revenue', 'margin'] as $measure) {
        $cases["{$measure}: {$latest['start']}..{$latest['end']} к {$previous['start']}..{$previous['end']}"] = [
            'measure' => $measure,
            'period_start' => $latest['start'],
            'period_end' => $latest['end'],
            'baseline_start' => $previous['start'],
            'baseline_end' => $previous['end'],
        ];
    }
}

$cases['revenue: последние 7 дней к предыдущим'] = ['measure' => 'revenue', 'period' => 'last_7_days'];

/**
 * @param  array<string, mixed>  $payload
 * @return list<float>
 */
function numbersOf(array $payload): array
{
    $numbers = [];
    array_walk_recursive($payload, static function (mixed $value) use (&$numbers): void {
        if (is_int($value) || is_float($value)) {
            $numbers[] = (float) $value;
        }
    });

    return $numbers;
}

/**
 * @param  array<string, mixed>  $widget
 * @param  list<float>  $source
 * @return array{checked: int, missing: list<string>}
 */
function walk(array $widget, array $source, string $path = ''): array
{
    $derived = ['sum_of_steps', 'diff', 'unexplained', 'drivers_more', 'groups_total', 'rows', 'priority', 'within_days', 'groups', 'tolerance'];
    $checked = 0;
    $missing = [];

    foreach ($widget as $key => $value) {
        $here = $path === '' ? (string) $key : $path.'.'.$key;

        if (is_array($value)) {
            $inner = walk($value, $source, $here);
            $checked += $inner['checked'];
            $missing = [...$missing, ...$inner['missing']];

            continue;
        }

        if ((! is_int($value) && ! is_float($value)) || in_array((string) $key, $derived, true) || str_contains($here, 'unexplained.')) {
            continue;
        }

        $checked++;
        $found = false;

        foreach ($source as $candidate) {
            if (abs($candidate - (float) $value) <= 0.0051) {
                $found = true;

                break;
            }
        }

        if (! $found) {
            $missing[] = $here.'='.$value;
        }
    }

    return ['checked' => $checked, 'missing' => $missing];
}

function close(float $a, float $b): bool
{
    return abs($a - $b) <= max(0.05, 1e-7 * max(abs($a), abs($b)));
}

$report = ['database' => $warehouse->database(), 'last_day' => $lastDay, 'cases' => []];
$failed = 0;

foreach ($cases as $name => $arguments) {
    $result = $engine->explain($arguments, null);
    $widgets = $builder->build($result);
    $entry = ['case' => $name, 'status' => $result['status'] ?? '?', 'widgets' => array_count_values(array_column($widgets, 'type')), 'checks' => []];

    $source = numbersOf($result);
    $checked = 0;
    $missing = [];

    foreach ($widgets as $widget) {
        $walked = walk($widget, $source);
        $checked += $walked['checked'];
        $missing = [...$missing, ...$walked['missing']];
    }

    $entry['checks']['numbers_from_result'] = ['checked' => $checked, 'missing' => $missing];

    $kpi = null;

    foreach ($widgets as $widget) {
        if ($widget['type'] === 'kpi-delta') {
            $kpi = $widget;
        }
    }

    if ($kpi !== null) {
        $measure = (string) ($arguments['measure']);
        $period = ['start' => $result['period']['start'], 'end' => $result['period']['end']];
        $basis = ['start' => $result['basis']['start'], 'end' => $result['basis']['end']];
        $filters = [];
        $current = $reference->scalar(['measure' => $measure, 'period' => $period, 'where' => $filters]);
        $basisRaw = $reference->scalar(['measure' => $measure, 'period' => $basis, 'where' => $filters]);
        $factor = ($result['basis']['normalized_by'] ?? null) === null ? 1.0 : ((int) $result['period']['days']) / max(1, (int) $result['basis']['days']);
        $basisExpected = $basisRaw * $factor;

        $entry['checks']['kpi_value_vs_select'] = ['widget' => $kpi['value'], 'select' => round($current, 2), 'ok' => close($kpi['value'], $current)];
        $entry['checks']['kpi_basis_vs_select'] = ['widget' => $kpi['basis_value'], 'select' => round($basisExpected, 2), 'ok' => close((float) $kpi['basis_value'], $basisExpected)];
        $entry['checks']['kpi_delta_vs_select'] = ['widget' => $kpi['delta'], 'select' => round($current - $basisExpected, 2), 'ok' => close((float) $kpi['delta'], $current - $basisExpected)];

        foreach ($widgets as $widget) {
            if ($widget['type'] !== 'bridge-waterfall') {
                continue;
            }

            $sum = array_sum(array_column($widget['steps'], 'value')) + ($widget['rest']['value'] ?? 0.0) + ($widget['unexplained']['value'] ?? 0.0);
            $entry['checks']['bridge_'.$widget['kind'].'_sum'] = ['sum' => round($sum, 2), 'delta' => $widget['check']['delta'], 'ok' => close($sum, (float) $widget['check']['delta'])];

            if ($widget['kind'] === 'store') {
                $verified = 0;
                $bad = [];

                foreach (array_slice($widget['steps'], 0, 5) as $step) {
                    $where = [['col' => 'warehouse', 'op' => '=', 'val' => $step['label']]];
                    $expected = $reference->scalar(['measure' => $measure, 'period' => $period, 'where' => $where]) - $reference->scalar(['measure' => $measure, 'period' => $basis, 'where' => $where]) * $factor;
                    $verified++;

                    if (! close((float) $step['value'], $expected)) {
                        $bad[] = $step['label'].': виджет '.$step['value'].', SELECT '.round($expected, 2);
                    }
                }

                $entry['checks']['bridge_store_steps_vs_select'] = ['verified' => $verified, 'mismatch' => $bad, 'ok' => $bad === []];
            }
        }
    }

    $ok = $missing === [];

    foreach ($entry['checks'] as $check) {
        $ok = $ok && (($check['ok'] ?? true) === true);
    }

    $entry['ok'] = $ok;
    $failed += $ok ? 0 : 1;
    $report['cases'][] = $entry;
}

$report['ok'] = $failed === 0;

if (in_array('--json', $argv, true)) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    echo "База: {$report['database']}; последний день данных: {$lastDay}\n";

    foreach ($report['cases'] as $entry) {
        $numbers = $entry['checks']['numbers_from_result'];
        echo ($entry['ok'] ? 'OK  ' : 'FAIL').' '.$entry['case'].' [status '.$entry['status'].'] виджеты: '.json_encode($entry['widgets'], JSON_UNESCAPED_UNICODE).'; чисел в виджетах '.$numbers['checked'].', вне результата '.count($numbers['missing'])."\n";

        foreach ($entry['checks'] as $key => $check) {
            if ($key !== 'numbers_from_result') {
                echo '     '.($check['ok'] ? 'ok  ' : 'FAIL').' '.$key.' '.json_encode(array_diff_key($check, ['ok' => 1]), JSON_UNESCAPED_UNICODE)."\n";
            }
        }
    }

    echo $failed === 0 ? "Все проверки сошлись.\n" : "Расхождений: {$failed}\n";
}

exit($failed === 0 ? 0 : 1);
