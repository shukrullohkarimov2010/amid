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
            'items' => implode(', ', array_map(static fn (string $name): string => '«'.rtrim($name, '. ').'»', array_slice($names, 0, self::SHOWN))),
        ], $language);
    }
}
