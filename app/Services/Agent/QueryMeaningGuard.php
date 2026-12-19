<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\MeaningFinding;
use App\DTO\Agent\MeaningMismatch;
use App\DTO\Agent\QueryPlan;
use App\DTO\ToolCall;
use App\Services\Analytics\PeriodResolver;
use App\Support\PlaceMatcher;

/**
 * Проверяет смысл результата независимо от текста модели. Для одного среза
 * условия должны выполниться вместе, а не по одному в разных запросах.
 *
 * Находки типизированы (`findings()`): по виду расхождения и ожидаемому значению вызов можно перестроить
 * (`MeaningRepair`), а прежний текст уточнения (`clarification()`) строится из тех же находок и не меняется.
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
        // Длиннее — раньше: «по дням недели» разрез по дню недели, а не по дате.
        'дням недели' => ['weekday'],
        'дням' => ['day', 'date'],
        'неделям' => ['week'],
        'месяцам' => ['month'],
        'годам' => ['year'],
    ];

    public function __construct(private readonly PeriodResolver $periods = new PeriodResolver) {}

    /** @param list<ToolCall> $calls */
    public function clarification(string $question, array $calls): ?string
    {
        $verdict = $this->findings($question, $calls);
        if ($verdict === []) {
            return null;
        }

        // Просили показать, что внутри, а посчитано число: причина не в показателе или периоде, и обычное «уточните
        // показатель» увело бы в сторону.
        foreach ($verdict as $item) {
            if ($item['findings'][0]->kind === MeaningMismatch::AnswerShape) {
                return 'Вы просили показать, что внутри (товары, позиции чека), а по этому запросу посчитано только число. '
                    .'Уточните, что показать: например, «покажи один чек на сумму больше 1500 за ноябрь» или «какие товары чаще всего покупают».';
            }
        }

        $reasons = array_map(static fn (array $item): string => $item['findings'][0]->reason, $verdict);
        if (count(array_unique($reasons)) > 1) {
            return 'Не получилось применить все условия одновременно. Уточните, пожалуйста, какой показатель и какой отбор нужно сопоставить.';
        }

        return 'Не получилось применить все условия запроса. Уточните, пожалуйста, '.$reasons[0].'.';
    }

    /**
     * Расхождения вопроса с посчитанным в виде, пригодном для исправления вызова.
     *
     * Пусто, когда проверять нечего или хотя бы один расчёт вопросу соответствует: ровно тогда `clarification()` молчит.
     * Иначе по каждому расчёту — все найденные расхождения; первое из них даёт слова для уточнения.
     *
     * @param  list<ToolCall>  $calls
     * @return list<array{call: ToolCall, findings: non-empty-list<MeaningFinding>}>
     */
    public function findings(string $question, array $calls): array
    {
        $pivots = [];
        foreach ($calls as $call) {
            if (($call->result['success'] ?? false) !== true) {
                continue;
            }
            if ($call->name !== 'run_pivot_query') {
                return [];
            }
            $data = $call->result['data'] ?? [];
            if (! isset($data['table'], $data['measures']) || empty($data['rows']) || ! empty($data['filter_value_not_found'])) {
                return [];
            }
            $pivots[] = $call;
        }
        if ($pivots === []) {
            return [];
        }

        $q = mb_strtolower(QuestionLexicon::expand($question)['text']);
        $clean = (string) preg_replace('/[«“"][^»”"]+[»”"]/u', ' ', $q);
        if (preg_match('/\b(?:сравн|сопостав|относительн|против|динамик|измен|почему|разниц|прогноз|поочередн|отдельно|либо|или\b)|[;?]\s*\p{L}/u', $clean)) {
            return [];
        }

        // Названия в кавычках сверяются в нижнем регистре, а ожидаемое значение отдаётся в написании вопроса.
        $spelling = [];
        if (preg_match_all('/[«“"]([^»”"]+)[»”"]/u', $question, $quoted) > 0) {
            foreach ($quoted[1] as $name) {
                $spelling[mb_strtolower(trim($name))] = trim($name);
            }
        }

        $verdict = [];
        foreach ($pivots as $index => $call) {
            $found = $this->mismatches($q, $clean, $call, $spelling, $this->dimensionsOfOthers($pivots, $index), $this->measuresOfOthers($pivots, $index));
            if ($found === []) {
                return [];
            }
            $verdict[] = ['call' => $call, 'findings' => $found];
        }

        return $verdict;
    }

    /**
     * Вопрос просит показать, что внутри: товары, позиции, состав чека.
     */
    private function asksToShowContents(string $clean): bool
    {
        return preg_match('/(?<![\p{L}])(?:покажи\p{L}*|показать|выведи\p{L}*|перечисли\p{L}*|что\s+за|какие|что\s+в|что\s+было|состав\p{L}*|что\s+(?:покупал|купил)\p{L}*)(?![\p{L}])/u', $clean) === 1
            && preg_match('/(?<![\p{L}])(?:товар\p{L}*|позици\p{L}*|чек\p{L}*|покупк\p{L}*|состав\p{L}*)/u', $clean) === 1
            && preg_match('/(?<![\p{L}])(?:сколько|количеств\p{L}*|числ\p{L}*|посчитай\p{L}*|средн\p{L}*|медиан\p{L}*|всего|итог\p{L}*)(?![\p{L}])/u', $clean) !== 1;
    }

    /**
     * Показатели всех расчётов вопроса, кроме одного.
     *
     * @param  list<ToolCall>  $pivots
     * @return list<string>
     */
    private function measuresOfOthers(array $pivots, int $except): array
    {
        $measures = [];

        foreach ($pivots as $index => $call) {
            if ($index === $except) {
                continue;
            }

            $listed = (array) ($call->result['data']['measures'] ?? $call->arguments['measures'] ?? []);
            array_push($measures, ...array_map('strval', array_is_list($listed) ? $listed : array_keys($listed)));
        }

        return array_values(array_unique($measures));
    }

    /**
     * Разрезы других расчётов вопроса, у которых свои показатели.
     *
     * @param  list<ToolCall>  $pivots
     * @return list<string>
     */
    private function dimensionsOfOthers(array $pivots, int $except): array
    {
        $own = $this->measureKeys($pivots[$except]);
        $dimensions = [];

        foreach ($pivots as $index => $call) {
            // Расчёт с теми же показателями — не «вторая таблица парной фразы», а недостающая часть общего разреза:
            // «маржа по категориям и по месяцам» требует оба разреза в одном результате.
            if ($index !== $except && $this->measureKeys($call) !== $own) {
                array_push($dimensions, ...array_values((array) ($call->result['data']['dimensions'] ?? $call->arguments['dimensions'] ?? [])));
            }
        }

        return array_values(array_unique($dimensions));
    }

    /**
     * @return list<string> показатели расчёта по алфавиту
     */
    private function measureKeys(ToolCall $call): array
    {
        $listed = (array) ($call->result['data']['measures'] ?? $call->arguments['measures'] ?? []);
        $keys = array_map('strval', array_is_list($listed) ? $listed : array_keys($listed));
        sort($keys);

        return $keys;
    }

    /**
     * Показатели продаж, которые вопрос называет по имени (выручка, себестоимость, маржа и т. д.).
     *
     * Нужны починке: рейтинг, идущий по другому показателю (так правила ранжируют по умолчанию — по количеству),
     * не отвечает на вопрос, который назвал выручку и маржу, и перестроенный вызов с таким рейтингом принимать нельзя.
     *
     * @return list<string>
     */
    public function namedSalesMetrics(string $question): array
    {
        $clean = (string) preg_replace('/[«“"][^»”"]+[»”"]/u', ' ', mb_strtolower(QuestionLexicon::expand($question)['text']));

        return array_values(array_filter(
            array_keys(self::SALES_METRICS),
            static fn (string $metric): bool => preg_match(self::SALES_METRICS[$metric], $clean) === 1,
        ));
    }

    /**
     * Все расхождения одного расчёта; порядок проверок прежний, поэтому первое — то, о чём спрашивало прежнее уточнение.
     *
     * @param  array<string, string>  $spelling  название в нижнем регистре => как оно написано в вопросе
     * @param  list<string>  $siblingDimensions  разрезы остальных расчётов того же вопроса
     * @param  list<string>  $siblingMeasures  показатели остальных расчётов того же вопроса
     * @return list<MeaningFinding>
     */
    private function mismatches(string $question, string $clean, ToolCall $call, array $spelling = [], array $siblingDimensions = [], array $siblingMeasures = []): array
    {
        $data = $call->result['data'];
        $args = $call->arguments;
        $measures = array_is_list($data['measures']) ? $data['measures'] : array_keys($data['measures']);
        $dimensions = $data['dimensions'] ?? $args['dimensions'] ?? [];
        $found = [];

        $register = (new SchemaVocabulary)->registerNamedIn($clean);
        if ($register !== null && ($register['table'] !== $data['table'] || ! in_array($register['measure'], $measures, true))) {
            $found[] = new MeaningFinding(MeaningMismatch::Source, 'источник и показатель', ['table' => $register['table'], 'measure' => $register['measure']]);
        }

        if ($register === null && $data['table'] !== 'sales' && preg_match('/^\s*(?:покажи\s+)?(?:выручка|выручку|средний чек|количество чеков)\s+(?:за|по|в)\s/u', $clean)
            && ! preg_match('/карт|возврат|постав|списан|заказ|скидк|бонус|оплат|достав|касс/u', $clean)) {
            $found[] = new MeaningFinding(MeaningMismatch::SalesSource, 'источник продаж', ['table' => 'sales']);
        }

        if ($data['table'] === 'sales' && ! preg_match('/\b(?:дол[яию]|процент|отношени|прирост|потер|услови|больше|меньше|выше|ниже|порог|без\s+продаж)|%/u', $clean)) {
            $named = array_values(array_filter(
                array_keys(self::SALES_METRICS),
                static fn (string $metric): bool => preg_match(self::SALES_METRICS[$metric], $clean) === 1,
            ));
            // «Выручка по дням недели и себестоимость по магазинам»: два расчёта, у каждого свой показатель. Расчёт, у которого
            // есть свой названный показатель, а остальные названные есть у соседних расчётов, вопросу отвечает.
            $coversOne = array_intersect($named, $measures) !== [];
            foreach ($named as $metric) {
                if (in_array($metric, $measures, true)) {
                    continue;
                }
                if ($coversOne && in_array($metric, $siblingMeasures, true)) {
                    continue;
                }
                $found[] = new MeaningFinding(MeaningMismatch::Measure, 'показатель для расчёта', ['measure' => $metric, 'named' => $named]);
            }
        }

        // Ответ не того вида: «покажи чек, что за товары» отвечен числом «3044». Просьба показать или перечислить, при этом
        // ни слова о счёте («сколько», «количество», «средний»), а расчёт — одно число-счётчик без разреза.
        if ($this->asksToShowContents($clean) && $dimensions === [] && array_diff($measures, ['orders_count']) === []) {
            $found[] = new MeaningFinding(MeaningMismatch::AnswerShape, 'показать содержимое, а не число', ['asked' => 'contents']);
        }

        $names = implode('|', array_keys(self::BREAKDOWNS));
        if (! preg_match('/\b(?:сколько|всего|итог|кроме|исключая|вместе|суммарно|в\s+целом)\b/u', $clean)
            && preg_match_all('/\bпо\s+(?:всем\s+)?(?:'.$names.')\b(?:(?:\s+и\s+|,\s*)(?:'.$names.')\b)*/u', $clean, $groups)) {
            $reported = [];
            $named = [];
            foreach ($groups[0] as $phrase) {
                preg_match_all('/\b(?:'.$names.')\b/u', $phrase, $requested);
                array_push($named, ...$requested[0]);
            }
            // Фраза «по магазинам и по категориям» честно делится на несколько таблиц, по одной на разрез. Расчёт, у которого
            // есть свой названный разрез, а остальные названные разрезы есть у соседних расчётов того же вопроса, вопросу
            // отвечает: расхождения тут нет. Расчёт вообще без названного разреза остаётся расхождением.
            $coversOneNamed = array_filter($named, static fn (string $name): bool => array_intersect(self::BREAKDOWNS[$name], $dimensions) !== []) !== [];
            foreach ($named as $name) {
                if (array_intersect(self::BREAKDOWNS[$name], $dimensions) || isset($reported[$name])) {
                    continue;
                }
                if ($coversOneNamed && array_intersect(self::BREAKDOWNS[$name], $siblingDimensions) !== []) {
                    continue;
                }
                $reported[$name] = true;
                $found[] = new MeaningFinding(MeaningMismatch::Breakdown, 'разбивку по '.$name, ['dimensions' => self::BREAKDOWNS[$name]]);
            }
        }

        // «У каждого поставщика», «в каждой категории»: единица счёта, названная словом «каждый», обязана быть разрезом расчёта.
        foreach (ConstraintLedger::eachBreakdownsIn($clean) as $each) {
            $already = array_filter($found, static fn (MeaningFinding $finding): bool => $finding->kind === MeaningMismatch::Breakdown
                && array_intersect((array) ($finding->expected['dimensions'] ?? []), $each['dimensions']) !== []);

            if ($already !== [] || array_intersect($each['dimensions'], $dimensions) !== [] || array_intersect($each['dimensions'], $siblingDimensions) !== []) {
                continue;
            }

            $found[] = new MeaningFinding(MeaningMismatch::Breakdown, 'разбивку '.$each['label'], ['dimensions' => $each['dimensions']]);
        }

        if (preg_match('/\b(?:топ|top|первы[ех])[\s-]*(\d{1,3})\b/u', $clean, $top)
            && ! isset($args['within_top']) && ! preg_match('/\b(?:из|в)\s+топ|дол[яию]/u', $clean)
            && ($data['truncated'] ?? false) && (int) ($args['limit'] ?? 0) < (int) $top[1]) {
            $found[] = new MeaningFinding(MeaningMismatch::TopSize, 'число позиций рейтинга', ['limit' => (int) $top[1]]);
        }

        // «5 худших», «три слабых магазина» — тоже порядок от меньшего: прежде такой рейтинг шёл от лучших, и «худшие» были лучшими.
        $ascending = preg_match('/\b(?:по возрастанию|наименьш|сам\p{L}*\s+низк|худш|слаб\p{L}*\s+(?:магазин|категор|товар|позиц))/u', $clean);
        $descending = preg_match('/\b(?:по убыванию|наибольш|сам\p{L}*\s+высок)/u', $clean);
        if ($ascending !== $descending && isset($args['order_direction']) && in_array($args['order_by'] ?? null, $measures, true)
            && ($data['truncated'] ?? false) && $args['order_direction'] !== ($ascending ? 'asc' : 'desc')) {
            $found[] = new MeaningFinding(MeaningMismatch::SortDirection, 'направление сортировки', ['order_direction' => $ascending ? 'asc' : 'desc']);
        }

        if (preg_match_all('/\b(категори\p{L}*|магазин\p{L}*|склад\p{L}*)\s+[«“"]([^»”"]+)[»”"]/u', $question, $quoted, PREG_SET_ORDER)) {
            foreach ($quoted as [, $kind, $value]) {
                $column = str_starts_with($kind, 'категори') ? 'category' : 'warehouse';
                $negative = preg_match('/(?:кроме|исключая|без)\s+'.preg_quote($kind, '/').'\s+[«“"]'.preg_quote($value, '/').'[»”"]/u', $question) === 1;
                $selection = $data['catalog_selection'] ?? [];
                if (! $negative && $column === 'category' && ($selection['requested'] ?? null) === trim($value)
                    && ! empty($selection['categories']) && ($args['catalog_request']['name'] ?? null) === trim($value)) {
                    continue;
                }
                if (! $this->matchesFilter($args['filters'] ?? [], $column, $value, $negative)) {
                    $found[] = new MeaningFinding(
                        $negative ? MeaningMismatch::FilterExclusion : MeaningMismatch::FilterName,
                        $negative ? 'исключение из отбора' : 'название для отбора',
                        ['column' => $column, 'value' => $spelling[trim($value)] ?? trim($value), 'negative' => $negative],
                    );
                }
            }
        }

        // Магазин назван словами без кавычек («в магазине Ф1 Исфара2»), а в выполненном запросе отбора по магазину нет: название
        // пропало молча, и вопрос о магазине отвечен итогом по всей сети. Проверка не зависит от того, нашёл ли поиск магазин.
        $store = $this->storeNamedWithoutFilter($clean, $args, $dimensions) ?? $this->storeNumberWithoutFilter($clean, $args, (array) ($data['rows'] ?? []));
        if ($store !== null) {
            $found[] = new MeaningFinding(MeaningMismatch::StoreName, 'название магазина для отбора', ['store_phrase' => $store]);
        }

        if (preg_match('/\bпо\s+(?:всем\s+)?(категориям|магазинам|складам)\s*,?\s*(?:кроме|исключая)\s+[«“"]([^»”"]+)[»”"]/u', $question, $excluded)) {
            $column = $excluded[1] === 'категориям' ? 'category' : 'warehouse';
            if (! $this->matchesFilter($args['filters'] ?? [], $column, $excluded[2], true)) {
                $found[] = new MeaningFinding(MeaningMismatch::FilterExclusion, 'исключение из отбора', ['column' => $column, 'value' => $spelling[trim($excluded[2])] ?? trim($excluded[2]), 'negative' => true]);
            }
        }

        $period = $data['requested_period'] ?? $data['period'] ?? [];
        if (isset($period['start'], $period['end']) && preg_match('/\bс\s+(\d{4}-\d{2}-\d{2})\s+по\s+(\d{4}-\d{2}-\d{2})\b/u', $clean, $dates)
            && ($period['start'] !== $dates[1] || $period['end'] !== $dates[2])) {
            $found[] = new MeaningFinding(MeaningMismatch::PeriodBounds, 'границы периода', ['period' => ['start' => $dates[1], 'end' => $dates[2]]]);
        }
        if (isset($period['start'], $period['end']) && preg_match('/\b(?:за|в)\s+(?:январ|феврал|март|апрел|ма[йяе]|июн|июл|август|сентябр|октябр|ноябр|декабр)\p{L}*\s+20\d\d\b/u', $clean)) {
            $months = $this->periods->monthsNamedIn($clean);
            if (count($months) === 1 && ($period['start'] < $months[0]['start'] || $period['end'] > $months[0]['end'])) {
                $found[] = new MeaningFinding(MeaningMismatch::PeriodMonth, 'месяц и год', ['period' => ['start' => $months[0]['start'], 'end' => $months[0]['end']]]);
            }
        }

        // Единственный названный месяц («за октябрь») обязан совпасть с окном запроса: иначе вопрос отвечен за другие даты.
        if (isset($period['start'], $period['end']) && ! preg_match('/\b(?:с|от)\s+\d|\bпо\s+\d|последн|прошл|предыдущ|квартал|год/u', $clean)) {
            $months = $this->periods->monthsNamedIn($this->withoutStoreNamesFor($clean));
            if (count($months) === 1 && ($period['start'] < $months[0]['start'] || $period['end'] > $months[0]['end'])) {
                $found[] = new MeaningFinding(MeaningMismatch::Period, 'период', ['period' => ['start' => $months[0]['start'], 'end' => $months[0]['end']]]);
            }
        }

        return $found;
    }

    /**
     * Текст без слов, которые читаются как месяц внутри названий («Магазин Амид-10 (Ф3 Истаравшан1)» не называет месяцев).
     */
    private function withoutStoreNamesFor(string $text): string
    {
        return (string) preg_replace('/\([^)]*\)/u', ' ', $text);
    }

    /**
     * Название конкретного магазина («в магазине Ф1 Исфара2»), когда в запросе нет ни отбора, ни разреза по магазину.
     *
     * Слово после «магазин» в единственном числе — название, если оно не общее («сети», «всех») и не вопросительное.
     *
     * @param  array<string, mixed>  $args
     * @param  list<string>  $dimensions
     * @return string|null название как оно стоит в вопросе; null — магазин не назван или отбор по нему есть
     */
    private function storeNamedWithoutFilter(string $clean, array $args, array $dimensions): ?string
    {
        if (in_array('warehouse', $dimensions, true) || isset($args['warehouse']) || isset($args['warehouses'])
            || array_filter((array) ($args['filters'] ?? []), static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) === 'warehouse') !== []) {
            return null;
        }

        $stop = 'за|в|во|на|по|с|со|до|и|а|для|у|из|от|к|кроме|без|сколько|какой|какая|какие|какое|где|когда|есть|был|была|были|сети|сеть|всех|всего|каждый|каждого|каждом|этот|этого|этом|любой|любого|любом|нашего|нашем|целом|среднем|продаж|выручка|выручки|товар|товара|товаров';

        if (preg_match('/(?<![\p{L}])(?:в\s+)?магазин(?:а|е|у|ом)?\s+((?:(?!(?:'.$stop.')(?![\p{L}\d]))[\p{L}\d\-]+\s*){1,4})/u', $clean, $match) !== 1) {
            return null;
        }

        $name = trim($match[1]);

        // Название — это слово из четырёх букв и больше или слово с цифрой («Ф1», «Амид-4»); частица и число месяца названием не бывают.
        $isName = preg_match('/[\p{L}]{4,}|[\p{L}]+\d|\d+[\p{L}]/u', $name) === 1
            && $this->periods->monthsNamedIn($name) === [];

        return $isName ? $name : null;
    }

    /**
     * Номер магазина в вопросе («магазин 3», «магазины 3 и 4», «3-го и 4-го магазинов»), а отбора по магазину в запросе нет.
     *
     * Номер не пропал, если расчёт идёт по магазинам и среди его строк есть магазин с этим номером: сравнение двух магазинов,
     * снятое общим перечнем, их содержит. Не нашёлся хотя бы один — условие потеряно, и называется первый такой номер.
     * Исключение («кроме магазина 5») условием-отбором не является и разбирается отдельно.
     *
     * @param  array<string, mixed>  $args
     * @param  list<array<string, mixed>>  $rows  строки результата
     * @return string|null номер как он стоит в вопросе
     */
    private function storeNumberWithoutFilter(string $clean, array $args, array $rows = []): ?string
    {
        if (isset($args['warehouse']) || isset($args['warehouses'])
            || array_filter((array) ($args['filters'] ?? []), static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) === 'warehouse') !== []) {
            return null;
        }

        $withoutExclusions = (string) preg_replace(ConstraintLedger::exclusionPattern('(?:\d|[\p{L}]+)'), ' ', $clean);
        $notAStore = '(?!\s*(?:дн|недел|месяц|год|лет|час|шт|тыс|млн|процент|раз|позиц|товар|числ))';
        $ordinal = '(?:\s*-?\s*(?:й|го|м|му|ом|ой|ый))?';
        $number = '(?:№\s*)?\d{1,3}(?![\d\p{L}])'.$ordinal;
        $list = $number.'(?:\s*(?:,|и|или)\s*(?:(?:магазин|точк|филиал)\p{L}*\s+)?'.$number.')*';
        $numbers = [];

        // «Магазин 3», «магазины 3 и 4», «магазин 3 против магазина 4»: слово о месте, затем номера.
        if (preg_match_all('/(?<![\p{L}])(?:магазин|точк|филиал)\p{L}*\s+(?:номер\s+)?('.$list.')'.$notAStore.'/u', $withoutExclusions, $listed) > 0) {
            foreach ($listed[1] as $chunk) {
                preg_match_all('/\d{1,3}/', $chunk, $found);
                array_push($numbers, ...$found[0]);
            }
        }

        // «3 и 4 магазины», «3-го и 4-го магазинов»: номера, затем слово о месте — только перечень из двух и более.
        if (preg_match_all('/(?<![\p{L}\d])('.$list.')\s+(?:магазин|точк|филиал)\p{L}*/u', $withoutExclusions, $listed) > 0) {
            foreach ($listed[1] as $chunk) {
                preg_match_all('/\d{1,3}/', $chunk, $found);

                if (count($found[0]) >= 2) {
                    array_push($numbers, ...$found[0]);
                }
            }
        }

        $numbers = array_values(array_unique($numbers));

        if ($numbers === []) {
            return null;
        }

        $names = [];

        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['warehouse'] ?? null)) {
                // Район в скобках («(13 мкр.)») — не номер магазина.
                $names[] = (string) preg_replace('/\([^)]*\)/u', ' ', $row['warehouse']);
            }
        }

        foreach ($numbers as $found) {
            $covered = false;

            foreach ($names as $name) {
                if (preg_match('/(?<![\p{L}\d])0*'.preg_quote((string) (int) $found, '/').'(?![\p{L}\d])/u', $name) === 1) {
                    $covered = true;

                    break;
                }
            }

            if (! $covered) {
                return $found;
            }
        }

        return null;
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
