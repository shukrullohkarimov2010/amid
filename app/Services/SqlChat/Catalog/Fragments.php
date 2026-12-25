<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Services\Analytics\CostRule;
use App\Services\Analytics\SqlEscaper;

/**
 * Общие куски SQL для определений представлений: магазин, единица товара, поставщик, полнота дня, условные остатки.
 *
 * Здесь записаны правила, общие для многих представлений; каждое из них сверено с сырыми таблицами и повторяет правила
 * проекта (config/semantic-layer.php, VirtualStockRule, SupplierGroups), а не придумывает свои.
 */
final class Fragments
{
    /** Себестоимость заведена, если её модуль больше этой доли выручки строки (config/semantic-layer.php, zero_cost). */
    public const COST_RATIO = CostRule::RATIO;

    /** Себестоимость единицы, не превышающая это значение, — копейка-заглушка, а не себестоимость. */
    public const PLACEHOLDER_UNIT_COST = 0.01;

    /**
     * База витрины: та же, что у остальных частей приложения; проверяется, потому что попадает в текст запроса.
     */
    public static function db(): string
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        return preg_match('/^[A-Za-z0-9_]+$/', $database) === 1 ? $database : 'analytics';
    }

    public static function moneyDecimal(string $field): string
    {
        return "toDecimal64(toInt64(round({$field} * 100)), 2) / 100";
    }

    public static function unitemizedChecks(): string
    {
        return '(SELECT h.sale_day AS date, h.sale_hour AS hour, h.doc AS document_id, h.revenue AS revenue, s.name AS warehouse FROM '
            .self::table('sales_unitemized').' AS h ANY LEFT JOIN '.self::table('stores').' AS s ON lower(s.ref_key)=h.store_ref)';
    }

    public static function table(string $name): string
    {
        return self::db().'.'.$name;
    }

    /**
     * Название магазина без неровного пробела: в данных «Магазин Амид- 5 (19 мкр.)», но «Магазин Амид-10 (…)».
     */
    public static function storeName(string $column): string
    {
        return "replaceRegexpOne({$column}, 'Амид- +', 'Амид-')";
    }

    /**
     * Номер магазина из названия («Магазин Амид- 5 (19 мкр.)» → 5); у складов без номера — NULL.
     */
    public static function storeNumber(string $column): string
    {
        return "toUInt16OrNull(extract({$column}, 'Амид- *([0-9]+)'))";
    }

    /**
     * Единица измерения товара из справочника: 'шт', 'кг' или NULL, если товара в справочнике нет.
     *
     * Через множества, а не соединение: не меняет число строк и не зависит от повторов в справочнике.
     */
    public static function unit(string $skuColumn): string
    {
        $nomenclature = self::table('nomenclature');

        return "multiIf({$skuColumn} IN (SELECT sku FROM {$nomenclature} WHERE unit = 'кг'), 'кг', "
            ."{$skuColumn} IN (SELECT sku FROM {$nomenclature} WHERE unit = 'шт'), 'шт', NULL)";
    }

    /**
     * Название поставщика без повторных и краевых пробелов («Таджеро  Нестле» и «Таджеро Нестле» — один поставщик).
     */
    public static function supplierName(string $column): string
    {
        return "trimBoth(replaceRegexpAll({$column}, ' +', ' '))";
    }

    /**
     * Семейство поставщика: первое слово названия, если оно начинает не меньше двух названий поставщиков с движением
     * (так считает SupplierGroups); иначе — само название. «Таджеро Микс» и «Таджеро Нестле» — семейство «Таджеро».
     */
    public static function supplierFamily(string $nameColumn): string
    {
        $first = "replaceRegexpAll(splitByChar(' ', {$nameColumn})[1], '^\\\\pP+|\\\\pP+\$', '')";
        $families = self::supplierFamilySet();

        return "if(lowerUTF8({$first}) IN ({$families}), initcapUTF8(lowerUTF8({$first})), {$nameColumn})";
    }

    /**
     * Подзапрос со словами-семействами: первое слово, общее минимум двум названиям поставщиков с закупками, расчётами,
     * поступлениями или возвратами; организационные формы и слова из chat.supplier_groups.not_a_group не в счёт.
     */
    private static function supplierFamilySet(): string
    {
        $excluded = array_map(
            static fn (mixed $word): string => SqlEscaper::literal(mb_strtolower((string) $word)),
            (array) config('chat.supplier_groups.not_a_group', []),
        );
        $excludedList = $excluded === [] ? "''" : implode(', ', $excluded);

        $names = implode(' UNION ALL ', array_map(
            static fn (string $table): string => 'SELECT supplier AS s FROM '.self::table($table),
            ['supplier_settlements', 'purchases', 'receipts', 'supplier_returns'],
        ));

        return 'SELECT lw FROM (SELECT lowerUTF8(replaceRegexpAll(splitByChar(\' \', nm)[1], \'^\\\\pP+|\\\\pP+$\', \'\')) AS lw, nm '
            .'FROM (SELECT DISTINCT trimBoth(replaceRegexpAll(s, \' +\', \' \')) AS nm FROM ('.$names.') WHERE s != \'\')) '
            .'WHERE lengthUTF8(lw) >= 3 AND match(lw, \'\\\\pL\') AND lw NOT IN ('.$excludedList.') '
            .'GROUP BY lw HAVING uniqExact(nm) >= 2';
    }

    /**
     * Признак внутреннего поставщика: распределительный центр компании «поставляет» в магазины, это перемещение.
     */
    public static function isInternalSupplier(string $nameColumn): string
    {
        $list = implode(', ', array_map(
            static fn (string $name): string => SqlEscaper::literal($name),
            self::internalSupplierNames(),
        ));

        return "toUInt8(lowerUTF8({$nameColumn}) IN ({$list}))";
    }

    /**
     * Названия внутренних поставщиков в нижнем регистре — те же, что определяют признак is_internal_supplier.
     *
     * @return list<string>
     */
    public static function internalSupplierNames(): array
    {
        $names = (array) config('semantic-layer.checks.internal_suppliers.names', ['Амид РЦ']);

        return array_values(array_map(static fn (mixed $name): string => mb_strtolower(trim((string) $name)), $names));
    }

    /**
     * Скалярный подзапрос: последний полный день продаж. Неполным считается хвост загрузки: день, в котором строк или
     * магазинов меньше доли (0,85) медианы тех же дней недели за прошлые 4 недели (DayCompleteness, DATA-010). День,
     * который не с чем сравнить, неполным не считается.
     */
    public static function completeThroughSales(): string
    {
        $sales = self::table('sales');
        $ratio = SqlEscaper::number((float) config('semantic-layer.thresholds.complete_day_ratio', 0.85));
        $lookback = (int) config('semantic-layer.thresholds.complete_day_lookback_days', 10);

        return '(SELECT ifNull(maxIf(date, complete OR NOT judgeable), any(last_d) - '.$lookback.') FROM ('
            .'SELECT row.1 AS date, row.2 AS lines, row.3 AS stores, last_d, '
            .'arrayFilter(x -> x > 0, arrayMap(k -> arrayFirst(r -> r.1 = date - 7 * k, t).2, [1, 2, 3, 4])) AS prev_lines, '
            .'arrayFilter(x -> x > 0, arrayMap(k -> arrayFirst(r -> r.1 = date - 7 * k, t).3, [1, 2, 3, 4])) AS prev_stores, '
            .'length(prev_lines) >= 2 AS judgeable, '
            ."(lines >= {$ratio} * arrayReduce('quantileExactInclusive(0.5)', prev_lines)) "
            ."AND (stores >= {$ratio} * arrayReduce('quantileExactInclusive(0.5)', prev_stores)) AS complete "
            .'FROM (SELECT groupArray((date, lines, stores)) AS t, max(date) AS last_d FROM ('
            .'SELECT date, count() AS lines, uniqExact(warehouse) AS stores FROM '.$sales
            .' WHERE date > (SELECT max(date) FROM '.$sales.') - 40 GROUP BY date)) ARRAY JOIN t AS row '
            .'WHERE row.1 > last_d - '.$lookback.'))';
    }

    /**
     * Признак «строка остатка — условный слой 1С» (VirtualStockRule): под товары собственного производства 1С держит
     * условный остаток от порога (9000 ед.) и выше в каждом магазине. Склады без продаж (РЦ) и крупные настоящие партии
     * расходников (chat.virtual_stock.genuine_categories) под правило не попадают.
     */
    public static function virtualStockLayer(string $quantity, string $warehouse, string $category): string
    {
        $minimum = (float) config('chat.virtual_stock.min_quantity', 9000);

        if ($minimum <= 0) {
            return '0';
        }

        $condition = sprintf(
            '%s >= %s AND %s IN (SELECT DISTINCT warehouse FROM %s)',
            $quantity,
            SqlEscaper::number($minimum),
            $warehouse,
            self::table('sales'),
        );

        $genuine = array_values(array_filter(
            array_map('strval', (array) config('chat.virtual_stock.genuine_categories', [])),
            static fn (string $name): bool => $name !== '',
        ));

        if ($genuine !== []) {
            $condition .= sprintf(' AND %s NOT IN (%s)', $category, implode(', ', array_map(SqlEscaper::literal(...), $genuine)));
        }

        return "toUInt8({$condition})";
    }

    /**
     * Множество видов цен, по которым в магазинах реально продают: у них последняя цена товара равна фактической цене
     * продажи (выручка / количество за последние 14 дней) — медиана отношения от 0,95 до 1,05. Остальные виды — другой
     * уровень цен, назначение которого в данных не названо.
     */
    public static function salePriceTypes(): string
    {
        $history = self::table('price_history');
        $sales = self::table('sales');

        return 'SELECT lp.price_type FROM (SELECT price_type, sku, argMax(price, changed_at) AS last_price FROM '.$history
            .' WHERE price > '.SqlEscaper::number(self::PLACEHOLDER_UNIT_COST).' GROUP BY price_type, sku) AS lp '
            .'INNER JOIN (SELECT sku, sum(revenue) / sum(quantity) AS sale_price FROM '.$sales
            .' WHERE date > (SELECT max(date) FROM '.$sales.') - 14 AND quantity > 0 GROUP BY sku HAVING sum(quantity) > 0) AS sp ON sp.sku = lp.sku '
            .'GROUP BY lp.price_type HAVING count() >= 20 AND quantile(0.5)(lp.last_price / sp.sale_price) BETWEEN 0.95 AND 1.05';
    }
}
