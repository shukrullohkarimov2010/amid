<?php

/**
 * Проверка графиков и виджетов из storage/logs/sweep260.json.
 *
 * Не сверяет числа с витриной (это делает человек по truth260.json),
 * а ловит то, что видно по самой структуре:
 *  - виджет без данных или с пустыми подписями;
 *  - null / NaN / INF в числовых рядах;
 *  - служебные идентификаторы (product_name, cost) в ВИДИМЫХ подписях;
 *  - латиница в заголовках, которую пользователь прочтёт;
 *  - ряд, длина которого не равна числу подписей;
 *  - график есть, а вопрос отказной (ответ ушёл в «не понял», а график нарисован);
 *  - слишком много виджетов на один ответ.
 *
 * Результат: сводка в консоль и storage/logs/widgetcheck260.json.
 */
$rows = json_decode((string) file_get_contents($argv[1] ?? __DIR__.'/../storage/logs/sweep260.json'), true) ?: [];

/** Поля, содержимое которых пользователь видит как текст. */
const VISIBLE_KEYS = ['title', 'subtitle', 'caption', 'unit_label', 'note', 'description', 'text', 'headline'];

$issues = [];
$stats = ['answers' => count($rows), 'with_chart' => 0, 'with_widgets' => 0, 'widgets_total' => 0, 'max_widgets' => 0];

/**
 * @param  list<string>  $path
 * @param  list<string>  $problems
 */
function scan(mixed $node, array $path, array &$problems): void
{
    if (is_float($node) && (is_nan($node) || is_infinite($node))) {
        $problems[] = 'NaN/INF в '.implode('.', $path);

        return;
    }

    if (! is_array($node)) {
        return;
    }

    foreach ($node as $key => $value) {
        $here = [...$path, (string) $key];

        if (is_string($value) && in_array((string) $key, VISIBLE_KEYS, true)) {
            if (preg_match('/\b[a-z]{2,}_[a-z_]{2,}\b/', $value)) {
                $problems[] = 'служебное имя в подписи '.implode('.', $here).': '.mb_substr($value, 0, 80);
            }

            $latin = preg_match_all('/[A-Za-z]/', $value);
            $cyr = preg_match_all('/[А-Яа-яЁё]/u', $value);

            if ($latin >= 4 && $cyr === 0) {
                $problems[] = 'подпись без русского '.implode('.', $here).': '.mb_substr($value, 0, 80);
            }
        }

        if ($key === 'data' && is_array($value)) {
            foreach ($value as $i => $point) {
                if ($point === null) {
                    $problems[] = 'null в ряде '.implode('.', $here)."[{$i}]";

                    break;
                }
            }
        }

        scan($value, $here, $problems);
    }
}

foreach ($rows as $row) {
    $problems = [];
    $chart = $row['chart'] ?? null;
    $widgets = $row['widgets'] ?? [];

    if ($chart) {
        $stats['with_chart']++;
        $labels = $chart['labels'] ?? [];

        if ($labels === []) {
            $problems[] = 'график без подписей';
        }

        foreach ($chart['datasets'] ?? [] as $set) {
            if (($set['data'] ?? []) === []) {
                $problems[] = 'график: пустой ряд '.($set['label'] ?? '?');
            } elseif ($labels !== [] && count($set['data']) !== count($labels)) {
                $problems[] = 'график: ряд '.($set['label'] ?? '?').' длиной '.count($set['data']).' при '.count($labels).' подписях';
            }

            if (isset($set['title']) && preg_match('/^[a-z_]+$/', (string) $set['title'])) {
                $problems[] = 'график: подпись ряда служебная '.$set['title'];
            }
        }

        scan($chart, ['chart'], $problems);
    }

    if ($widgets !== []) {
        $stats['with_widgets']++;
        $stats['widgets_total'] += count($widgets);
        $stats['max_widgets'] = max($stats['max_widgets'], count($widgets));

        foreach ($widgets as $i => $widget) {
            $type = $widget['type'] ?? '?';
            $before = count($problems);
            scan($widget, ["widget[{$i}:{$type}]"], $problems);

            $payload = array_diff_key($widget, array_flip(['type', 'title', 'subtitle']));

            if ($payload === [] || $payload === ['label_is_time' => false]) {
                $problems[] = "виджет {$type}: нет данных";
            }

            if ($before === count($problems) && isset($widget['labels']) && $widget['labels'] === []) {
                $problems[] = "виджет {$type}: пустые подписи";
            }
        }

        if (count($widgets) > 12) {
            $problems[] = 'слишком много виджетов: '.count($widgets);
        }
    }

    $refusal = preg_match('/не понял|недоступн|не могу|нет данных|уточните/ui', (string) $row['answer']) === 1;

    if (($chart || $widgets !== []) && $refusal && ($row['tools'] ?? []) === []) {
        $problems[] = 'отказный ответ, но виджеты построены';
    }

    if ($problems !== []) {
        $issues[] = ['n' => $row['n'], 'question' => $row['question'], 'problems' => array_values(array_unique($problems))];
    }
}

file_put_contents(
    __DIR__.'/../storage/logs/widgetcheck260.json',
    json_encode(['stats' => $stats, 'issues' => $issues], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);

echo json_encode($stats, JSON_UNESCAPED_UNICODE)."\n";
echo 'Ответов с проблемами в виджетах: '.count($issues)."\n";

foreach (array_slice($issues, 0, 40) as $issue) {
    echo "#{$issue['n']} {$issue['question']}\n";

    foreach (array_slice($issue['problems'], 0, 4) as $problem) {
        echo "    - {$problem}\n";
    }
}
