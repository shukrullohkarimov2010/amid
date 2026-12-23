<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\NumberFormat;
use Throwable;

/**
 * Проданное, по которому в магазине нет ни одной записи об остатке: в учёте строка остатка с нулём исчезает, и список
 * «что заканчивается», построенный по остаткам, такие товары не видит вовсе.
 */
final class SoldWithoutStock
{
    /** Запрос отбирает нехватку: признак дефицита, запас в днях или нулевой остаток. */
    private const SHORTAGE = '/\bis_shortage\b|\bdays_of_supply\s*<|\b(?:available_real|quantity_real(?:_pcs|_kg)?)\s*<=?\s*\d/i';

    private const SHOWN = 5;

    private const DAYS = 30;

    /** Только то, что продаётся регулярно: пропажу разового товара замечать незачем. */
    private const SALE_DAYS = 10;

    public function __construct(
        private readonly SemanticCatalog $catalog,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * Запрос ищет нехватку среди первых N по продажам: товар без записи об остатке в такой расчёт не попадает вовсе.
     * Сколько их среди этих N и кто они, считает код по тому же вложенному списку, что и сам запрос.
     */
    public function unchecked(ValidatedSql $validated, ?AccessScope $scope, string $language): ?string
    {
        $view = array_values(array_intersect(['stock_coverage', 'stock'], $validated->views))[0] ?? null;
        $cut = $view === null ? null : SqlClauses::cutUniverse($validated->sql);
        $stores = StoreActivity::numbersIn($validated->sql);

        // LEFT JOIN и NOT IN показывают товары без остатка сами; отбор магазинов, который не разобран, считать нечем.
        if ($cut === null || $cut['what'] !== 'product' || count($stores) > 1
            || preg_match('/\b(?:left|full)\b[\w\s]*?\bjoin\b|\bnot\s+in\s*\(\s*select\b/i', $validated->sql) === 1
            || ($stores === [] && preg_match('/\bstore(?:_number)?\s*(?:=|!=|<>|in\b|like\b|ilike\b|not\b)/i', $validated->sql) === 1)) {
            return null;
        }

        $store = $stores[0] ?? null;
        // stock_coverage — это stock без условных слоёв: состав товаров тот же, а читается вдвое быстрее.
        $held = implode(' AND ', array_filter([
            $store === null ? null : "store_number = {$store}",
            $view === 'stock_coverage' ? 'is_virtual_layer = 0' : null,
        ]));

        try {
            $top = $this->executor->run($this->validator->validate($cut['query']), $scope);
            $missing = $this->executor->run($this->validator->validate(
                'SELECT sku, any(product_name) AS item_name FROM sales WHERE sku IN (SELECT sku FROM ('.$cut['query'].') AS hot) '
                .'AND sku NOT IN (SELECT sku FROM stock'.($held === '' ? '' : " WHERE {$held}").') '
                .($store === null ? '' : "AND store_number = {$store} ")
                .'GROUP BY sku ORDER BY sku LIMIT '.$cut['limit']
            ), $scope);
        } catch (Throwable) {
            return null;
        }

        if ($missing->rows === []) {
            return null;
        }

        // Порядок тот же, что во вложенном списке: сначала самые продаваемые.
        $rank = array_flip(array_map(static fn (array $row): string => (string) ($row['sku'] ?? ''), $top->rows));
        $rows = $missing->rows;
        usort($rows, static fn (array $a, array $b): int => ($rank[(string) ($a['sku'] ?? '')] ?? PHP_INT_MAX) <=> ($rank[(string) ($b['sku'] ?? '')] ?? PHP_INT_MAX));

        $message = $store === null
            ? '**Из этих :total товаров проверены не все:** у :count нет записи об остатке ни в одном магазине. В расчёт они не вошли, и есть ли они в наличии, по данным не видно. Самые продаваемые из них: :items.'
            : '**Из этих :total товаров проверены не все:** у :count нет записи об остатке в этом магазине. В расчёт они не вошли, и есть ли они в наличии, по данным не видно. Самые продаваемые из них: :items.';

        return __($message, [
            'total' => NumberFormat::number(count($top->rows), 0, $language, "\u{00A0}"),
            'count' => NumberFormat::number(count($rows), 0, $language, "\u{00A0}"),
            'items' => self::named(array_map(static fn (array $row): string => (string) ($row['item_name'] ?? ''), $rows)),
        ], $language);
    }

    public function note(ValidatedSql $validated, ?AccessScope $scope, string $language): ?string
    {
        $stores = StoreActivity::numbersIn($validated->sql);

        if (array_intersect(['stock', 'stock_coverage'], $validated->views) === [] || count($stores) !== 1 || preg_match(self::SHORTAGE, $validated->sql) !== 1) {
            return null;
        }

        $window = $this->catalog->dataWindow('sales');

        if (($window['last_date'] ?? null) === null) {
            return null;
        }

        $last = ($window['last_day_complete'] ?? true) ? $window['last_date'] : SqlPeriod::shift($window['last_date'], -1);
        $store = $stores[0];

        try {
            $result = $this->executor->run($this->validator->validate(
                'SELECT product_name, sum(revenue) AS sold_revenue FROM sales '
                ."WHERE store_number = {$store} AND date >= '".SqlPeriod::shift($last, 1 - self::DAYS)."' AND date <= '{$last}' "
                // Собственное производство («… СП») по остаткам поштучно не ведётся.
                ."AND category NOT LIKE '% СП' AND sku IN (SELECT sku FROM stock) AND sku NOT IN (SELECT sku FROM stock WHERE store_number = {$store}) "
                .'GROUP BY product_name HAVING uniqExact(date) >= '.self::SALE_DAYS.' ORDER BY sold_revenue DESC LIMIT 200'
            ), $scope);
        } catch (Throwable) {
            return null;
        }

        $names = array_values(array_filter(array_map(static fn (array $row): string => (string) ($row['product_name'] ?? ''), $result->rows)));

        if ($names === []) {
            return null;
        }

        return __('Этот список построен по записям об остатках. Ещё по :count товарам, которые продавались в :sale_days и более дней из последних :days, записи об остатке в этом магазине нет вовсе — они могли закончиться. Крупнейшие по продажам: :items.', [
            'count' => ($result->truncated ? '≥ ' : '').NumberFormat::number(count($names), 0, $language, "\u{00A0}"),
            'sale_days' => self::SALE_DAYS,
            'days' => self::DAYS,
            'items' => self::named($names),
        ], $language);
    }

    /**
     * @param  list<string>  $names
     */
    private static function named(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '«'.rtrim($name, '. ').'»', array_slice($names, 0, self::SHOWN)));
    }
}
