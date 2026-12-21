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
 * Любой сбой зонда — просто отсутствие строки: на ответ он не влияет.
 */
final class FilterProbes
{
    /** Сколько категорий названо в строке о составе отбора. */
    private const CATEGORIES_SHOWN = 8;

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
        if ($plan->forecast !== null || count($validated->views) !== 1 || $result->isEmpty()) {
            return [];
        }

        $parsed = SqlClauses::parse((string) $plan->sql);

        if ($parsed === null || $parsed['from'] === null || $parsed['from'] !== $validated->views[0]) {
            return [];
        }

        return array_values(array_filter([
            $this->composition($plan, $parsed['from'], $scope, $language),
            $this->units($plan, $validated, $parsed['from'], $scope, $language),
        ]));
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
