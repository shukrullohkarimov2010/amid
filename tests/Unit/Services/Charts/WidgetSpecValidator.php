<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Charts;

use App\Support\Measures;

/**
 * Проверка описания виджета, которое сервер отдаёт клиенту.
 *
 * Клиент рисует то, что пришло, и ничего не достраивает, поэтому любая
 * поломка описания (длина массива, NaN, неизвестный тип) видна пользователю
 * как пустой график или как исключение в консоли. Здесь эти поломки ищутся
 * до браузера.
 *
 * Возвращает список нарушений; пустой список — описание годное.
 */
final class WidgetSpecValidator
{
    /** Виджеты, у которых данные — ряды Chart.js: подписи и наборы значений одной длины. */
    private const SERIES_TYPES = ['line', 'area', 'stepped', 'bar', 'hbar', 'grouped-bar', 'stacked-bar', 'mixed-bar-line', 'pie', 'doughnut', 'polar-area', 'radar'];

    /** Поля, которые читатель видит как текст: служебного имени в них быть не должно. */
    private const TEXT_FIELDS = ['title', 'caption', 'hint', 'x_label', 'y_label', 'size_label'];

    /**
     * Типы, которые умеет рисовать клиент: ключи реестров из resources/js.
     *
     * @return list<string>
     */
    public static function clientTypes(): array
    {
        $types = [];

        foreach (['ai-widgets', 'ai-insight-widgets', 'ai-pro-widgets', 'ai-topic-widgets', 'ai-result-widgets'] as $module) {
            $source = (string) file_get_contents(dirname(__DIR__, 4).'/resources/js/'.$module.'.js');

            if (preg_match('/export const (?:WIDGETS|INSIGHT_WIDGETS|PRO_WIDGETS|TOPIC_WIDGETS|RESULT_WIDGETS) = \{(.*?)\n\};/s', $source, $block) !== 1) {
                continue;
            }

            if (preg_match_all('/^\s{4}[\'"]?([a-z][a-z-]*)[\'"]?\s*(?::|,)/m', $block[1], $keys) > 0) {
                array_push($types, ...$keys[1]);
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    public static function violations(array $widget): array
    {
        $problems = [];
        $type = $widget['type'] ?? null;

        if (! is_string($type) || $type === '') {
            return ['нет поля type'];
        }

        if (! in_array($type, self::clientTypes(), true)) {
            $problems[] = "тип «{$type}» клиент не умеет рисовать";
        }

        if (json_encode($widget, JSON_UNESCAPED_UNICODE) === false) {
            $problems[] = 'описание не кодируется в JSON: '.json_last_error_msg();
        }

        self::walk($widget, $type, '', $problems);

        foreach (self::TEXT_FIELDS as $field) {
            if (isset($widget[$field]) && is_string($widget[$field]) && Measures::looksLikeIdentifier($widget[$field])) {
                $problems[] = "{$field} содержит служебное имя поля: {$widget[$field]}";
            }
        }

        if (in_array($type, self::SERIES_TYPES, true)) {
            array_push($problems, ...self::seriesProblems($widget));
        }

        if ($type === 'kpi') {
            if (! isset($widget['value']) || ! is_numeric($widget['value'])) {
                $problems[] = 'kpi без числового value';
            }

            if (! is_string($widget['title'] ?? null) || $widget['title'] === '') {
                $problems[] = 'kpi без title';
            }
        }

        if ($type === 'top-list') {
            $items = $widget['items'] ?? null;

            if (! is_array($items) || $items === []) {
                $problems[] = 'top-list без items';
            } else {
                foreach ($items as $i => $item) {
                    if (! is_string($item['label'] ?? null) || ! is_numeric($item['value'] ?? null)) {
                        $problems[] = "top-list: элемент {$i} без label/value";
                    }
                }
            }
        }

        if ($type === 'empty' && ! is_string($widget['title'] ?? null)) {
            $problems[] = 'empty без title';
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    private static function seriesProblems(array $widget): array
    {
        $problems = [];
        $labels = $widget['labels'] ?? null;
        $datasets = $widget['datasets'] ?? null;

        if (! is_array($labels) || $labels === [] || ! array_is_list($labels)) {
            return ['labels: ожидается непустой список'];
        }

        foreach ($labels as $i => $label) {
            if (! is_string($label)) {
                $problems[] = "labels[{$i}] не строка";
            }
        }

        if (! is_array($datasets) || $datasets === []) {
            return [...$problems, 'datasets: ожидается непустой список'];
        }

        foreach ($datasets as $d => $dataset) {
            $data = $dataset['data'] ?? null;

            if (! is_array($data) || ! array_is_list($data)) {
                $problems[] = "datasets[{$d}].data не список";

                continue;
            }

            if (count($data) !== count($labels)) {
                $problems[] = sprintf('datasets[%d].data: %d значений на %d подписей', $d, count($data), count($labels));
            }

            foreach ($data as $i => $value) {
                if (! (is_int($value) || is_float($value))) {
                    $problems[] = "datasets[{$d}].data[{$i}] не число";
                }
            }

            if (! is_string($dataset['label'] ?? null) || ! is_string($dataset['title'] ?? null) || $dataset['title'] === '') {
                $problems[] = "datasets[{$d}] без label/title";
            }

            if (! in_array($dataset['unit'] ?? null, ['money', 'count', 'percent'], true)) {
                $problems[] = "datasets[{$d}].unit: ".json_encode($dataset['unit'] ?? null);
            }
        }

        return $problems;
    }

    /**
     * Любое число в описании должно быть конечным, а строки — валидным UTF-8.
     *
     * @param  list<string>  $problems
     */
    private static function walk(mixed $value, string $type, string $path, array &$problems): void
    {
        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            $problems[] = "{$path}: NaN/INF";
        }

        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            $problems[] = "{$path}: строка не в UTF-8";
        }

        if (is_array($value)) {
            foreach ($value as $key => $child) {
                self::walk($child, $type, $path === '' ? (string) $key : $path.'.'.$key, $problems);
            }
        }
    }
}
