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
 * Скорость. Раньше доля товара, размер магазина и размер сети считались тремя
 * отдельными проходами по таблице продаж — по одному на каждое табличное
 * выражение, а выражения в ClickHouse подставляются, а не запоминаются, — и
 * всё это повторялось в каждом из трёх запросов инструмента (перечень, итог,
 * разбивка по магазинам). На живой витрине (90 дней, 19 млн строк) это было
 * 12 проходов и 62 секунды. Теперь таблица читается ОДИН раз: помесячные суммы
 * пар сворачиваются в подзапросе, а доля товара, размер магазина и размер сети
 * берутся из них оконными суммами. Перечень, итог и разбивка по магазинам
 * приходят одним ответом (GROUPING SETS).
 *
 * Класс только собирает SQL и ничего не выполняет: выполняют те, у кого есть
 * доступ к витрине, и только на чтение.
 */
final class ShortfallQuery
{
    /** Уровень в ответе `overview`: пара «товар — магазин». */
    public const LEVEL_PAIR = 0;

    /** Уровень в ответе `overview`: магазин (сумма по его парам). */
    public const LEVEL_STORE = 2;

    /** Уровень в ответе `overview`: вся совокупность пар. */
    public const LEVEL_TOTAL = 3;

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Перечень пар с устойчивым недобором, итог по всей совокупности и разбивка по магазинам — ОДНИМ запросом.
     *
     * Перечень ограничен пределом строк, и «найдено 10 пар на 980 тысяч» было пределом, а не итогом:
     * при другом пределе выходило «30 пар на 5,5 млн». Поэтому число пар, магазинов и сумма считаются
     * по ВСЕЙ совокупности отобранных пар, до усечения перечня.
     *
     * Строки различаются столбцом `grouping_level`: LEVEL_PAIR — пара (первые `$limit` по недобору),
     * LEVEL_STORE — магазин (первые `$storeLimit` по недобору), LEVEL_TOTAL — одна строка с итогом
     * (`pairs`, `stores`, `shortfall`). Столбцов sku и category здесь нет: читать их по всем 19 млн
     * строк ради десяти пар незачем, их берёт `pairDetails`.
     *
     * @param  array{start: string, end: string}  $period
     * @param  array<string, string|list<string>|null>  $filters  Ограничения вида столбец => значение (или список значений).
     */
    public function overview(
        array $period,
        array $filters,
        float $weakRatio,
        float $minExpected,
        int $minWeakMonths,
        int $limit,
        int $storeLimit = 5,
    ): string {
        // Столбцы пары названы иначе, чем столбцы уровня: псевдоним, совпавший с именем столбца под агрегатом,
        // старые версии ClickHouse принимают за вложенную агрегацию.
        $pairs = 'SELECT product_name, warehouse, round(sum(fact), 2) AS pair_fact, '
            .'round(sum(expected), 2) AS pair_expected, round(sum(expected) - sum(fact), 2) AS pair_shortfall, '
            .'round(sum(qty), 2) AS pair_quantity, '
            .sprintf('countIf(fact < expected * %s) AS pair_weak_months, ', SqlEscaper::number($weakRatio))
            .'count() AS pair_months '
            .'FROM ('.$this->monthly($period, $filters).') '
            .'GROUP BY product_name, warehouse '
            .sprintf(
                'HAVING pair_expected >= %s AND pair_weak_months >= %d AND pair_shortfall > 0',
                SqlEscaper::number($minExpected),
                $minWeakMonths,
            );

        $levels = 'SELECT grouping(product_name, warehouse) AS grouping_level, product_name, warehouse, '
            .'round(sum(pair_fact), 2) AS fact_total, round(sum(pair_expected), 2) AS expected_total, '
            .'round(sum(pair_shortfall), 2) AS shortfall, round(sum(pair_quantity), 2) AS quantity_total, '
            .'sum(pair_weak_months) AS weak_months, sum(pair_months) AS months_with_sales, '
            .'count() AS pairs, uniqExact(warehouse) AS stores '
            .'FROM ('.$pairs.') GROUP BY GROUPING SETS ((product_name, warehouse), (warehouse), ())';

        return 'SELECT grouping_level, product_name, warehouse, fact_total, expected_total, shortfall, quantity_total, '
            .'weak_months, months_with_sales, pairs, stores FROM ('
            .'SELECT *, row_number() OVER (PARTITION BY grouping_level ORDER BY shortfall DESC) AS position FROM ('.$levels.')'
            .sprintf(
                ') WHERE (grouping_level = %d AND position <= %d) OR (grouping_level = %d AND position <= %d) '
                    .'OR grouping_level = %d ORDER BY grouping_level, position',
                self::LEVEL_PAIR,
                $limit,
                self::LEVEL_STORE,
                $storeLimit,
                self::LEVEL_TOTAL,
            );
    }

    /**
     * Артикул и категория названных пар за окно.
     *
     * Отдельным запросом, а не столбцами общего: any(sku) и any(category) по всем строкам продаж
     * добавляют к проходу около трёх секунд ради десяти пар. Отбор по категории, если он есть,
     * повторяется — иначе «любая категория» пары вышла бы из строк, которых в расчёте не было.
     *
     * @param  array{start: string, end: string}  $period
     * @param  array<string, string|list<string>|null>  $filters
     * @param  list<array{product_name: string, warehouse: string}>  $pairs
     */
    public function pairDetails(array $period, array $filters, array $pairs): string
    {
        if ($pairs === []) {
            throw new \InvalidArgumentException('Сведения о паре требуют хотя бы одной пары товар — магазин.');
        }

        $category = $this->condition('category', $filters['category'] ?? null);

        return sprintf(
            'SELECT product_name, warehouse, any(sku) AS sku, any(category) AS category FROM %s WHERE %s%s AND (%s) '
                .'GROUP BY product_name, warehouse',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->window($period),
            $category === null ? '' : ' AND '.$category,
            $this->pairCondition($pairs),
        );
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
        if ($pairs === []) {
            throw new \InvalidArgumentException('Замер недобора требует хотя бы одной пары товар — магазин.');
        }

        return 'SELECT product_name, warehouse, '
            .'round(sum(fact), 2) AS fact_total, round(sum(expected), 2) AS expected_total, '
            .'round(sum(expected) - sum(fact), 2) AS shortfall, round(sum(qty), 2) AS quantity_total, '
            .'count() AS months_with_sales '
            .'FROM ('.$this->monthly($period, [], $this->pairCondition($pairs)).') '
            .'GROUP BY product_name, warehouse';
    }

    /**
     * Пары по месяцам: факт, количество и ожидание — доля товара в сети × размер магазина.
     *
     * Таблица читается один раз. Доля товара в сети (сумма товара за месяц), размер магазина
     * (сумма магазина за месяц) и размер сети (сумма за месяц) — оконные суммы по тем же
     * помесячным суммам пар, а не отдельные проходы.
     *
     * Отбор пар применяется ПОСЛЕ оконных сумм. Доля товара в сети и размер магазина
     * обязаны считаться по всем данным окна: иначе «доля в сети» превращается в долю внутри
     * фильтра, и ожидание становится самоисполняющимся — отобранная пара всегда выглядит нормальной.
     * Для отбора по категории она входит в ключ помесячных сумм: сумма товара за месяц
     * по-прежнему берётся по всем категориям, а сама пара — только по выбранной.
     *
     * @param  array{start: string, end: string}  $period
     * @param  array<string, string|list<string>|null>  $filters
     * @param  string|null  $pairCondition  Готовое условие на пары (товар, магазин) или null.
     */
    private function monthly(array $period, array $filters, ?string $pairCondition = null): string
    {
        $conditions = $this->conditions($filters);

        if ($pairCondition !== null) {
            $conditions[] = '('.$pairCondition.')';
        }

        $category = $this->condition('category', $filters['category'] ?? null) !== null ? 'category, ' : '';

        $base = sprintf(
            'SELECT product_name, warehouse, %1$stoStartOfMonth(date) AS m, sum(revenue) AS fact, sum(quantity) AS qty '
                .'FROM %2$s WHERE %3$s GROUP BY product_name, warehouse, %1$sm',
            $category,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->window($period),
        );

        $windowed = sprintf(
            'SELECT product_name, warehouse, %1$sm, fact, qty, '
                .'sum(fact) OVER (PARTITION BY product_name, m) AS product_total, '
                .'sum(fact) OVER (PARTITION BY warehouse, m) AS store_total, '
                .'sum(fact) OVER (PARTITION BY m) AS network_total '
                .'FROM (%2$s)',
            $category,
            $base,
        );

        return 'SELECT product_name, warehouse, m, sum(fact) AS fact, sum(qty) AS qty, '
            .'any(product_total) * any(store_total) / any(network_total) AS expected '
            .'FROM ('.$windowed.') '
            .($conditions === [] ? '' : 'WHERE '.implode(' AND ', $conditions).' ')
            .'GROUP BY product_name, warehouse, m';
    }

    /**
     * Окно продаж.
     *
     * Кавычки ставятся здесь: SqlEscaper::date проверяет формат и возвращает
     * саму дату, а без кавычек «date >= 2026-05-16» ClickHouse считает
     * арифметикой и сравнивает Date с числом.
     *
     * @param  array{start: string, end: string}  $period
     */
    private function window(array $period): string
    {
        return sprintf(
            "date >= '%s' AND date <= '%s'",
            SqlEscaper::date($period['start']),
            SqlEscaper::date($period['end']),
        );
    }

    /**
     * @param  array<string, string|list<string>|null>  $filters
     * @return list<string>
     */
    private function conditions(array $filters): array
    {
        $conditions = [];

        foreach ($filters as $column => $value) {
            $condition = $this->condition((string) $column, $value);

            if ($condition !== null) {
                $conditions[] = $condition;
            }
        }

        return $conditions;
    }

    /**
     * @param  list<array{product_name: string, warehouse: string}>  $pairs
     */
    private function pairCondition(array $pairs): string
    {
        $conditions = [];

        foreach ($pairs as $pair) {
            $conditions[] = sprintf(
                '(product_name = %s AND warehouse = %s)',
                SqlEscaper::literal($pair['product_name']),
                SqlEscaper::literal($pair['warehouse']),
            );
        }

        return implode(' OR ', $conditions);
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
