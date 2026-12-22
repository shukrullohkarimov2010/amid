<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;

/**
 * Служебные колонки, которые запрос добавил для себя: в ответ и виджеты они идут, только если о них спросили.
 *
 * Значения остаются в результате запроса и доступны проверке чисел; скрывается только показ.
 */
final class TopicColumns
{
    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @return list<string> имена колонок не по теме вопроса
     */
    public static function offTopic(string $question, SqlResult $result, array $meanings): array
    {
        $question = mb_strtolower($question);
        $hasProduct = array_filter(array_keys($meanings), static fn (string $name): bool => preg_match('/^(?:product(?:_name)?|item_name|name)$/i', $name) === 1) !== [];
        $hidden = [];

        foreach ($meanings as $name => $meaning) {
            $title = mb_strtolower($meaning->title);
            $money = $meaning->kind === ColumnMeaning::MONEY || $meaning->kind === ColumnMeaning::PERCENT;

            $coverage = ! $money
                && (preg_match('/^(?:day_complete|is_complete|day_is_complete|days_with_data|days_in_data|data_days|full_days|loaded_days|days_loaded|days_count|days_in_period|days_in_week|days_in_month)$/i', $name) === 1
                    || preg_match('/загружен\p{L}*\s+(?:ли\s+)?(?:полностью|целиком)|дн(?:ей|и)\s+с\s+данными|полных\s+дней|загруженных\s+дней|дней\s+в\s+(?:периоде|месяце|неделе)/u', $title) === 1)
                && preg_match('/сколько\s+дней|за\s+сколько|загружен/u', $question) !== 1;

            $snapshot = count($result->rows) > 1
                && (preg_match('/^(?:as_of|snapshot_date|stock_date|balance_date|data_date)$/i', $name) === 1
                    || preg_match('/дата\s+(?:остатк|среза|выгрузк|данных)/u', $title) === 1)
                && count(array_unique(array_column($result->rows, $name))) === 1
                && preg_match('/на какую дату|когда/u', $question) !== 1;

            $code = $hasProduct
                && (preg_match('/^(?:sku|article|item_sku|product_code|code)$/i', $name) === 1 || preg_match('/^артикул$|^код(?: товара)?$/u', $title) === 1)
                && preg_match('/артикул|\bкод|sku|штрих/u', $question) !== 1;

            $quality = $meaning->kind !== ColumnMeaning::MONEY
                && (preg_match('/without_cost|no_cost|missing_cost/i', $name) === 1 || preg_match('/без\s+себестоимост/u', $title) === 1)
                && preg_match('/себестоим|марж|наценк/u', $question) !== 1;

            if ($coverage || $snapshot || $code || $quality) {
                $hidden[] = $name;
            }
        }

        // Если кроме служебных ничего нет, они и есть ответ.
        return count($hidden) === count($meanings) ? [] : $hidden;
    }
}
