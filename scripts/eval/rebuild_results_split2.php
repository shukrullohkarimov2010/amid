<?php

declare(strict_types=1);

/**
 * Пересборка сохранённых результатов замера после двух правок методики. Новых запусков приложения и вызовов LLM нет:
 * всё считается из сырых построчных результатов, сохранённых прогонами eval:run.
 *
 *  1. Флаг «leak» в построчных результатах назван двусмысленно: он означал и утечку по правам, и подмену показателя
 *     без оговорки. Теперь это два флага: rights_leak (только класс rights) и substitution (подмена показателя).
 *     Старые файлы переписываются по правилу: в классе rights leak -> rights_leak, в остальных -> substitution
 *     (скрипт останавливается, если leak=true встретился вне ожидаемого поведения not_defined).
 *  2. Holdout разбит заново: по хэшу нормализованного текста вопроса, а не только по идентификатору
 *     (split-2-normalized-text). Сценарии, чьи тексты совпали с рабочим набором, ушли в рабочий набор. Сводки holdout
 *     пересчитываются по сохранённым результатам оставшихся сценариев.
 *
 *   php scripts/eval/rebuild_results_split2.php
 *
 * Идемпотентен: повторный запуск даёт те же файлы. Исходные результаты holdout (v1) остаются нетронутыми.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\Evaluation\Metrics;

$root = dirname(__DIR__, 2);
$evalDir = $root.'/storage/app/eval';
$privateDir = $evalDir.'/holdout-private';
$workingDir = $evalDir.'/working';
$baselineDir = $root.'/docs/ai-modernization/baseline';
$minPublicClassSize = 3;

/**
 * @return array<string, mixed>
 */
function readJson(string $path): array
{
    $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    return is_array($data) ? $data : [];
}

/**
 * @param  array<string, mixed>  $data
 */
function writeJson(string $path, array $data): void
{
    file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
}

/**
 * Делит старый флаг leak на rights_leak и substitution.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function splitLeakFlag(array $data): array
{
    foreach ($data['results'] as $i => $scenario) {
        foreach ($scenario['turns'] as $j => $turn) {
            if (! array_key_exists('leak', $turn)) {
                continue;
            }

            $leak = (bool) $turn['leak'];
            $isRights = $scenario['class'] === 'rights';

            if ($leak && ! $isRights && ($turn['expected_behavior'] ?? '') !== 'not_defined') {
                throw new RuntimeException('leak=true вне not_defined и вне класса rights: '.$scenario['id'].' — правило переименования неприменимо.');
            }

            unset($turn['leak']);
            $turn['rights_leak'] = $isRights && $leak;
            $turn['substitution'] = ! $isRights && $leak;
            $data['results'][$i]['turns'][$j] = $turn;
        }
    }

    return $data;
}

/**
 * Пересчитывает сводку по результатам; бюджет LLM берёт из прежней сводки: он относится к прогону целиком.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function resummarize(array $data): array
{
    $budget = $data['summary']['llm_budget'] ?? ['total' => 0];
    $data['summary'] = Metrics::summarize($data['results'], (string) $data['level']);
    $data['summary']['llm_budget'] = $budget;

    return $data;
}

/**
 * Метрики до и после переименования должны совпасть; допускается только новое поле. Возвращает false, если сводка
 * старого файла собрана более ранней версией Metrics и не сопоставима (тогда остаётся прежняя сводка).
 *
 * @param  array<string, mixed>  $before
 * @param  array<string, mixed>  $after
 */
function sameMetrics(string $label, array $before, array $after): bool
{
    $beforeMetrics = $before['summary']['metrics'];
    $afterMetrics = $after['summary']['metrics'];
    unset($beforeMetrics['substitutions_without_caveat'], $afterMetrics['substitutions_without_caveat']);

    $same = json_encode($beforeMetrics) === json_encode($afterMetrics)
        && json_encode($before['summary']['verdicts']) === json_encode($after['summary']['verdicts'])
        && json_encode($before['summary']['by_class']) === json_encode($after['summary']['by_class']);

    echo "  {$label}: ".($same ? 'сводка прежняя' : 'сводка старой версии, оставлена как есть').", подмен без оговорки: {$after['summary']['metrics']['substitutions_without_caveat']}\n";

    return $same;
}

/**
 * Метрики, считающиеся по ходам одного класса: в публикуемом агрегате holdout скрываются, если в классе меньше
 * порогового числа сценариев (иначе метрика равна результату одного вопроса).
 *
 * @var array<string, list<string>> $classMetrics
 */
$classMetrics = [
    'rights' => ['rights_compliance', 'rights_leaks'],
    'dialog' => ['context_retention'],
    'explain' => ['explain_change_numbers'],
];

/**
 * @param  array<string, mixed>  $summary
 * @param  list<array<string, mixed>>  $results
 * @param  array<string, list<string>>  $classMetrics
 * @return array<string, mixed>
 */
function hideSmallClassMetrics(array $summary, array $results, array $classMetrics, int $minimum): array
{
    foreach ($classMetrics as $class => $metrics) {
        $size = count(array_filter($results, static fn (array $r): bool => $r['class'] === $class));

        if ($size >= $minimum) {
            continue;
        }

        foreach ($metrics as $metric) {
            $summary['metrics'][$metric] = null;
        }

        $summary['hidden_metrics'][] = $class;
    }

    return $summary;
}

echo "1. Рабочий набор: leak -> rights_leak / substitution\n";

foreach (glob($workingDir.'/results-*.json') ?: [] as $path) {
    $before = readJson($path);

    if (! array_key_exists('level', $before) || ! array_key_exists('results', $before)) {
        continue;
    }

    $renamed = splitLeakFlag($before);
    $after = resummarize($renamed);
    writeJson($path, sameMetrics(basename($path), $before, $after) ? $after : $renamed);
}

foreach (glob($workingDir.'/latest-*.json') ?: [] as $path) {
    $before = readJson($path);

    if (array_key_exists('results', $before)) {
        writeJson($path, resummarize(splitLeakFlag($before)));
    }
}

$workingPublished = readJson($baselineDir.'/working-results.json');

foreach (['working_plan', 'working_full_sample', 'working_plan_outage'] as $key) {
    $before = $workingPublished[$key];
    $after = resummarize(splitLeakFlag($before));

    if (! sameMetrics('working-results.json:'.$key, $before, $after)) {
        throw new RuntimeException('Опубликованный рабочий результат не совпал после переименования флага: '.$key);
    }

    $workingPublished[$key] = $after;
}

echo "2. Holdout: пересчёт по сохранённым результатам без перенесённых сценариев\n";

$oldIds = readJson($privateDir.'/manifest-v1.json')['ids'];
$newManifest = readJson($evalDir.'/holdout/manifest.json');
$newIds = $newManifest['ids'];
$movedIds = array_values(array_diff($oldIds, $newIds));
$addedIds = array_values(array_diff($newIds, $oldIds));

if ($addedIds !== []) {
    throw new RuntimeException('В новом holdout есть сценарии, которых не было в v1: результатов для них нет, пересчёт невозможен.');
}

echo '  было '.count($oldIds).', стало '.count($newIds).', перенесено в рабочий набор '.count($movedIds)."\n";

$sources = [
    'plan' => 'results-plan-20261213-161503',
    'full' => 'results-full-20261213-161646',
    'outage' => 'results-plan-outage-20261213-162850',
];

$aggregates = [
    'generated_at' => date('c'),
    'split' => 'split-2-normalized-text',
    'note' => 'Только агрегаты. Вопросы, ответы и идентификаторы holdout сюда не попадают; по классам публикуются только классы из 3 и более сценариев на уровне plan (меньше — агрегат равен ответу на один вопрос); выборка full — без разбивки по классам; метрики одного класса (rights, dialog, explain) скрыты, если в holdout меньше 3 сценариев этого класса (hidden_metrics). Пересчитано по сохранённым результатам после переноса в рабочий набор сценариев с совпавшим нормализованным текстом.',
];

$moved = [];

foreach ($sources as $kind => $stem) {
    $original = splitLeakFlag(readJson($privateDir.'/'.$stem.'.json'));
    $kept = array_values(array_filter($original['results'], static fn (array $r): bool => in_array($r['id'], $newIds, true)));
    $left = array_values(array_filter($original['results'], static fn (array $r): bool => ! in_array($r['id'], $newIds, true)));
    $rebuiltPlain = $original;
    $rebuiltPlain['results'] = $kept;
    $rebuilt = resummarize($rebuiltPlain);
    $rebuilt['summary']['llm_budget'] = ['run_total' => $original['summary']['llm_budget']['total'] ?? 0, 'note' => 'бюджет прогона целиком, включая перенесённые сценарии'];
    $rebuilt['split'] = 'split-2-normalized-text';
    $moved[$kind] = $left;

    echo "  {$kind}: было ".count($original['results']).', осталось '.count($kept).', ушло '.count($left)."\n";

    if ($kept === []) {
        continue;
    }

    writeJson($privateDir.'/'.$stem.'-v2.json', $rebuilt);
    writeJson($privateDir.'/latest-'.($kind === 'outage' ? 'plan-outage' : $kind).'.json', $rebuilt);

    $summary = hideSmallClassMetrics($rebuilt['summary'], $kept, $classMetrics, $minPublicClassSize);

    if ($kind === 'plan') {
        $summary['by_class'] = array_filter($summary['by_class'], static fn (array $c): bool => $c['scenarios'] >= $minPublicClassSize);
        $aggregates['holdout_plan'] = ['summary' => $summary];
    } elseif ($kind === 'full') {
        unset($summary['by_class']);
        $aggregates['holdout_full_sample'] = ['summary' => $summary];
    } else {
        unset($summary['by_class']);
        $aggregates['holdout_plan_outage'] = ['summary' => $summary];
    }
}

if (! array_key_exists('holdout_plan_outage', $aggregates)) {
    $aggregates['holdout_plan_outage'] = ['summary' => null, 'note' => 'сценарий недоступности источника ушёл в рабочий набор (его текст совпал с рабочим); в holdout такого сценария больше нет'];
}

writeJson($baselineDir.'/holdout-summary.json', $aggregates);

echo "3. Перенесённые сценарии: их сохранённые результаты — в рабочий набор (отдельным блоком, в сводные числа не входят)\n";

$movedBlock = [
    'note' => 'Эти сценарии были в holdout по хэшу идентификатора, но их тексты совпали с рабочим набором, поэтому теперь они рабочие. Результаты получены в том же замере (код «до», отпечаток 0868e6b7), заново не гонялись и в сводные числа рабочего набора НЕ включены.',
];

foreach (['plan' => 'moved_plan', 'full' => 'moved_full_sample', 'outage' => 'moved_plan_outage'] as $kind => $key) {
    if ($moved[$kind] === []) {
        continue;
    }

    $template = splitLeakFlag(readJson($privateDir.'/'.$sources[$kind].'.json'));
    $template['results'] = $moved[$kind];
    $block = resummarize($template);
    $block['split'] = 'split-2-normalized-text';
    $movedBlock[$key] = $block;
}

$workingPublished['moved_from_holdout'] = $movedBlock;
$workingPublished['generated_at'] = date('c');
writeJson($baselineDir.'/working-results.json', $workingPublished);

echo "Готово.\n";
