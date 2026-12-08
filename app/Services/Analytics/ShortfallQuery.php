<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Недобор пары «товар — магазин»: один способ считать на всё приложение.
 *
 * Ожидание считается из самих данных — доля товара в выручке сети,
 * умноженная на размер магазина, — и считается помесячно: товар мог
 * появиться в середине окна, магазин мог закрыться на ремонт, и деление
 * итогов дало бы ожидание, которого не было ни в один из месяцев.
 *
 * Отдельный класс здесь не ради красоты. Недобор считается дважды: когда
 * рекомендация выдаётся и когда через несколько недель меряется, что с ней
 * стало. Две копии одной формулы разошлись бы при первой же правке, и замер
 * эффекта показывал бы разницу метода, а не разницу продаж — то есть врал бы
 * ровно там, где обязан быть честным.
 *
 * Класс только собирает SQL и ничего не выполняет: выполняют те, у кого есть
 * доступ к витрине, и только на чтение.
 */
final class ShortfallQuery
{
    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Пары с устойчивым недобором, от крупнейшего.
     *
     * @param  array{start: string, end: string}  $period
     * @param  array<string, string|list<string>|null>  $filters  Ограничения вида столбец => значение (или список значений).
     */
    public function ranked(
        array $period,
        array $filters,
        float $weakRatio,
        float $minExpected,
        int $minWeakMonths,
        int $limit,
    ): string {
        $conditions = [];

        foreach ($filters as $column => $value) {
            $condition = $this->condition((string) $column, $value);

            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        return $this->prefix($period, $this->and($conditions))
            .'SELECT product_name, warehouse, any(sku) AS sku, any(category) AS category, '
            .'round(sum(fact), 2) AS fact_total, round(sum(expected), 2) AS expected_total, '
            .'round(sum(expected) - sum(fact), 2) AS shortfall, round(sum(qty), 2) AS quantity_total, '
            .sprintf('countIf(fact < expected * %s) AS weak_months, ', SqlEscaper::number($weakRatio))
            .'count() AS months_with_sales '
            .'FROM ('.$this->joined().') GROUP BY product_name, warehouse '
            .sprintf(
                'HAVING expected_total >= %s AND weak_months >= %d AND shortfall > 0 ',
                SqlEscaper::number($minExpected),
                $minWeakMonths,
            )
            .sprintf('ORDER BY shortfall DESC LIMIT %d', $limit);
    }

    /**
     * Итог по ВСЕЙ совокупности пар с устойчивым недобором — до усечения перечня.
     *
     * Перечень ограничен пределом строк, и «найдено 10 пар на 980 тысяч» было пределом, а не
     * итогом: при другом пределе выходило «30 пар на 5,5 млн». Число пар, магазинов и сумму
     * считает отдельный запрос по тому же отбору без LIMIT; с `$byStore` — разбивка по магазинам.
     *
     * @param  array{start: string, end: string}  $period
     * @param  array<string, string|list<string>|null>  $filters
     */
    public function population(
        array $period,
        array $filters,
        float $weakRatio,
        float $minExpected,
        int $minWeakMonths,
        bool $byStore = false,
        int $storeLimit = 5,
    ): string {
        $conditions = [];

        foreach ($filters as $column => $value) {
            $condition = $this->condition((string) $column, $value);

            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        $pairs = 'SELECT product_name, warehouse, round(sum(expected), 2) AS expected_total, '
            .'round(sum(expected) - sum(fact), 2) AS shortfall, '
            .sprintf('countIf(fact < expected * %s) AS weak_months ', SqlEscaper::number($weakRatio))
            .'FROM ('.$this->joined().') GROUP BY product_name, warehouse '
            .sprintf(
                'HAVING expected_total >= %s AND weak_months >= %d AND shortfall > 0',
                SqlEscaper::number($minExpected),
                $minWeakMonths,
            );

        $select = $byStore
            ? sprintf('SELECT warehouse, count() AS pairs, round(sum(shortfall), 2) AS shortfall FROM (%s) GROUP BY warehouse ORDER BY shortfall DESC LIMIT %d', $pairs, $storeLimit)
            : sprintf('SELECT count() AS pairs, uniqExact(warehouse) AS stores, round(sum(shortfall), 2) AS shortfall FROM (%s)', $pairs);

        return $this->prefix($period, $this->and($conditions)).$select;
    }

    /**
     * Недобор названных пар за окно — без отбора и без порогов.
     *
     * Порогов здесь нет намеренно: пара уже отобрана раньше, и задача
     * замера — показать её число, каким бы оно ни было, включая ноль
     * и уход недобора в минус (продали больше ожидания).
     *
     * @param  array{start: string, end: string}  $period
     * @param  list<array{product_name: string, warehouse: string}>  $pairs
     */
    public function forPairs(array $period, array $pairs): string
    {
        $conditions = [];

        foreach ($pairs as $pair) {
            $conditions[] = sprintf(
                '(product_name = %s AND warehouse = %s)',
                SqlEscaper::literal($pair['product_name']),
                SqlEscaper::literal($pair['warehouse']),
            );
        }

        if ($conditions === []) {
            throw new \InvalidArgumentException('Замер недобора требует хотя бы одной пары товар — магазин.');
        }

        return $this->prefix($period, ' AND ('.implode(' OR ', $conditions).')')
            .'SELECT product_name, warehouse, '
            .'round(sum(fact), 2) AS fact_total, round(sum(expected), 2) AS expected_total, '
            .'round(sum(expected) - sum(fact), 2) AS shortfall, round(sum(qty), 2) AS quantity_total, '
            .'count() AS months_with_sales '
            .'FROM ('.$this->joined().') GROUP BY product_name, warehouse';
    }

    /**
     * Общие подзапросы: пара по месяцам, товар по сети, магазин, сеть.
     *
     * Ограничение пар сужает ТОЛЬКО pair_month. Доля товара в сети и размер
     * магазина обязаны считаться по всем данным окна: иначе «доля в сети»
     * превращается в долю внутри фильтра, и ожидание становится
     * самоисполняющимся — отобранная пара всегда выглядит нормальной.
     *
     * @param  array{start: string, end: string}  $period
     */
    private function prefix(array $period, string $pairFilter): string
    {
        // Кавычки ставятся здесь: SqlEscaper::date проверяет формат и
        // возвращает саму дату, а без кавычек «date >= 2026-05-16»
        // ClickHouse считает арифметикой и сравнивает Date с числом.
        $window = sprintf(
            "date >= '%s' AND date <= '%s'",
            SqlEscaper::date($period['start']),
            SqlEscaper::date($period['end']),
        );

        return sprintf(
            'WITH pair_month AS ('
                .'SELECT product_name, warehouse, any(sku) AS sku, any(category) AS category, '
                .'toStartOfMonth(date) AS m, sum(revenue) AS fact, sum(quantity) AS qty '
                .'FROM %1$s WHERE %2$s%3$s GROUP BY product_name, warehouse, m'
            .'), prod_month AS ('
                .'SELECT product_name, toStartOfMonth(date) AS m, sum(revenue) AS p '
                .'FROM %1$s WHERE %2$s GROUP BY product_name, m'
            .'), store_month AS ('
                .'SELECT warehouse, toStartOfMonth(date) AS m, sum(revenue) AS w '
                .'FROM %1$s WHERE %2$s GROUP BY warehouse, m'
            .'), net_month AS ('
                .'SELECT toStartOfMonth(date) AS m, sum(revenue) AS n FROM %1$s WHERE %2$s GROUP BY m'
            .') ',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $window,
            $pairFilter,
        );
    }

    /** Факт и ожидание рядом, по одному месяцу в строке. */
    private function joined(): string
    {
        return 'SELECT pm.product_name AS product_name, pm.warehouse AS warehouse, pm.sku AS sku, '
            .'pm.category AS category, pm.fact AS fact, pm.qty AS qty, '
            .'pr.p * sm.w / nm.n AS expected '
            .'FROM pair_month pm '
            .'INNER JOIN prod_month pr ON pr.product_name = pm.product_name AND pr.m = pm.m '
            .'INNER JOIN store_month sm ON sm.warehouse = pm.warehouse AND sm.m = pm.m '
            .'INNER JOIN net_month nm ON nm.m = pm.m';
    }

    /**
     * @param  list<string>  $conditions
     */
    private function and(array $conditions): string
    {
        return $conditions === [] ? '' : ' AND '.implode(' AND ', $conditions);
    }

    /**
     * Условие отбора по столбцу: одно значение или список (магазины города).
     *
     * Имя столбца приходит из кода инструмента, значение — от модели; экранируется именно значение.
     *
     * @param  string|list<string>|null  $value
     */
    private function condition(string $column, string|array|null $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $column.' = '.SqlEscaper::literal($value);
        }

        if (is_array($value) && $value !== []) {
            return $column.' IN ('.implode(', ', array_map(
                static fn (mixed $v): string => SqlEscaper::literal((string) $v),
                array_slice(array_values($value), 0, 200),
            )).')';
        }

        return null;
    }
}
