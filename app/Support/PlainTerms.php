<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Не выпускает на экран внутренние имена витрины (`store_number`, `is_shortage = 1`).
 *
 * Человек видит только слова: в прозе ответа, строке «Проверено: …», «Как получено», подписях графиков и таблиц.
 * Блоки кода (SQL под кнопкой «Показать SQL-запрос») и адреса ссылок не меняются. Имя, которого нет в словаре
 * `Measures`, остаётся как есть: это может быть колонка из загруженного файла самого пользователя.
 */
final class PlainTerms
{
    /** Участки, где имена остаются: блок кода, адрес ссылки, URL. */
    private const UNTOUCHED = '/(```.*?(?:```|\z)|\]\([^)\s]*\)|https?:\/\/[^\s)]+)/su';

    /** Имя колонки: латиница строчными через подчёркивание; не часть пути, адреса почты или имени файла. */
    private const IDENTIFIER = '/(?<![\w.\/@\\\\-])`?([a-z]+(?:_[a-z0-9]+)+)`?(?![\w@\/\\\\-]|\.\w)/u';

    /** Условия, которые говорятся фразой, а не «колонка = значение». */
    private const CONDITIONS = [
        'store_number is not null' => 'только магазины, без складов',
        'store_number != null' => 'только магазины, без складов',
        'is_shortage = 1' => 'только то, чего не хватает',
        'is_internal_supplier = 0' => 'без внутренних поставок от РЦ',
        'is_active = 1' => 'только действующие товары',
        'brand_known = 1' => 'только товары с определённым брендом',
        'is_virtual_layer = 0' => 'без условных остатков производства',
        'is_deleted = 0' => 'без удалённых товаров',
        'day_complete = 1' => 'только полные дни',
        'cost_known = 1' => 'только строки с известной себестоимостью',
    ];

    /** Колонки без подчёркивания, стоявшие в старых строках «отбор — …» вместе со знаком сравнения. */
    private const FILTER_COLUMNS = ['category' => 'категория', 'brand' => 'бренд', 'supplier' => 'поставщик', 'store' => 'магазин', 'unit' => 'единица', 'sku' => 'артикул'];

    /**
     * Условие отбора словами. Колонка без подписи называется «дополнительное условие»: её имя читателю ничего не скажет.
     */
    public static function condition(string $column, string $op, string $value, string $language = 'ru'): string
    {
        $op = mb_strtolower(trim($op));
        // «NULL (только магазины, без складов)»: пояснение модели в скобках не мешает узнать условие.
        $value = (string) preg_replace('/^\s*NULL\s*\(.*\)\s*$/isu', 'NULL', $value);
        $plain = mb_strtolower(trim($column.' '.$op.' '.$value));

        if (isset(self::CONDITIONS[$plain])) {
            return (string) __(self::CONDITIONS[$plain], [], $language);
        }

        if ($language === 'en') {
            return trim(str_replace('_', ' ', $column).' '.$op.' '.$value);
        }

        $title = $column === 'hour' ? 'Час продажи' : Measures::title($column);
        $name = $title === $column ? (string) __('дополнительное условие', [], $language) : self::lower($title);
        $negated = str_contains($op, 'not') || in_array($op, ['!=', '<>'], true);

        if (preg_match('/^(?:is|has)_|_(?:known|complete)$/', $column) === 1 && in_array($value, ['0', '1'], true)) {
            return $name.': '.__(($value === '1') !== $negated ? 'да' : 'нет', [], $language);
        }

        if (str_contains($op, 'null') || mb_strtolower($value) === 'null') {
            return (string) __($negated ? ':name: значение есть' : ':name: значения нет', ['name' => $name], $language);
        }

        $template = match (true) {
            $negated => ':name кроме: :value',
            $op === '>' => ':name больше :value',
            $op === '>=' => ':name не меньше :value',
            $op === '<' => ':name меньше :value',
            $op === '<=' => ':name не больше :value',
            in_array($op, ['like', 'ilike', 'contains'], true) => ':name содержит «:value»',
            $op === 'between' => ':name в пределах: :value',
            default => ':name: :value',
        };

        return (string) __($template, ['name' => $name, 'value' => str_contains($template, '«') ? trim($value, '% ') : $value], $language);
    }

    /**
     * Текст ответа без внутренних имён.
     */
    public static function clean(string $text, string $language = 'ru'): string
    {
        $parts = preg_split(self::UNTOUCHED, $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return $text;
        }

        // Нечётные участки — разделители: код и ссылки.
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = self::cleanProse($part, $language);
            }
        }

        return implode('', $parts);
    }

    /**
     * Метаданные сохранённого ответа: подписи графиков и таблиц, записанные именами полей.
     *
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>|null
     */
    public static function meta(?array $meta): ?array
    {
        if ($meta === null) {
            return null;
        }

        if (is_array($meta['widgets'] ?? null)) {
            $meta['widgets'] = array_map(self::widget(...), $meta['widgets']);
        }

        if (is_array($meta['chart'] ?? null)) {
            $meta['chart'] = self::widget($meta['chart']);
        }

        return $meta;
    }

    private static function cleanProse(string $text, string $language): string
    {
        foreach (self::CONDITIONS as $condition => $phrase) {
            $text = (string) preg_replace(
                '/(?<![\w])'.str_replace(' ', '\s*', preg_quote($condition, '/')).'(?![\w])/iu',
                (string) __($phrase, [], $language),
                $text,
            );
        }

        // Проверка на пустоту, записанная по-английски у любой колонки: «час продажи IS NOT NULL».
        $text = (string) preg_replace('/\s+IS\s+NOT\s+NULL(?![\w])/iu', (string) __(': значение есть', [], $language), $text);
        $text = (string) preg_replace('/\s+IS\s+NULL(?![\w])/iu', (string) __(': значения нет', [], $language), $text);

        // Старые строки отбора: «category != Соусы», «category contains булоч».
        $text = (string) preg_replace_callback('/^.*(?:тбор\s*[—:]).*$/mu', static fn (array $line): string => (string) preg_replace_callback(
            '/(?<![\w])('.implode('|', array_keys(self::FILTER_COLUMNS)).')\s*(!=|<>|=|contains\b|not\s+in\b|in\b)\s*/iu',
            static fn (array $found): string => self::FILTER_COLUMNS[mb_strtolower($found[1])].match (mb_strtolower($found[2])) {
                '!=', '<>', 'not in' => ' кроме: ',
                'contains' => ' содержит: ',
                default => ': ',
            },
            $line[0],
        ), $text);

        return (string) preg_replace_callback(self::IDENTIFIER, static function (array $found) use ($language): string {
            $title = Measures::title($found[1]);

            if ($title === $found[1]) {
                return $found[0];
            }

            return $language === 'en' ? str_replace('_', ' ', $found[1]) : self::lower($title);
        }, $text);
    }

    private static function widget(mixed $widget): mixed
    {
        if (! is_array($widget)) {
            return $widget;
        }

        foreach (is_array($widget['datasets'] ?? null) ? $widget['datasets'] : [] as $index => $dataset) {
            $shown = is_array($dataset) ? ($dataset['title'] ?? $dataset['label'] ?? null) : null;

            // `label` — ключ данных (по нему виджет берёт значения), меняется только видимое имя.
            if (is_string($shown) && self::titled($shown) !== $shown) {
                $widget['datasets'][$index]['title'] = self::titled($shown);
            }
        }

        foreach (is_array($widget['columns'] ?? null) ? $widget['columns'] : [] as $index => $column) {
            if (! is_string($column)) {
                continue;
            }

            $titles = is_array($widget['column_titles'] ?? null) ? $widget['column_titles'] : [];
            $key = $titles !== [] && array_is_list($titles) ? $index : $column;
            $current = is_string($titles[$key] ?? null) ? $titles[$key] : $column;

            if (self::titled($current) !== $current) {
                $widget['column_titles'][$key] = self::titled($current);
            }
        }

        if (is_string($widget['title'] ?? null)) {
            // Сначала части, целиком состоящие из имени поля (с заглавной), затем имена внутри фраз.
            $widget['title'] = self::clean(implode(' · ', array_map(self::titled(...), explode(' · ', $widget['title']))));
        }

        return $widget;
    }

    /**
     * Подпись вместо имени поля; обычные слова и названия товаров не меняются.
     */
    private static function titled(string $text): string
    {
        return preg_match('/^[a-z]+(?:_[a-z0-9]+)*$/', $text) === 1 ? Measures::title($text) : $text;
    }

    private static function lower(string $title): string
    {
        return mb_strtolower(mb_substr($title, 0, 1)).mb_substr($title, 1);
    }
}
