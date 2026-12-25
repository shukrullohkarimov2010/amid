<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

/**
 * Граф соединений представлений каталога: по каким ключам их можно соединять и какова кратность.
 *
 * Соединять можно только по объявленным парам ключей. Справочники (товары, поставщики, магазины) дают одну строку на ключ; остальные
 * представления — факты, строк на ключ много. Факт с фактом напрямую соединять нельзя (произведение строк): каждая сторона сначала
 * сводится подзапросом GROUP BY до ключа соединения. Факт со справочником по ключу справочника безопасен.
 */
final class JoinGraph
{
    /**
     * Ключи, по которым соединяют: имя колонки → смысл.
     *
     * @var array<string, string>
     */
    public const KEYS = [
        'supplier' => 'поставщик (контрагент)',
        'supplier_family' => 'семейство поставщика',
        'sku' => 'товар (артикул)',
        'store_number' => 'магазин (номер)',
        'document_id' => 'документ или чек',
        'order_id' => 'заказ поставщику в рознице, исключай пустую ссылку и сверяй вместе с sku',
        'date' => 'день',
        'month' => 'месяц (toStartOfMonth(date) AS month)',
        'week' => 'неделя (toMonday(date) AS week)',
        'year' => 'год (toYear(date) AS year)',
        'category' => 'категория',
    ];

    /**
     * Сколько представлений перечислять у ключа; у более «широких» ключей подсказка не перечисляет их, колонки видны в каталоге.
     */
    private const LISTED_VIEWS_LIMIT = 8;

    /**
     * Справочники: одна строка на ключ. Соединение с ними допустимо только по этому ключу.
     *
     * @var array<string, string>
     */
    public const DIMENSIONS = [
        'products' => 'sku',
        'suppliers' => 'supplier',
        'stores' => 'store_number',
    ];

    /**
     * Пары разных имён колонок одного смысла (перемещения идут между складами: from_store_number и to_store_number — тоже «магазин»).
     *
     * @var list<array{0: string, 1: string}>
     */
    private const CROSS_PAIRS = [
        ['store_number', 'from_store_number'],
        ['store_number', 'to_store_number'],
        ['from_store_number', 'to_store_number'],
    ];

    /**
     * Можно ли соединять колонку слева с колонкой справа.
     */
    public static function allowsPair(string $left, string $right): bool
    {
        if ($left === $right) {
            return isset(self::KEYS[$left]) || in_array($left, ['from_store_number', 'to_store_number'], true);
        }

        foreach (self::CROSS_PAIRS as [$first, $second]) {
            if (($left === $first && $right === $second) || ($left === $second && $right === $first)) {
                return true;
            }
        }

        return false;
    }

    public static function isKey(string $column): bool
    {
        return isset(self::KEYS[$column]) || in_array($column, ['from_store_number', 'to_store_number'], true);
    }

    /**
     * Ключ справочника или null, если представление — факт.
     */
    public static function dimensionKey(string $view): ?string
    {
        return self::DIMENSIONS[$view] ?? null;
    }

    /**
     * Краткое описание для подсказки модели: ключи, справочники, как соединять факты.
     *
     * @param  array<string, list<string>>  $columnsByView  представление => его колонки
     */
    public static function describe(array $columnsByView): string
    {
        $lines = ['КЛЮЧИ СОЕДИНЕНИЯ (JOIN только по ним, в ON — равенство ключей двух источников, псевдонимы обязательны):'];

        $previous = [];

        foreach (self::KEYS as $key => $meaning) {
            $views = array_keys(array_filter($columnsByView, static fn (array $columns): bool => in_array($key, $columns, true)));

            if (count($views) < 2) {
                continue;
            }

            $where = match (true) {
                $views === $previous => 'те же представления, что выше',
                count($views) > self::LISTED_VIEWS_LIMIT => 'во всех представлениях, где есть эта колонка',
                default => implode(', ', $views),
            };
            $lines[] = "- {$key} ({$meaning}): {$where}";
            $previous = $views;
        }

        $lines[] = '- month, week, year — псевдонимы в подзапросе (toStartOfMonth(date) AS month, toMonday(date) AS week, toYear(date) AS year): так соединяют агрегаты по периодам.';
        $lines[] = '- перемещения: store_number ↔ from_store_number и to_store_number.';
        $lines[] = 'КРАТНОСТЬ: справочники products (1 строка на sku), stores (на store_number) и suppliers (на supplier; у части поставщиков несколько кодов под одним названием — если важны суммы, сначала своди его подзапросом GROUP BY supplier) соединяются с фактами по своему ключу напрямую. '
            .'Все остальные представления — факты (много строк на ключ): факт с фактом соединяй, только сведя КАЖДУЮ сторону подзапросом с GROUP BY ровно по ключам соединения; иначе строки размножатся и запрос будет отклонён. '
            .'В запросе с JOIN псевдоним столбца не должен повторять имя колонки источника (pr.category AS product_category, а не AS category) либо в GROUP BY/ORDER BY пиши выражение целиком (GROUP BY p.supplier, pr.category). '
            .'Не больше 3 JOIN и 6 подзапросов; только INNER и LEFT JOIN.';

        return implode("\n", $lines);
    }
}
