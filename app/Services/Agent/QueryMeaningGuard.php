<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\DTO\ToolCall;
use App\Services\Analytics\PeriodResolver;
use App\Support\PlaceMatcher;

/**
 * Проверяет смысл результата независимо от текста модели. Для одного среза
 * условия должны выполниться вместе, а не по одному в разных запросах.
 */
final class QueryMeaningGuard
{
    private const SALES_METRICS = [
        'revenue' => '/\b(?:выручк|товарооборот)/u',
        'cost' => '/\bсебестоимост/u',
        'margin' => '/\bмарж(?:а|и|у|е|ой|ей)?\b/u',
        'margin_percent' => '/\b(?:рентабельност|маржинальност)/u',
        'markup_percent' => '/\bнаценк/u',
        'average_check' => '/\bсредн\p{L}*\s+чек/u',
        'orders_count' => '/\b(?:сколько|число|количеств\p{L}*)\s+(?:было\s+)?чеков\b/u',
    ];

    public const BREAKDOWNS = [
        'магазинам' => ['warehouse'],
        'категориям' => ['category'],
        'товарам' => ['product_name', 'sku'],
        'артикулам' => ['sku'],
        'дням' => ['day', 'date'],
        'неделям' => ['week'],
        'месяцам' => ['month'],
        'годам' => ['year'],
    ];

    public function __construct(private readonly PeriodResolver $periods = new PeriodResolver) {}

    /** @param list<ToolCall> $calls */
    public function clarification(string $question, array $calls): ?string
    {
        $pivots = [];
        foreach ($calls as $call) {
            if (($call->result['success'] ?? false) !== true) {
                continue;
            }
            if ($call->name !== 'run_pivot_query') {
                return null;
            }
            $data = $call->result['data'] ?? [];
            if (! isset($data['table'], $data['measures']) || empty($data['rows']) || ! empty($data['filter_value_not_found'])) {
                return null;
            }
            $pivots[] = $call;
        }
        if ($pivots === []) {
            return null;
        }

        $q = mb_strtolower(QuestionLexicon::expand($question)['text']);
        $clean = (string) preg_replace('/[«“"][^»”"]+[»”"]/u', ' ', $q);
        if (preg_match('/\b(?:сравн|сопостав|относительн|против|динамик|измен|почему|разниц|прогноз|поочередн|отдельно|либо|или\b)|[;?]\s*\p{L}/u', $clean)) {
            return null;
        }

        $reasons = [];
        foreach ($pivots as $call) {
            $reason = $this->mismatch($q, $clean, $call);
            if ($reason === null) {
                return null;
            }
            $reasons[] = $reason;
        }
        if (count(array_unique($reasons)) > 1) {
            return 'Не получилось применить все условия одновременно. Уточните, пожалуйста, какой показатель и какой отбор нужно сопоставить.';
        }

        return 'Не получилось применить все условия запроса. Уточните, пожалуйста, '.$reasons[0].'.';
    }

    private function mismatch(string $question, string $clean, ToolCall $call): ?string
    {
        $data = $call->result['data'];
        $args = $call->arguments;
        $measures = array_is_list($data['measures']) ? $data['measures'] : array_keys($data['measures']);
        $dimensions = $data['dimensions'] ?? $args['dimensions'] ?? [];
        $register = (new SchemaVocabulary)->registerNamedIn($clean);
        if ($register !== null && ($register['table'] !== $data['table'] || ! in_array($register['measure'], $measures, true))) {
            return 'источник и показатель';
        }

        if ($register === null && $data['table'] !== 'sales' && preg_match('/^\s*(?:покажи\s+)?(?:выручка|выручку|средний чек|количество чеков)\s+(?:за|по|в)\s/u', $clean)
            && ! preg_match('/карт|возврат|постав|списан|заказ|скидк|бонус|оплат|достав|касс/u', $clean)) {
            return 'источник продаж';
        }

        if ($data['table'] === 'sales' && ! preg_match('/\b(?:дол[яию]|процент|отношени|прирост|потер|услови|больше|меньше|выше|ниже|порог|без\s+продаж)|%/u', $clean)) {
            foreach (self::SALES_METRICS as $metric => $pattern) {
                if (preg_match($pattern, $clean) && ! in_array($metric, $measures, true)) {
                    return 'показатель для расчёта';
                }
            }
        }

        $names = implode('|', array_keys(self::BREAKDOWNS));
        if (! preg_match('/\b(?:сколько|всего|итог|кроме|исключая|вместе|суммарно|в\s+целом)\b/u', $clean)
            && preg_match_all('/\bпо\s+(?:всем\s+)?(?:'.$names.')\b(?:(?:\s+и\s+|,\s*)(?:'.$names.')\b)*/u', $clean, $groups)) {
            foreach ($groups[0] as $phrase) {
                preg_match_all('/\b(?:'.$names.')\b/u', $phrase, $requested);
                foreach ($requested[0] as $name) {
                    if (! array_intersect(self::BREAKDOWNS[$name], $dimensions)) {
                        return 'разбивку по '.$name;
                    }
                }
            }
        }

        if (preg_match('/\b(?:топ|top|первы[ех])[\s-]*(\d{1,3})\b/u', $clean, $top)
            && ! isset($args['within_top']) && ! preg_match('/\b(?:из|в)\s+топ|дол[яию]/u', $clean)
            && ($data['truncated'] ?? false) && (int) ($args['limit'] ?? 0) < (int) $top[1]) {
            return 'число позиций рейтинга';
        }

        $ascending = preg_match('/\b(?:по возрастанию|наименьш|сам\p{L}*\s+низк)/u', $clean);
        $descending = preg_match('/\b(?:по убыванию|наибольш|сам\p{L}*\s+высок)/u', $clean);
        if ($ascending !== $descending && isset($args['order_direction']) && in_array($args['order_by'] ?? null, $measures, true)
            && ($data['truncated'] ?? false) && $args['order_direction'] !== ($ascending ? 'asc' : 'desc')) {
            return 'направление сортировки';
        }

        if (preg_match_all('/\b(категори\p{L}*|магазин\p{L}*|склад\p{L}*)\s+[«“"]([^»”"]+)[»”"]/u', $question, $names, PREG_SET_ORDER)) {
            foreach ($names as [, $kind, $value]) {
                $column = str_starts_with($kind, 'категори') ? 'category' : 'warehouse';
                $negative = preg_match('/(?:кроме|исключая|без)\s+'.preg_quote($kind, '/').'\s+[«“"]'.preg_quote($value, '/').'[»”"]/u', $question) === 1;
                $selection = $data['catalog_selection'] ?? [];
                if (! $negative && $column === 'category' && ($selection['requested'] ?? null) === trim($value)
                    && ! empty($selection['categories']) && ($args['catalog_request']['name'] ?? null) === trim($value)) {
                    continue;
                }
                if (! $this->matchesFilter($args['filters'] ?? [], $column, $value, $negative)) {
                    return $negative ? 'исключение из отбора' : 'название для отбора';
                }
            }
        }

        // Магазин назван словами без кавычек («в магазине Ф1 Исфара2»), а в выполненном запросе отбора по магазину нет: название
        // пропало молча, и вопрос о магазине отвечен итогом по всей сети. Проверка не зависит от того, нашёл ли поиск магазин.
        if ($this->namesAStoreWithoutFilter($clean, $args, $dimensions)) {
            return 'название магазина для отбора';
        }

        if (preg_match('/\bпо\s+(?:всем\s+)?(категориям|магазинам|складам)\s*,?\s*(?:кроме|исключая)\s+[«“"]([^»”"]+)[»”"]/u', $question, $excluded)) {
            $column = $excluded[1] === 'категориям' ? 'category' : 'warehouse';
            if (! $this->matchesFilter($args['filters'] ?? [], $column, $excluded[2], true)) {
                return 'исключение из отбора';
            }
        }

        $period = $data['requested_period'] ?? $data['period'] ?? [];
        if (isset($period['start'], $period['end']) && preg_match('/\bс\s+(\d{4}-\d{2}-\d{2})\s+по\s+(\d{4}-\d{2}-\d{2})\b/u', $clean, $dates)
            && ($period['start'] !== $dates[1] || $period['end'] !== $dates[2])) {
            return 'границы периода';
        }
        if (isset($period['start'], $period['end']) && preg_match('/\b(?:за|в)\s+(?:январ|феврал|март|апрел|ма[йяе]|июн|июл|август|сентябр|октябр|ноябр|декабр)\p{L}*\s+20\d\d\b/u', $clean)) {
            $months = $this->periods->monthsNamedIn($clean);
            if (count($months) === 1 && ($period['start'] < $months[0]['start'] || $period['end'] > $months[0]['end'])) {
                return 'месяц и год';
            }
        }

        // Единственный названный месяц («за октябрь») обязан совпасть с окном запроса: иначе вопрос отвечен за другие даты.
        if (isset($period['start'], $period['end']) && ! preg_match('/\b(?:с|от)\s+\d|\bпо\s+\d|последн|прошл|предыдущ|квартал|год/u', $clean)) {
            $months = $this->periods->monthsNamedIn($this->withoutStoreNamesFor($clean));
            if (count($months) === 1 && ($period['start'] < $months[0]['start'] || $period['end'] > $months[0]['end'])) {
                return 'период';
            }
        }

        return null;
    }

    /**
     * Текст без слов, которые читаются как месяц внутри названий («Магазин Амид-10 (Ф3 Истаравшан1)» не называет месяцев).
     */
    private function withoutStoreNamesFor(string $text): string
    {
        return (string) preg_replace('/\([^)]*\)/u', ' ', $text);
    }

    /**
     * Назван ли конкретный магазин («в магазине Ф1 Исфара2»), когда в запросе нет ни отбора, ни разреза по магазину.
     *
     * Слово после «магазин» в единственном числе — название, если оно не общее («сети», «всех») и не вопросительное.
     *
     * @param  array<string, mixed>  $args
     * @param  list<string>  $dimensions
     */
    private function namesAStoreWithoutFilter(string $clean, array $args, array $dimensions): bool
    {
        if (in_array('warehouse', $dimensions, true) || isset($args['warehouse']) || isset($args['warehouses'])
            || array_filter((array) ($args['filters'] ?? []), static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) === 'warehouse') !== []) {
            return false;
        }

        $stop = 'за|в|во|на|по|с|со|до|и|а|для|у|из|от|к|кроме|без|сколько|какой|какая|какие|какое|где|когда|есть|был|была|были|сети|сеть|всех|всего|каждый|каждого|каждом|этот|этого|этом|любой|любого|любом|нашего|нашем|целом|среднем|продаж|выручка|выручки|товар|товара|товаров';

        if (preg_match('/(?<![\p{L}])(?:в\s+)?магазин(?:а|е|у|ом)?\s+((?:(?!(?:'.$stop.')(?![\p{L}\d]))[\p{L}\d\-]+\s*){1,4})/u', $clean, $match) !== 1) {
            return false;
        }

        $name = trim($match[1]);

        // Название — это слово из четырёх букв и больше или слово с цифрой («Ф1», «Амид-4»); частица и число месяца названием не бывают.
        return preg_match('/[\p{L}]{4,}|[\p{L}]+\d|\d+[\p{L}]/u', $name) === 1
            && $this->periods->monthsNamedIn($name) === [];
    }

    /** @param list<array<string, mixed>> $filters */
    private function matchesFilter(array $filters, string $column, string $value, bool $negative): bool
    {
        $operators = $negative ? ['ne', 'not_in'] : ['eq', 'in', 'contains', 'word_starts', 'starts_with'];
        foreach ($filters as $filter) {
            if (($filter['column'] ?? null) !== $column || ! in_array($filter['operator'] ?? 'eq', $operators, true)) {
                continue;
            }
            foreach ((array) ($filter['value'] ?? $filter['values'] ?? []) as $candidate) {
                if (! is_scalar($candidate)) {
                    continue;
                }
                $actual = mb_strtolower(trim((string) $candidate));
                if ($actual === trim($value) || ($column === 'warehouse' && PlaceMatcher::mentions(PlaceMatcher::tokens($actual), trim($value)))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<QueryPlan> $plans */
    public function missingSelection(string $question, array $plans): ?string
    {
        $request = CatalogMatcher::request($question);
        if ($request === null || ! preg_match('/\b(?:выруч|марж|продаж|прода[лню]|оборот|запас|остат|себестоим|списан|прибыл|закуп|возврат)/iu', $question)
            || ($request['kind'] === 'category' && ! preg_match('/\bкатегори[яиюе]\s+[«“"]/iu', $question))) {
            return null;
        }
        $product = $request['kind'] === 'product';
        $columns = $product ? ['product_name', 'name', 'sku'] : ['category', 'department'];
        foreach ($plans as $plan) {
            $args = $plan->arguments;
            if (isset($args['catalog_request']) || ! in_array($plan->tool, ['run_pivot_query', 'analyze_trend'], true)
                || array_intersect($columns, array_column($args['filters'] ?? [], 'column'))
                || array_intersect($columns, array_keys($args))) {
                return null;
            }
        }
        if ($plans === [] && $product) {
            return null;
        }

        return 'Не удалось сохранить отбор «'.$request['name'].'» вместе с остальными условиями. Уточните '.($product ? 'артикул товара' : 'категорию или состав отдела').'.';
    }
}
