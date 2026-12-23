<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Support\NumberFormat;

final readonly class SalesAdviceReport
{
    public function __construct(private string $language) {}

    /**
     * @param  array{rows:list<array<string,string|int>>,filters:list<array{column:string,op:string,value:mixed}>,shops_only?:bool}  $selection
     * @return list<string>
     */
    public function labels(array $selection): array
    {
        $titles = ['store_number' => 'магазин №', 'store' => 'магазин', 'category' => 'категория', 'sku' => 'артикул', 'product_name' => 'название', 'unit' => 'единица'];
        $labels = [];
        if ($selection['rows']) {
            $labels[] = 'строк из прошлого списка — '.count($selection['rows']);
        }
        if ($selection['shops_only'] ?? false) {
            $labels[] = 'только магазины с номером';
        }
        // Несколько «=» по одной колонке — одна подпись: «категории: Колы, Квас … и ещё 17».
        $groups = [];
        foreach ($selection['filters'] as $filter) {
            if ($filter['op'] === '=') {
                $groups[$filter['column']][] = $this->label((string) $filter['value']);
            }
        }
        $many = ['store_number' => 'магазины №', 'store' => 'магазины:', 'category' => 'категории:', 'sku' => 'артикулы:', 'product_name' => 'названия:', 'unit' => 'единицы:'];
        $grouped = [];
        foreach ($selection['filters'] as $filter) {
            $names = $filter['op'] === '=' ? array_values(array_unique($groups[$filter['column']])) : [];
            if (count($names) > 1) {
                if (! isset($grouped[$filter['column']])) {
                    $grouped[$filter['column']] = true;
                    $labels[] = $many[$filter['column']].' '.implode(', ', array_slice($names, 0, 4)).(count($names) > 4 ? ' и ещё '.(count($names) - 4) : '');
                }

                continue;
            }
            $op = match (strtolower($filter['op'])) {
                'contains' => ' содержит ', '!=' => ' исключает ', default => ' ',
            };
            // Название точки из базы уже начинается со слова «Магазин».
            $named = $op === ' ' && $filter['column'] === 'store' && mb_stripos((string) $filter['value'], 'магазин') === 0;
            $labels[] = ($named ? '' : $titles[$filter['column']].$op).$this->label((string) $filter['value']);
        }

        return $labels ?: ['все доступные продажи'];
    }

    /**
     * @param  array<string,mixed>  $facts
     * @param  list<string>  $labels
     */
    public function compose(array $facts, array $labels): string
    {
        $now = $facts['current'];
        $before = $facts['previous'];
        $goal = $facts['goal'];
        $spot = $facts['spot'];
        $pair = $facts['pair'];
        $stock = $facts['stock'];
        $short = $idle = null;
        foreach ($stock ?? [] as $row) {
            if ((int) $row['is_shortage'] === 1) {
                $short ??= $row;
            } else {
                $idle ??= $row;
            }
        }

        $sales = '**Продажи за '.$facts['period_text'].'** · '.implode(', ', $labels).'. ';
        if ($facts['clipped']) {
            $sales .= 'Запрошенный период загружен не полностью, взял только полные дни. ';
        }
        if ($now === null) {
            $sales .= 'Продаж по отбору не нашёл. Причину по одному снимку запасов установить нельзя.';
        } else {
            $sales .= 'Выручка — '.$this->number($now['turnover']).' сомони, чеков — '.$this->number($now['receipts'])
                .', наименований — '.$now['names_count'].', точек — '.$now['locations'].'.';
            $units = [];
            foreach (['pieces' => 'шт', 'weight' => 'кг'] as $key => $unit) {
                if ((float) $now[$key] !== 0.0) {
                    $units[] = $this->number($now[$key]).' '.$unit;
                }
            }
            if ($units) {
                $sales .= ' Продано '.implode(' и ', $units).'.';
            }
            if ($now['unknown_units'] > 0) {
                $sales .= ' Строк без единицы измерения — '.$now['unknown_units'].', их количество в штуках и килограммах не учитывалось.';
            }
            if ($before) {
                $sales .= "\n\n".'За '.$facts['comparison_text'].' при тех же днях недели выручка была '.$this->number($before['turnover']).' сомони, чеков — '.$this->number($before['receipts']).'.';
            }
            if ($now['per_receipt'] !== null) {
                $sales .= ' На чек по отбору '.(isset($before['per_receipt']) ? 'приходилось '.$this->number($before['per_receipt']).', теперь ' : '')
                    .'— '.$this->number($now['per_receipt']).' сомони.';
            }
            if ($now['receipts'] < 30 || $now['receipts'] < 3 * $now['items']) {
                $sales .= ' Наблюдений мало. По такой выборке рано судить о постоянном спросе.';
            }
            if ($facts['selected_rows'] > 0) {
                $sales .= ' Выводы относятся только к выбранному списку. Низкая выручка может объясняться и низкой ценой товара.';
            }
            if ($now['missing_cost'] > 0) {
                $sales .= "\n\n".'Нет себестоимости в '.$this->number($now['missing_cost']).' из '.$this->number($now['sales_lines']).' строк. До сверки затрат скидку рекомендовать нельзя.';
            } elseif ($now['known_profit'] !== null) {
                $sales .= ' Валовая маржа — '.$this->number($now['known_profit']).' сомони.';
            }
        }

        $actions = [];
        if ($goal === 'margin' && $spot) {
            $actions[] = $spot['unpriced_revenue'] > 0
                ? $this->item($spot).' — на '.$this->number($spot['unpriced_revenue']).' сомони продаж нет себестоимости. Сверьте приходные документы и пересчитайте маржу до изменения цен.'
                : $this->item($spot).' — маржа по строкам с известной себестоимостью '.$this->number($spot['profit_amount']).' сомони. Сверьте закупочную цену и скидки в чеках, затем проверьте возможность пересмотра условий поставки.';
        }
        if ($goal === 'price' && isset($spot['price_now'], $spot['unit'])) {
            $change = match (true) {
                ! isset($spot['price_before']) => '',
                (float) $spot['price_before'] === (float) $spot['price_now'] => 'в обоих периодах одинакова — ',
                default => 'изменилась с '.$this->number($spot['price_before']).' до ',
            };
            $actions[] = $this->item($spot).' — средняя цена продажи за '.$spot['unit'].' '.$change
                .$this->number($spot['price_now']).' сомони. Сверьте ценник с кассой. Для проверки влияния цены оставьте выкладку и наличие одинаковыми, сначала определите допустимую цену по себестоимости.';
        }
        if ($short && in_array($goal, ['sales', 'stock'], true)) {
            $actions[] = $this->item($short).' — учётный остаток на '.NumberFormat::date($short['as_of'], $this->language).' составил '.$this->number($short['available']).' '.$short['unit']
                .($short['available'] < 0
                    ? '. Отрицательный остаток требует сверки. Проверьте резерв, приход и фактическое количество до заказа товара.'
                    : '. Есть риск нехватки по темпу продаж за последние '.$facts['demand_days'].' дней по '.NumberFormat::date($short['sales_through'], $this->language)
                        .'. Проверьте полку и склад сегодня. Если нехватка сохранилась, пополните полку до запуска акции.');
        }
        if ($idle && in_array($goal, ['stock', 'sales'], true)) {
            $actions[] = $this->item($idle).' — на '.NumberFormat::date($idle['as_of'], $this->language).' доступно '.$this->number($idle['available']).' '.$idle['unit']
                .', дней без продаж по '.NumberFormat::date($idle['sales_through'], $this->language).' — '.$idle['days_without_sales']
                .'. Пересчитайте остаток и проверьте, что товар предназначен для продажи и есть на полке. Если да, протестируйте более заметное место без скидки.';
        }
        if ($pair && $spot) {
            $actions[] = $this->item($spot).'. Вместе с этим товаром брали «'.$this->label($pair['product_name']).'» в '.$this->number($pair['together']).' из '.$this->number($spot['receipt_count'])
                .' чеков ('.$this->number($pair['with_pct']).' %). В чеках без первого товара доля второго — '.$this->number($pair['without_pct'])
                .' %. Проверьте совместную выкладку без изменения цены. Совпадение в чеке само по себе не доказывает эффект.';
        } elseif ($spot && in_array($goal, ['sales', 'basket'], true) && $before && $spot['lost_revenue'] > 0) {
            $actions[] = $this->item($spot).' — в прошлом периоде выручка составила '.$this->number($spot['amount_before']).' сомони'
                .($spot['receipt_count'] > 0 ? ', в выбранном — '.$this->number($spot['amount_now']).' сомони.' : ', в выбранном периоде чеков с этим товаром не найдено.')
                .' Проверьте, остался ли товар в ассортименте и были ли поставки. Истории наличия на полке здесь нет.';
        }

        if (! empty($facts['stock_closed'])) {
            $sales .= ' Остатки не проверялись: у вашей роли нет права «Остатки и склады».';
        } elseif ($stock === null) {
            $sales .= ' Проверить остатки не удалось.';
        } elseif ($goal === 'stock' && ! $idle) {
            $sales .= ' Запаса без продаж за '.$facts['demand_days'].' дней и более в магазинах с известной единицей не найдено.';
        }
        if ($goal === 'basket' && ! $pair) {
            $actions[] = 'Убедительной пары для совместной выкладки подтвердить не удалось. Проверьте предложение сопутствующего товара на кассе в одной точке и измерьте, меняется ли средний чек.';
        }
        if (! $actions) {
            $actions[] = ($spot ? $this->item($spot).' — чеков с товаром '.$spot['receipt_count'].'. ' : '')
                .'Уточните наличие и назначение товара в магазине. Для товара в свободной продаже попробуйте поменять только место выкладки.';
        }
        $metric = match ($goal) {
            'basket' => 'сумму на чек и долю чеков с обоими товарами',
            'price', 'margin' => 'валовую маржу и количество продаж по каждому товару',
            'stock' => 'дни запаса, объём продаж и списания',
            default => 'число чеков с товаром на тысячу чеков магазина и валовую маржу',
        };
        $test = '**Как проверить гипотезу.** Меняйте одно условие за раз. Сравните '.$metric.' за '.$facts['test_days']
            .' дней до и после изменения с динамикой в похожей точке без изменений. Учитывайте наличие товара и дни недели. Если покупок мало, продлите наблюдение.';

        $lead = match (true) {
            $goal === 'sales' && $short && $idle && isset($short['sku'], $idle['sku']) && $short['sku'] === $idle['sku'] && $short['store'] !== $idle['store'] => '**Начните со сверки одного и того же товара в двух магазинах.** Если в одной точке подтвердится избыток, а в другой есть спрос и нехватка, проверьте возможность перемещения до новой закупки.',
            $goal === 'sales' && $now && $now['missing_cost'] > 0 => '**Начните с проверки наличия и себестоимости.** Общая скидка может снизить маржу даже при росте продаж.',
            $goal === 'price' && $now && $now['missing_cost'] > 0 => '**Пока рано выбирать размер скидки.** Сначала уточните затраты по выбранному товару.',
            default => null,
        };

        return implode("\n\n", array_filter([$lead, $sales, "**Что проверить в первую очередь**\n\n- ".implode("\n- ", $actions), $test]));
    }

    /** @param  array<string,scalar|null>  $row */
    private function item(array $row): string
    {
        return '«'.$this->label($row['product_name']).'», '.$this->label($row['store']);
    }

    private function label(string $text): string
    {
        return htmlspecialchars((string) preg_replace('/[\r\n]+/u', ' ', $text), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function number(int|float|string $value): string
    {
        $decimals = (float) $value === round((float) $value) ? 0 : (round((float) $value, 2) === (float) $value ? 2 : 3);

        return NumberFormat::number((float) $value, $decimals, $this->language, "\u{00A0}");
    }
}
