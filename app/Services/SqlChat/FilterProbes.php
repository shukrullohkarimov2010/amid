<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\NumberFormat;

/**
 * Зонды состава ответа: вторые запросы кода по тем же отборам, которые ничего не отбрасывают молча.
 *
 * Состав отбора по подстроке: какие товары и категории попали под слово («молоко» зацепило и «Молочко для купания»).
 * Единицы: результат ограничен кг (или шт), а у тех же товаров есть и другая единица — она называется отдельной строкой.
 * Охват магазинов: спросили о товаре без разбивки по точкам, а был он лишь в нескольких — эти магазины и число чеков названы.
 * Любой сбой зонда — просто отсутствие строки: на ответ он не влияет.
 */
final class FilterProbes
{
    /** Сколько категорий названо в строке о составе отбора. */
    private const CATEGORIES_SHOWN = 8;

    /** До скольких магазинов продажи считаются узкими и называются поимённо. */
    private const NARROW_STORES = 5;

    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
        private readonly SemanticCatalog $catalog,
    ) {}

    /**
     * @return list<string>
     */
    public function notes(SqlPlan $plan, ValidatedSql $validated, SqlResult $result, ?AccessScope $scope, string $language): array
    {
        // Называется и при пустом результате: он-то и требует объяснения.
        $silent = $this->sellsAnyway($plan, $validated, $result) ? [] : $this->silentStores($plan, $scope, $language);

        if ($plan->forecast !== null || $result->isEmpty()) {
            return $silent;
        }

        $parsed = SqlClauses::parse((string) $plan->sql);

        if ($parsed === null || $parsed['from'] === null) {
            return $silent;
        }

        $others = count($validated->views) === 1 && $parsed['from'] === $validated->views[0]
            ? [$this->composition($plan, $parsed['from'], $scope, $language), $this->bundles($plan, $parsed['from'], $scope, $language), $this->units($plan, $validated, $parsed['from'], $scope, $language)]
            : [];

        // Охват магазинов считается и при соединении со справочником товаров, остальные зонды — только по одному представлению.
        return [...$silent, ...array_values(array_filter([$this->spread($plan, $validated, $parsed, $scope, $language), ...$others]))];
    }

    /**
     * Ответ по продажам одного магазина с ненулевыми числами сам показывает, что магазин торгует: проверять нечего.
     */
    private function sellsAnyway(SqlPlan $plan, ValidatedSql $validated, SqlResult $result): bool
    {
        return count(StoreActivity::numbersIn((string) $plan->sql)) === 1
            && array_intersect($validated->views, ['sales', 'checks']) !== []
            && array_diff($validated->views, ['sales', 'checks', 'stores', 'products']) === []
            && ! $result->isEmpty() && ! SqlRunLoop::isZero($result);
    }

    /**
     * @return list<string>
     */
    private function silentStores(SqlPlan $plan, ?AccessScope $scope, string $language): array
    {
        $activity = new StoreActivity($this->validator, $this->executor);
        $notes = [];

        foreach (array_slice(StoreActivity::numbersIn((string) $plan->sql), 0, 3) as $number) {
            $silent = $activity->silent($number, $scope);

            if ($silent !== null) {
                $notes[] = __('По магазину №:number в доступных данных (с :first по :last) нет ни одной продажи, хотя остатки есть: позиций :positions, из них с положительным остатком :positive, с отрицательным :negative. Поэтому спрос, «что заканчивается», выручку и чеки по нему посчитать не из чего.', [
                    'number' => $number,
                    'first' => SqlValueFormat::humanDate($silent['first'], $language),
                    'last' => SqlValueFormat::humanDate($silent['last'], $language),
                    'positions' => $silent['positions'],
                    'positive' => $silent['positive'],
                    'negative' => $silent['negative'],
                ], $language);
            }
        }

        return $notes;
    }

    /**
     * «Продано 0,148 кг» по всей сети читается как «продаётся везде»: если точки не названы ни в отборе, ни в разбивке,
     * код сам считает, где были эти товары, и называет магазины, когда их всего несколько.
     *
     * @param  array{from: string|null, splittable: bool, conditions: list<array{text: string}>}  $parsed
     */
    private function spread(SqlPlan $plan, ValidatedSql $validated, array $parsed, ?AccessScope $scope, string $language): ?string
    {
        // Отбор «кроме пакетов» товар не выбирает: нужен хотя бы один отбор «именно эти товары».
        $goods = preg_grep('/(?<![A-Za-z_])not(?![A-Za-z_])|!=|<>|=\s*0\s*$/i', preg_grep('/\b(?:product_name|sku)\b/i', array_column($parsed['conditions'], 'text')), PREG_GREP_INVERT);

        if ($parsed['from'] !== 'sales' || ! $parsed['splittable'] || $goods === []
            || array_intersect(['store', 'store_number', 'warehouse'], $validated->columns['sales'] ?? []) !== []) {
            return null;
        }

        // Псевдоним основной таблицы и справочника товаров для этих колонок не нужен; остальное без соединения не проверить.
        $where = preg_replace('/\b[A-Za-z_]\w*\.(?=(?:product_name|sku|category|unit|date|day_complete)\b)/', '', (string) SqlClauses::whereText((string) $plan->sql));

        try {
            $rows = $this->executor->run($this->validator->validate(
                "SELECT store AS probe_store, uniqExact(document_id) AS probe_receipts, count() OVER () AS probe_stores, sum(uniqExact(document_id)) OVER () AS probe_total FROM sales WHERE {$where} GROUP BY probe_store ORDER BY probe_receipts DESC, probe_store LIMIT ".self::NARROW_STORES
            ), $scope)->rows;
        } catch (\Throwable) {
            return null;
        }

        $stores = (int) ($rows[0]['probe_stores'] ?? 0);

        if ($stores < 1 || $stores > self::NARROW_STORES) {
            return null;
        }

        $receipts = NumberFormat::number((float) ($rows[0]['probe_total'] ?? 0), 0, $language, "\u{00A0}");
        $names = implode(', ', array_column($rows, 'probe_store'));

        return $stores === 1
            ? __('Продавалось только в одном магазине: :store. Чеков: :receipts.', ['store' => $names, 'receipts' => $receipts], $language)
            : __('Продавалось всего в :count магазинах: :list. Чеков: :receipts.', ['count' => $stores, 'list' => $names, 'receipts' => $receipts], $language);
    }

    /**
     * Отбор по названию захватывает акционные наборы («Акция Coca-Cola 1,5л +Фанта 1,5л»): набор считается одной
     * штукой, и без этой строки число читается как количество самого товара.
     */
    private function bundles(SqlPlan $plan, string $view, ?AccessScope $scope, string $language): ?string
    {
        $where = SqlClauses::whereText((string) $plan->sql);

        if ($where === null || ! in_array('product_name', $this->catalog->columnsOf($view), true) || NameFilters::substringConditions((string) $plan->sql) === []) {
            return null;
        }

        try {
            $rows = $this->executor->run($this->validator->validate(
                "SELECT product_name AS probe_bundle, count() AS probe_lines, count() OVER () AS bundle_count FROM {$view} WHERE ({$where}) AND (startsWith(product_name, 'Акция') OR position(product_name, '+') > 0) GROUP BY probe_bundle ORDER BY probe_lines DESC, probe_bundle LIMIT 3"
            ), $scope)->rows;
        } catch (\Throwable) {
            return null;
        }

        if ($rows === []) {
            return null;
        }

        return __('В отбор по названию вошли акционные наборы из нескольких товаров (:count), например: :list. Каждый набор посчитан как одна позиция.', [
            'count' => (int) ($rows[0]['bundle_count'] ?? count($rows)),
            'list' => implode('; ', array_map(static fn (array $row): string => '«'.$row['probe_bundle'].'»', $rows)),
        ], $language);
    }

    /**
     * Какие товары и категории попали в отбор по подстроке названия.
     */
    private function composition(SqlPlan $plan, string $view, ?AccessScope $scope, string $language): ?string
    {
        $columns = $this->catalog->columnsOf($view);

        if (! in_array('product_name', $columns, true) || ! in_array('category', $columns, true) || NameFilters::substringConditions((string) $plan->sql) === []) {
            return null;
        }

        $where = SqlClauses::whereText((string) $plan->sql);

        if ($where === null) {
            return null;
        }

        try {
            $rows = $this->executor->run($this->validator->validate(
                "SELECT category AS probe_category, uniqExact(sku) AS probe_products, count() OVER () AS category_count, sum(uniqExact(sku)) OVER () AS product_count FROM {$view} WHERE {$where} GROUP BY probe_category ORDER BY probe_products DESC, probe_category LIMIT ".self::CATEGORIES_SHOWN
            ), $scope)->rows;
        } catch (\Throwable) {
            return null;
        }

        $products = (int) ($rows[0]['product_count'] ?? 0);
        $categories = (int) ($rows[0]['category_count'] ?? 0);

        if ($products === 0) {
            return null;
        }

        $shown = array_slice($rows, 0, self::CATEGORIES_SHOWN);
        $list = implode(', ', array_map(static fn (array $row): string => '«'.$row['probe_category'].'» ('.(int) $row['probe_products'].')', $shown));
        $rest = $categories - count($shown);

        return __('Отбор по названию захватил :products товаров из :categories категорий: :list:rest.', [
            'products' => $products,
            'categories' => $categories,
            'list' => $list,
            'rest' => $rest > 0 ? ' '.__('и ещё :count', ['count' => $rest], $language) : '',
        ], $language);
    }

    /**
     * Другие единицы измерения у тех же товаров: результат только в кг — штучные продажи называются отдельно, и наоборот.
     */
    private function units(SqlPlan $plan, ValidatedSql $validated, string $view, ?AccessScope $scope, string $language): ?string
    {
        $quantity = match ($view) {
            'sales' => 'quantity',
            'stock' => 'quantity_real',
            default => null,
        };

        if ($quantity === null || ! in_array('unit', $this->catalog->columnsOf($view), true)) {
            return null;
        }

        $used = $validated->columns[$view] ?? [];
        $parsed = SqlClauses::parse((string) $plan->sql);
        $main = null;
        $unitConditions = [];

        foreach ($parsed['conditions'] ?? [] as $index => $condition) {
            if (preg_match("/^\(*\s*unit\s*=\s*'(кг|шт)'\s*\)*$/iu", $condition['text'], $match) === 1) {
                $unitConditions[] = $index;
                $main = mb_strtolower($match[1]);
            }
        }

        if ($main === null && in_array($quantity.'_kg', $used, true) !== in_array($quantity.'_pcs', $used, true)) {
            $main = in_array($quantity.'_kg', $used, true) ? 'кг' : 'шт';
        }

        if ($main === null || $parsed === null || ! $parsed['splittable']) {
            return null;
        }

        $sql = (string) $plan->sql;

        foreach (array_reverse($unitConditions) as $index) {
            $sql = SqlClauses::withoutCondition($sql, $index) ?? $sql;
        }

        $where = SqlClauses::whereText($sql);
        $revenue = $view === 'sales' ? ', round(sum(revenue), 2) AS probe_revenue' : '';

        try {
            $rows = $this->executor->run($this->validator->validate(
                "SELECT unit AS probe_unit, round(sum({$quantity}), 3) AS probe_quantity{$revenue} FROM {$view}".($where === null ? '' : " WHERE {$where}").' GROUP BY unit ORDER BY unit'
            ), $scope)->rows;
        } catch (\Throwable) {
            return null;
        }

        $others = [];

        foreach ($rows as $row) {
            $unit = $row['probe_unit'] ?? null;

            if (is_string($unit) && $unit !== '' && $unit !== $main && is_numeric($row['probe_quantity'] ?? null) && (float) $row['probe_quantity'] !== 0.0) {
                $money = isset($row['probe_revenue']) && (float) $row['probe_revenue'] !== 0.0
                    ? ' '.__('на :amount :currency', ['amount' => NumberFormat::number((float) $row['probe_revenue'], 2, $language, "\u{00A0}"), 'currency' => (string) config('sqlchat.currency', 'сомони')], $language)
                    : '';
                $others[] = NumberFormat::number((float) $row['probe_quantity'], (float) $row['probe_quantity'] === floor((float) $row['probe_quantity']) ? 0 : 3, $language, "\u{00A0}").' '.$unit.$money;
            }
        }

        return $others === []
            ? null
            : __('Отдельно, в числа выше не входит: :others — у тех же товаров другая единица измерения (выше только :main).', ['others' => implode('; ', $others), 'main' => $main], $language);
    }
}
