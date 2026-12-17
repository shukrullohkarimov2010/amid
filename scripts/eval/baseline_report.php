<?php

/**
 * Собирает таблицы для baseline/BASELINE.md из файлов результатов `eval:run`.
 *
 *   php scripts/eval/baseline_report.php <working-plan.json> [working-full.json] [holdout-plan.json] [holdout-full.json] > таблицы.md
 *
 * Для holdout печатаются ТОЛЬКО агрегаты по классам и общие метрики: тексты вопросов и ответы из holdout сюда
 * не попадают. Для рабочего набора с ключом --failures печатается полный перечень расхождений с классом.
 */

/** Holdout по классу публикуется, только если в классе не меньше стольких сценариев: иначе агрегат равен ответу на один вопрос. */
const MIN_PUBLIC_CLASS_SIZE = 3;

$files = array_slice($argv, 1);

if ($files === []) {
    fwrite(STDERR, "Нужен хотя бы файл результатов рабочего набора (plan).\n");
    exit(2);
}

/**
 * @return array<string, mixed>|null
 */
function loadResults(?string $path): ?array
{
    if ($path === null || $path === '' || $path === '-' || ! is_file($path)) {
        return null;
    }

    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : null;
}

function pct(mixed $rate): string
{
    return $rate === null ? 'н/п' : number_format($rate * 100, 1, ',', '').' %';
}

/**
 * Дефект из BUGS.md, к которому относится расхождение рабочего набора: по классу и шаблону сценария (словарь генератора,
 * не данные сети) и по виду ответа. Расхождение без совпадения помечается «—».
 *
 * @param  array<string, mixed>  $scenario
 * @param  array<string, mixed>  $turn
 */
function bugFor(array $scenario, array $turn): string
{
    $class = (string) $scenario['class'];
    $key = $class.'/'.$scenario['template'];
    $answer = (string) ($turn['answer_excerpt'] ?? '');

    if ((str_contains($answer, 'нет ни товара, ни категории') || str_contains($answer, 'В данных нет магазина')) && $class !== 'no_data') {
        return 'QA-006';
    }

    return match (true) {
        $class === 'languages' => 'QA-011',
        $class === 'dialog' => 'QA-010',
        $class === 'abbreviations' => 'QA-008',
        $key === 'complex/store-category-month' => 'QA-007',
        in_array($key, ['sort/top-stores-avg-check', 'typos/mutated-scalar-month', 'typos/mutated-top-stores', 'sort/money-words-stores', 'sort/money-words-categories'], true), $class === 'paraphrase' => 'QA-009',
        in_array($class, ['multi_condition', 'multistep', 'multi_widget'], true), in_array($key, ['volume/all-products', 'calc/average-per-day'], true) => 'QA-012',
        $class === 'no_data', $key === 'negation/stores-without-sales' => 'QA-013',
        $class === 'analysis_triggers' => 'QA-014',
        $class === 'homonyms' => 'QA-015',
        $class === 'period_edges' => 'QA-016',
        in_array($class, ['zeros', 'ambiguous'], true), in_array($key, ['fragments/by-dimension-month', 'sort/bottom-stores'], true) => 'QA-017',
        in_array($key, ['calc/category-share', 'calc/store-ratio', 'explain/revenue-change-by-category'], true) => 'QA-019',
        default => '—',
    };
}
$sets = [
    'working / plan' => loadResults($files[0] ?? null),
    'working / full (выборка)' => loadResults($files[1] ?? null),
    'holdout / plan' => loadResults($files[2] ?? null),
    'holdout / full (выборка)' => loadResults($files[3] ?? null),
];
$sets = array_filter($sets);

echo "### Метрики\n\n| Метрика | ".implode(' | ', array_keys($sets))." |\n|---|".str_repeat('---|', count($sets))."\n";
$metricNames = [];

foreach ($sets as $set) {
    foreach (array_keys($set['summary']['metrics'] ?? []) as $name) {
        $metricNames[$name] = true;
    }
}

foreach (array_keys($metricNames) as $name) {
    $row = [];

    foreach ($sets as $set) {
        $value = $set['summary']['metrics'][$name] ?? null;

        if (is_array($value)) {
            $suffix = ($value['ok'] ?? null) === null ? ' (по '.$value['n'].')' : ' ('.$value['ok'].'/'.$value['n'].')';
            $row[] = pct($value['rate'] ?? null).$suffix;
        } else {
            $row[] = $value === null ? '—' : (string) $value;
        }
    }

    echo "| {$name} | ".implode(' | ', $row)." |\n";
}

echo "\n### Итог по сценариям\n\n| Набор | Сценариев | Шагов | pass | partial | fail |\n|---|---|---|---|---|---|\n";

foreach ($sets as $label => $set) {
    $summary = $set['summary'];
    echo sprintf("| %s | %d | %d | %d | %d | %d |\n", $label, $summary['scenarios'], $summary['turns'], $summary['verdicts']['pass'], $summary['verdicts']['partial'], $summary['verdicts']['fail']);
}

echo "\n### По классам (балл: pass=1, partial=0,5)\n\n| Класс | ".implode(' | ', array_keys($sets))." |\n|---|".str_repeat('---|', count($sets))."\n";
$classes = [];

foreach ($sets as $set) {
    foreach (array_keys($set['summary']['by_class'] ?? []) as $class) {
        $classes[$class] = true;
    }
}

ksort($classes);

foreach (array_keys($classes) as $class) {
    $row = [];

    foreach ($sets as $label => $set) {
        $c = $set['summary']['by_class'][$class] ?? null;
        $private = str_starts_with($label, 'holdout');

        if ($c !== null && $private && (str_contains($label, 'full') || $c['scenarios'] < MIN_PUBLIC_CLASS_SIZE)) {
            $row[] = 'не публикуется (мало сценариев)';

            continue;
        }

        $row[] = $c === null ? '—' : sprintf('%d/%d/%d из %d, %s', $c['pass'], $c['partial'], $c['fail'], $c['scenarios'], pct($c['score']));
    }

    echo "| {$class} | ".implode(' | ', $row)." |\n";
}

$working = $sets['working / plan'] ?? null;

if ($working !== null && in_array('--failures', $argv, true)) {
    echo "\n### Расхождения рабочего набора (plan)\n\n| Сценарий | Класс/шаблон | Вопрос | Вердикт | Что не так | Дефект |\n|---|---|---|---|---|---|\n";

    foreach ($working['results'] as $scenario) {
        foreach ($scenario['turns'] as $index => $turn) {
            if (($turn['verdict'] ?? 'pass') === 'pass') {
                continue;
            }

            echo sprintf("| %s | %s/%s | %s | %s | %s | %s |\n", $scenario['id'].($index > 0 ? ' шаг '.($index + 1) : ''), $scenario['class'], $scenario['template'], str_replace('|', '/', mb_substr((string) $turn['question'], 0, 90)), $turn['verdict'], str_replace('|', '/', mb_substr(implode('; ', $turn['reasons'] ?? []), 0, 140)), bugFor($scenario, $turn));
        }
    }
}
