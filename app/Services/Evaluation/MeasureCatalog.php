<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Собственный словарь оценки: что считать показателем и как это называют по-русски, по-таджикски и по-английски.
 *
 * Это не копия семантического слоя приложения, а независимое определение показателей для эталона:
 * выражение SQL записано здесь отдельно, и расхождение с приложением обнаружит сверка чисел.
 * Название столбца и таблицы берётся из живой схемы (SchemaProfile): показатель попадает в набор,
 * только если все его столбцы существуют, поэтому словарь не навязывает схему, а лишь называет её части.
 */
final class MeasureCatalog
{
    /**
     * @return array<string, array{table: string, expr: string, requires: list<string>, kind: string, names: array<string, list<string>>, by: array<string, string>, store_column: ?string}>
     */
    public static function measures(): array
    {
        return [
            'revenue' => [
                'table' => 'sales', 'expr' => 'sum(revenue)', 'requires' => ['revenue'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['выручка', 'сумма продаж'], 'tg' => ['даромад', 'маблағи фурӯш'], 'en' => ['revenue', 'sales amount']],
                'by' => ['ru' => 'выручке', 'tg' => 'аз рӯи даромад', 'en' => 'revenue'],
            ],
            'quantity' => [
                'table' => 'sales', 'expr' => 'sum(quantity)', 'requires' => ['quantity'], 'kind' => 'quantity', 'store_column' => 'warehouse',
                'names' => ['ru' => ['количество проданных товаров', 'сколько единиц товара продано'], 'tg' => ['миқдори молҳои фурӯхташуда'], 'en' => ['quantity sold', 'units sold']],
                'by' => ['ru' => 'количеству проданного', 'tg' => 'аз рӯи миқдори фурӯхташуда', 'en' => 'quantity sold'],
            ],
            'checks' => [
                'table' => 'sales', 'expr' => 'uniqExact(document_id)', 'requires' => ['document_id'], 'kind' => 'count', 'store_column' => 'warehouse',
                'names' => ['ru' => ['количество чеков', 'число чеков'], 'tg' => ['шумораи чекҳо'], 'en' => ['number of receipts', 'receipt count']],
                'by' => ['ru' => 'количеству чеков', 'tg' => 'аз рӯи шумораи чекҳо', 'en' => 'number of receipts'],
            ],
            'avg_check' => [
                'table' => 'sales', 'expr' => 'sum(revenue) / uniqExact(document_id)', 'requires' => ['revenue', 'document_id'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['средний чек'], 'tg' => ['чеки миёна'], 'en' => ['average check', 'average receipt']],
                'by' => ['ru' => 'среднему чеку', 'tg' => 'аз рӯи чеки миёна', 'en' => 'average check'],
            ],
            'margin' => [
                'table' => 'sales', 'expr' => 'sum(margin)', 'requires' => ['margin'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['маржа', 'валовая прибыль'], 'tg' => ['маржа'], 'en' => ['margin', 'gross profit']],
                'by' => ['ru' => 'марже', 'tg' => 'аз рӯи маржа', 'en' => 'margin'],
            ],
            'cost' => [
                'table' => 'sales', 'expr' => 'sum(cost)', 'requires' => ['cost'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['себестоимость продаж'], 'tg' => ['арзиши аслии фурӯш'], 'en' => ['cost of sales']],
                'by' => ['ru' => 'себестоимости', 'tg' => 'аз рӯи арзиши аслӣ', 'en' => 'cost of sales'],
            ],
            'margin_percent' => [
                'table' => 'sales', 'expr' => '100 * sum(margin) / sum(revenue)', 'requires' => ['margin', 'revenue'], 'kind' => 'percent', 'store_column' => 'warehouse',
                'names' => ['ru' => ['рентабельность', 'маржинальность в процентах'], 'tg' => ['рентабелӣ'], 'en' => ['profitability', 'margin percent']],
                'by' => ['ru' => 'рентабельности', 'tg' => 'аз рӯи рентабелӣ', 'en' => 'profitability'],
            ],
            'markup_percent' => [
                'table' => 'sales', 'expr' => '100 * sum(margin) / sum(cost)', 'requires' => ['margin', 'cost'], 'kind' => 'percent', 'store_column' => 'warehouse',
                'names' => ['ru' => ['наценка в процентах', 'торговая наценка'], 'tg' => ['афзуда ба нарх'], 'en' => ['markup']],
                'by' => ['ru' => 'наценке', 'tg' => 'аз рӯи афзуда', 'en' => 'markup'],
            ],
            'customer_returns' => [
                'table' => 'customer_returns', 'expr' => 'sum(amount)', 'requires' => ['amount'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['возвраты от покупателей', 'сумма возвратов покупателей'], 'tg' => ['баргардонидани харидорон'], 'en' => ['customer returns']],
                'by' => ['ru' => 'возвратам покупателей', 'tg' => 'аз рӯи баргардонӣ', 'en' => 'customer returns'],
            ],
            'supplier_returns' => [
                'table' => 'supplier_returns', 'expr' => 'sum(amount)', 'requires' => ['amount', 'supplier'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['возвраты поставщикам', 'сумма возвратов поставщику'], 'tg' => ['баргардонидан ба таъминкунанда'], 'en' => ['returns to suppliers']],
                'by' => ['ru' => 'возвратам поставщикам', 'tg' => 'аз рӯи баргардонӣ ба таъминкунанда', 'en' => 'returns to suppliers'],
            ],
            'writeoffs' => [
                'table' => 'writeoffs', 'expr' => 'sum(amount)', 'requires' => ['amount'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['списания', 'сумма списаний'], 'tg' => ['хорикунӣ'], 'en' => ['write-offs']],
                'by' => ['ru' => 'списаниям', 'tg' => 'аз рӯи хорикунӣ', 'en' => 'write-offs'],
            ],
            'purchases' => [
                'table' => 'purchases', 'expr' => 'sum(amount)', 'requires' => ['amount', 'supplier'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['закупки у поставщиков', 'сумма закупок'], 'tg' => ['харид аз таъминкунандагон'], 'en' => ['purchases from suppliers']],
                'by' => ['ru' => 'закупкам', 'tg' => 'аз рӯи харид', 'en' => 'purchases'],
            ],
            'receipts' => [
                'table' => 'receipts', 'expr' => 'sum(amount)', 'requires' => ['amount', 'supplier'], 'kind' => 'money', 'store_column' => 'warehouse',
                'names' => ['ru' => ['приход товара', 'сумма поступлений товара'], 'tg' => ['воридоти мол'], 'en' => ['goods receipts']],
                'by' => ['ru' => 'приходу товара', 'tg' => 'аз рӯи воридот', 'en' => 'goods receipts'],
            ],
        ];
    }

    /**
     * Показатели, чьи таблица и столбцы реально есть в витрине.
     *
     * @return array<string, array{table: string, expr: string, requires: list<string>, kind: string, names: array<string, list<string>>, by: array<string, string>, store_column: ?string}>
     */
    public static function available(SchemaProfile $profile): array
    {
        $result = [];

        foreach (self::measures() as $id => $definition) {
            if (! isset($profile->columns[$definition['table']]['date'])) {
                continue;
            }

            if (($profile->tables[$definition['table']]['rows'] ?? 0) === 0) {
                continue;
            }

            $present = true;

            foreach ($definition['requires'] as $column) {
                if (! $profile->hasColumn($definition['table'], $column)) {
                    $present = false;
                }
            }

            if ($present) {
                $result[$id] = $definition;
            }
        }

        return $result;
    }

    /**
     * Единицы оси времени для группировки.
     *
     * @return array<string, string>
     */
    public static function timeGrains(): array
    {
        return [
            'day' => 'toString(date)',
            'week' => 'toString(toMonday(date))',
            'month' => 'toString(toStartOfMonth(date))',
            'weekday' => 'toString(toDayOfWeek(date))',
        ];
    }
}
