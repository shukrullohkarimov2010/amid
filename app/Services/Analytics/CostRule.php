<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Одно определение маржи на всё приложение: чат, дашборды, уведомления, окно «по магазинам» и инструменты.
 *
 * В части строк продаж себестоимость не заведена (нули и копейки), и «выручка минус себестоимость» даёт по ним
 * всю выручку как прибыль. Поэтому маржа и проценты от неё считаются только по строкам с известной себестоимостью.
 *
 * Колонки названы вместе с таблицей: без этого ClickHouse принимает `revenue` и `cost` за одноимённые псевдонимы
 * агрегатов того же запроса и отклоняет его (ILLEGAL_AGGREGATION). Суммы пустые (NULL), а не нулевые, когда
 * себестоимости нет ни в одной строке: «маржа неизвестна» и «маржа ноль» — разные ответы.
 */
final class CostRule
{
    /** Себестоимость заведена, если её модуль больше этой доли выручки строки. */
    public const RATIO = 0.01;

    public const KNOWN = 'abs(sales.cost) > abs(sales.revenue) * 0.01';

    public const MARGIN = 'sum(if('.self::KNOWN.', sales.margin, NULL))';

    /** Выручка строк с известной себестоимостью: знаменатель процента маржи. */
    public const REVENUE = 'sum(if('.self::KNOWN.', sales.revenue, NULL))';

    public const COST = 'sum(if('.self::KNOWN.', sales.cost, NULL))';

    public const MARGIN_PERCENT = '100 * '.self::MARGIN.' / nullIf('.self::REVENUE.', 0)';

    public const MARKUP_PERCENT = '100 * '.self::MARGIN.' / nullIf('.self::COST.', 0)';
}
