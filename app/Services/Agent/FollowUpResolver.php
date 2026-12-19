<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SemanticLayer;

/**
 * Реплика-продолжение поверх кадра прошлого запроса: меняет ровно названное, остальное наследует.
 *
 * «А в прошлом месяце?» меняет период, «теперь по категориям» — разрез, «а маржа?» — показатель, «а по <магазину>?» —
 * отбор, «а без молочки» — исключение, «и по остальным» — отбор наоборот, «топ 5» — лимит, «покажи таблицей» — вид.
 * Что менять, решает словарь триггеров (`lang/<язык>/lexicon.php`, группы `followup_*`) и существующие разборщики
 * планировщика (`QueryPlanner::followUpDelta`); распознанное накладывается на план кадра.
 *
 * Ссылки («он», «они», «то же», «вместе») привязываются к полям прошлого результата, а не к словам прошлого вопроса
 * (`ReplyReferences`): «он» — показатель и окно («на сколько он изменился» — тот же показатель за два окна), «они» — строки прошлого
 * рейтинга («какую долю они вместе дают», «какая у них маржа» — те же строки, а не новый топ). Смена предмета снимает всё, что привязано
 * к прежнему (`SubjectSwitch`), а период, магазин и показатель остаются.
 *
 * Правила:
 * - Непонятно, что менять («а теперь иначе», «и по остальным» без отбора, который можно перевернуть) — один
 *   уточняющий вопрос, а не молчаливое наследование.
 * - Реплика, которую не удалось прочитать как правку, и вопрос с собственным показателем без «а/теперь/то же» —
 *   не продолжение: старый путь (`QueryPlanner::planAll`) работает как прежде.
 * - Кадр, построенный для другой области доступа (другая роль, другие категории или магазины), не применяется: он
 *   хранит запрос, а права берутся заново у нынешнего пользователя, и чужой запрос не должен их расширить.
 */
final class FollowUpResolver
{
    /** Реплика длиннее — самостоятельный вопрос, а не правка. */
    private const MAX_WORDS = 8;

    /** Без слова-связки продолжением считается только короткая реплика из одной правки. */
    private const BARE_MAX_WORDS = 4;

    /** Реплика со ссылкой на прошлый ответ («он», «они») и просьбой поверх него («на сколько изменился») длиннее обычной правки. */
    private const MAX_REFERENCE_WORDS = 16;

    /** Уточняющие вопросы: тексты переводятся через `lang/<язык>.json` по этим ключам. */
    public const ASK_WHAT_REST = 'Остальные — это кто? В прошлом запросе («:question») не было отбора, который можно перевернуть. Скажите, что считать: все магазины или категории, кроме названных, или следующие строки списка.';

    public const ASK_WHAT_TO_CHANGE = 'Что изменить в прошлом запросе («:question»): период, показатель, разрез (по магазинам, категориям, дням) или отбор (магазин, категория, товар)? Назовите одно — остальное я оставлю прежним.';

    public const ASK_BASE_PERIOD = 'От какого периода отсчитывать? В прошлом запросе («:question») период не был назван. Назовите период, например: «за последние 7 дней» или «за ноябрь».';

    public const ASK_WHAT_SHARE = 'Долю чего посчитать? В прошлом запросе («:question») нет ни рейтинга, ни отбора, от которого можно считать долю. Назовите, что считать, например: «долю категории Молоко в выручке сети».';

    public const ASK_UNKNOWN_WORD = 'Не нашёл в названиях товаров слова «:word» и не понял его как период, показатель или разрез. Что изменить в прошлом запросе («:question»)? Например: другой период, показатель, разрез или отбор.';

    private const FILTER_COLUMNS = ['warehouse', 'category', 'product_name'];

    private const TIME_DIMENSIONS = ['day', 'week', 'month', 'quarter', 'year', 'date'];

    public function __construct(private readonly QueryPlanner $planner) {}

    /**
     * @param  string  $scopeHash  отпечаток области доступа нынешнего пользователя (`Provenance::scopeHash()`)
     */
    public function resolve(string $utterance, ?DialogueFrame $frame, string $scopeHash): FollowUpResolution
    {
        $text = trim($utterance);

        if ($frame === null || $text === '') {
            return FollowUpResolution::none();
        }

        if ($frame->parsed->scopeHash !== '' && $frame->parsed->scopeHash !== $scopeHash) {
            return FollowUpResolution::none();
        }

        $lower = mb_strtolower($text);
        $words = preg_split('/[^\p{L}\p{N}\-]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $hasLead = $this->startsWithLead($lower);
        $operation = ReplyReferences::operationIn($lower);
        $referring = ReplyReferences::refersBack($lower);
        $overResult = $operation !== null && ($referring || $hasLead || ReplyReferences::namesTheBase($lower));

        if ($words === [] || count($words) > ($overResult ? self::MAX_REFERENCE_WORDS : self::MAX_WORDS)) {
            return FollowUpResolution::none();
        }

        // Прошлый ответ — показ чека: «покажи на магазин 5», «а за октябрь», «покажи 5 чеков», «а больше 2000» меняют
        // параметры показа, а не начинают новый вопрос (без этого уточнение уходило в справку о магазине). Проверяется
        // раньше прочих разборов: слово «чеков» они принимали за название источника и отвечали «ничего не меняется».
        if (($frame->plan['tool'] ?? null) === 'show_receipt') {
            $isBare = ! $this->mentionsAny($lower, 'question_words') && count($words) <= self::BARE_MAX_WORDS;

            if ($this->startsWithLead($lower) || $isBare) {
                $edit = $this->editReceipt($frame, $this->planner->followUpDelta($text), $lower);

                if ($edit->kind !== FollowUpResolution::NONE) {
                    return $edit;
                }
            }
        }

        if (preg_match('/^(?:а\s+|теперь\s+)?(?:сравни(?:те)?|сопоставь(?:те)?|compare)(?:\s+(?:их|оба периода|эти периоды|them))?[.?!]*$/u', $lower)) {
            return $this->compareWindows($frame, $frame->toPlan(), ['сравнение']);
        }
        $pair = $this->rankedPair($lower, $frame);
        if ($pair !== null) {
            return $pair;
        }
        if ((new SchemaVocabulary)->registerNamedIn($text) !== null) {
            return FollowUpResolution::none();
        }

        // «А в октябре и на сколько он изменился», «какую долю они вместе дают»: просьба поверх прошлого ответа со ссылкой на его
        // поля (показатель, окно, строки рейтинга). Не продолжение с новым предметом, а действие над тем, что человек видел.
        if ($overResult) {
            $reply = $this->replyOverResult($frame, $text, $lower, (string) $operation, $referring);

            if ($reply !== null) {
                return $reply;
            }

            // Длинная реплика допускалась только как просьба поверх ответа; не вышло — это самостоятельный вопрос, а не правка.
            if (count($words) > self::MAX_WORDS) {
                return FollowUpResolution::none();
            }
        }

        $selection = CatalogMatcher::request($text);
        $previous = $frame->toPlan();
        if ($selection !== null && $previous->tool === 'run_pivot_query' && isset($previous->arguments['catalog_request'])
            && ($rest = CatalogMatcher::withoutSelection($lower, $selection)) !== null
            && preg_match('/^(?:(?:а|теперь|только|покажи)\s*)*[.?!]*$/u', $rest)) {
            $arguments = $previous->arguments;
            $arguments['catalog_request'] = $selection;
            $arguments['filters'] = array_values(array_filter($arguments['filters'] ?? [],
                static fn (array $filter): bool => ! in_array($filter['column'] ?? '', ['product_name', 'category', 'sku'], true)));
            unset($arguments['offset']);
            $plan = new QueryPlan($previous->tool, $arguments, $previous->stage, 'Изменён отбор по справочнику',
                periodIsDeliberate: $previous->periodIsDeliberate);
            if (! $this->planner->validPivotEdit($plan)) {
                return FollowUpResolution::clarify('Для какого показателя изменить отбор?');
            }

            return $frame->comparing ? $this->compareWindows($frame, $plan, ['отбор']) : FollowUpResolution::plans([$plan], ['отбор']);
        }

        $report = ReportEdit::parse($text, $frame, allowSelection: true);
        if ($report !== null) {
            return $this->editReport($frame, $report);
        }

        $asksForRest = $this->mentionsAny($lower, 'followup_rest');
        $isVague = $this->mentionsAny($lower, 'followup_vague');
        // Сдвиг периода («предыдущие 7», «неделю назад», «год к году») считается от окна прошлого ответа; его слова из реплики
        // вынимаются, иначе «назад» разбиралось бы как название товара.
        $shift = PeriodShift::in($lower);
        $delta = $this->planner->followUpDelta($shift?->without($text) ?? $text);

        if ($shift !== null) {
            $window = $this->planner->windowOf($frame->toPlan()->arguments);

            if ($window === null) {
                return FollowUpResolution::clarify(__(self::ASK_BASE_PERIOD, ['question' => $frame->question]));
            }

            $shifted = $shift->applyTo($window);
            $delta['period'] = ['period_start' => $shifted['start'], 'period_end' => $shifted['end']];
        }

        // Остаток реплики, ставший отбором по названию товара, обязан быть названием из данных: иначе «наза» из «назад»
        // даёт ложный нулевой итог под видом ответа. Неизвестное слово не угадывается, а называется.
        foreach ($delta['filters'] as $filter) {
            if (($filter['column'] ?? null) !== 'product_name' || ! in_array($filter['operator'] ?? null, ['word_starts', 'words_start', 'contains'], true)) {
                continue;
            }

            foreach ((array) ($filter['value'] ?? []) as $word) {
                if (is_string($word) && $this->planner->productWordIsKnown($word) === false) {
                    return FollowUpResolution::clarify(__(self::ASK_UNKNOWN_WORD, ['word' => $word, 'question' => $frame->question]));
                }
            }
        }

        // Название товара, которого нет в прежнем отборе по категории, — новый предмет, а не уточнение: «майонез Calve» после
        // рейтинга горошка прилипал к категории «Горошек» и отвечался «ни одна строка не подошла». Проверяет справочник.
        if ($this->namesAnotherProduct($frame, $delta)) {
            return FollowUpResolution::none();
        }

        // «По магазину <название>»: слово «магазин» — не разрез, когда отбор по магазину назван.
        $filterColumns = array_values(array_unique(array_column($delta['filters'], 'column')));

        if ($delta['dimension'] !== null && in_array($delta['dimension'], $filterColumns, true)) {
            $delta['dimension'] = null;
        }

        $named = $delta['period'] !== null || $delta['measure'] !== null || $delta['dimension'] !== null || $delta['direction'] !== null || $delta['limit'] !== null
            || $delta['filters'] !== [] || $delta['exclusion'] || $delta['view'] || $asksForRest;

        if (! $named) {
            if ($hasLead && $isVague) {
                return FollowUpResolution::clarify($this->whatToChange($frame));
            }

            // «А по зюзюкам?»: слово после предлога, которого нет ни в одном названии, — не повод молча идти прежним путём.
            $unknown = $hasLead && count($words) <= self::BARE_MAX_WORDS && ! $this->mentionsAny($lower, 'question_words') ? $this->unknownWordAfterPreposition($lower) : null;

            return $unknown !== null
                ? FollowUpResolution::clarify(__(self::ASK_UNKNOWN_WORD, ['word' => $unknown, 'question' => $frame->question]))
                : FollowUpResolution::none();
        }

        // Без связки правкой считается короткая реплика без собственного показателя и без вопросительного слова.
        $isBareEdit = $delta['measure'] === null && count($words) <= self::BARE_MAX_WORDS && ! $this->mentionsAny($lower, 'question_words');

        // Ссылка на строки прошлого результата («покажи их маржу») связывает реплику с ним не хуже слова «а».
        $refersToRows = ReplyReferences::refersToRows($lower) && ! $this->mentionsAny($lower, 'question_words');

        if (! $hasLead && ! $refersToRows && ! $isBareEdit) {
            return FollowUpResolution::none();
        }

        return $this->apply($frame, $delta, $text, $asksForRest);
    }

    /**
     * Реплика называет только товар (слова названия), и в категориях прежнего отбора такого наименования нет.
     *
     * @param  array<string, mixed>  $delta
     */
    private function namesAnotherProduct(DialogueFrame $frame, array $delta): bool
    {
        $filters = (array) ($delta['filters'] ?? []);

        if ($filters === [] || $delta['period'] !== null || $delta['measure'] !== null || $delta['dimension'] !== null
            || $delta['direction'] !== null || $delta['limit'] !== null || $delta['exclusion'] || $delta['view']) {
            return false;
        }

        $words = [];

        foreach ($filters as $filter) {
            if (($filter['column'] ?? null) !== 'product_name' || ! in_array($filter['operator'] ?? null, ['word_starts', 'words_start'], true)) {
                return false;
            }

            array_push($words, ...array_values(array_filter((array) ($filter['value'] ?? []), 'is_string')));
        }

        $categories = [];

        foreach ((array) ($frame->plan['arguments']['filters'] ?? []) as $filter) {
            if (is_array($filter) && ($filter['column'] ?? null) === 'category' && in_array($filter['operator'] ?? null, ['eq', 'in'], true)) {
                array_push($categories, ...array_values(array_filter((array) ($filter['value'] ?? []), 'is_string')));
            }
        }

        return $words !== [] && $categories !== [] && $this->planner->productFitsCategories($categories, $words) === false;
    }

    /**
     * Правка показа чека: магазин, период, число чеков, порог суммы. Всё остальное оставляется прежним.
     *
     * @param  array<string, mixed>  $delta
     */
    private function editReceipt(DialogueFrame $frame, array $delta, string $lower): FollowUpResolution
    {
        $arguments = $frame->plan['arguments'];
        $changes = [];

        foreach ((array) $delta['filters'] as $filter) {
            if (($filter['column'] ?? null) === 'warehouse' && ($filter['operator'] ?? 'eq') === 'eq') {
                $value = is_array($filter['value'] ?? null) ? ($filter['value'][0] ?? null) : ($filter['value'] ?? null);

                if (is_string($value) && $value !== '') {
                    $arguments['warehouse'] = $value;
                    $changes[] = 'магазин';
                }
            }
        }

        if ($delta['period'] !== null) {
            unset($arguments['period'], $arguments['period_start'], $arguments['period_end'], $arguments['assumed_period']);
            $arguments = [...$arguments, ...$delta['period']];
            $changes[] = 'период';
        }

        // «Покажи 5 чеков», «три чека»: число названо перед словом «чек».
        if (preg_match('/(?<![\p{L}\d])(\d{1,2}|один|одн\p{L}+|два|две|три|четыре|пять)\s+чек/u', $lower, $count) === 1) {
            $words = ['один' => 1, 'два' => 2, 'две' => 2, 'три' => 3, 'четыре' => 4, 'пять' => 5];
            $arguments['limit'] = max(1, min(20, $words[$count[1]] ?? (ctype_digit($count[1]) ? (int) $count[1] : 1)));
            $changes[] = 'число чеков';
        } elseif (is_int($delta['limit']) && $delta['limit'] > 0) {
            $arguments['limit'] = min(20, $delta['limit']);
            $changes[] = 'число чеков';
        }

        $amount = static fn (string $text): ?float => is_numeric($clean = preg_replace('/\s+/u', '', $text)) ? (float) $clean : null;

        if (preg_match('/(?<![\p{L}])(?:больше|более|свыше|выше|дороже)\s+(\d[\d\s]*)/u', $lower, $above) === 1 && ($value = $amount($above[1])) !== null) {
            unset($arguments['total_gte'], $arguments['total_lt'], $arguments['total_lte']);
            $arguments['total_gt'] = $value;
            $changes[] = 'порог суммы';
        } elseif (preg_match('/(?<![\p{L}])(?:меньше|менее|ниже|дешевле)\s+(\d[\d\s]*)/u', $lower, $below) === 1 && ($value = $amount($below[1])) !== null) {
            unset($arguments['total_gt'], $arguments['total_gte'], $arguments['total_lte']);
            $arguments['total_lt'] = $value;
            $changes[] = 'порог суммы';
        }

        if ($changes === []) {
            return FollowUpResolution::none();
        }

        return FollowUpResolution::plans(
            [new QueryPlan('show_receipt', $arguments, $frame->plan['stage'], 'Изменён показ чека', periodIsDeliberate: $frame->plan['period_is_deliberate'])],
            $changes,
        );
    }

    /**
     * «Почему у второго ниже, чем у первого»: два места прошлого рейтинга сравниваются по данным.
     *
     * Места берутся из рейтинга, который человек видел (тот же разрез, отборы, исключения и период), а не из догадки, кто
     * стоял первым; номера мест считает инструмент. Без прошлого рейтинга или с одним названным местом реплика не
     * разбирается здесь, и «второй» не превращается в произвольный магазин.
     */
    private function rankedPair(string $lower, DialogueFrame $frame): ?FollowUpResolution
    {
        if (preg_match('/(?<![\p{L}])(?:почему|отчего|из-за\s+чего|чем\s+объясняется|в\s+чём\s+разница|в\s+чем\s+разница|чем\s+отличается|сравни\p{L}*)/u', $lower) !== 1) {
            return null;
        }

        $stems = ['перв' => 1, 'втор' => 2, 'трет' => 3, 'четвёрт' => 4, 'четверт' => 4, 'пят' => 5];

        if (preg_match_all('/(?<![\p{L}])(перв|втор|трет|четвёрт|четверт|пят)(?:ый|ого|ому|ым|ом|ое|ой|ая|ую|ые|ых|ыми|ою|ий|ьего|ьему|ьим|ьем|ья|ье|ью|ьи|ьих|ьими)(?![\p{L}])/u', $lower, $found) < 2) {
            return null;
        }

        $places = array_values(array_unique(array_map(static fn (string $stem): int => $stems[$stem], $found[1])));
        sort($places);

        $previous = $frame->toPlan();
        $arguments = $previous->arguments;
        $dimensions = array_values((array) ($arguments['dimensions'] ?? []));
        $primary = $arguments['order_by'] ?? null;

        if (count($places) !== 2 || $previous->tool !== 'run_pivot_query' || count($dimensions) !== 1 || ! is_string($primary)
            || ! in_array($primary, (array) ($arguments['measures'] ?? []), true) || in_array($dimensions[0], self::TIME_DIMENSIONS, true)) {
            return null;
        }

        $window = array_intersect_key($arguments, ['period' => 0, 'period_start' => 0, 'period_end' => 0]);
        $storeRanking = $dimensions[0] === 'warehouse' && ($arguments['table'] ?? 'sales') === 'sales';
        $measures = $storeRanking ? array_values(array_unique([$primary, 'revenue', 'orders_count', 'average_check'])) : array_values(array_unique([$primary, ...array_slice((array) $arguments['measures'], 0, 2)]));

        $plan = new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => $measures,
                'dimensions' => $dimensions,
                'order_by' => $primary,
                'order_direction' => 'desc',
                'limit' => 2,
                'within_top' => [
                    'dimension' => $dimensions[0],
                    'measure' => $primary,
                    'limit' => min(100, max($places)),
                    'order_direction' => ($arguments['order_direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc',
                    'places' => $places,
                    'filters' => array_values((array) ($arguments['filters'] ?? [])),
                ] + $window,
                'list_measures' => true,
            ] + ($storeRanking ? ['explain_pair' => true] : []) + $window,
            stage: 'Сравниваю места рейтинга',
            rationale: 'вопрос о причине между названными местами рейтинга: числа двух строк и разложение разницы считает инструмент',
            focus: 'Назови числа и разложение разницы дословно из conclusion. Причин за пределами этих чисел (акции, ассортимент, сезон) не выдумывай: данных о них в ответе нет.',
            periodIsDeliberate: $previous->periodIsDeliberate,
        );

        if (! $this->planner->validPivotEdit($plan)) {
            return null;
        }

        return FollowUpResolution::plans([$plan], ['сравнение мест рейтинга']);
    }

    /**
     * @param  array{period: array<string, string>|null, measure: string|null, dimension: string|null, limit: int|null, direction: string|null, filters: list<array<string, mixed>>, exclusion: bool, view: bool, hasWords: bool}  $delta
     */
    private function apply(DialogueFrame $frame, array $delta, string $utterance, bool $asksForRest): FollowUpResolution
    {
        $previous = $frame->toPlan();
        $arguments = $previous->arguments;
        $changes = [];
        $isPivot = $previous->tool === 'run_pivot_query';
        $hasWindow = isset($arguments['period']) || isset($arguments['period_start']);

        // Показатель, разрез и лимит правятся только у сводной выборки; у прочих инструментов — период и магазин.
        if (! $isPivot && ($delta['measure'] !== null || $delta['dimension'] !== null || $delta['direction'] !== null || $delta['limit'] !== null || $delta['exclusion'] || $asksForRest)) {
            return FollowUpResolution::none();
        }

        if (! $isPivot && $delta['filters'] !== []) {
            $stores = $this->storesOf($previous, $arguments, $delta['filters']);

            if ($stores === null) {
                return FollowUpResolution::none();
            }

            $arguments = $stores;
            $changes[] = 'магазин';
        }

        // «Они», «их», «те же»: строки прошлого рейтинга. Участники фиксируются до остальных правок, иначе смена показателя
        // пересобрала бы рейтинг («а какая у них маржа» стало бы топом по марже, а не маржой тех же строк).
        if ($isPivot && $delta['filters'] === [] && ReplyReferences::refersToRows(mb_strtolower($utterance))
            && ($members = $this->planner->participantsOf($arguments)) !== null) {
            $arguments['within_top'] = $members;
            $changes[] = 'участники прошлого рейтинга';
        }

        if ($delta['period'] !== null) {
            if (! $hasWindow && ! $isPivot) {
                return FollowUpResolution::none();
            }

            unset($arguments['period'], $arguments['period_start'], $arguments['period_end'], $arguments['assumed_period']);
            $arguments = [...$arguments, ...$delta['period']];
            $changes[] = 'период';
        }

        if ($delta['measure'] !== null) {
            $oldMeasures = (array) ($arguments['measures'] ?? []);
            if (! empty($arguments['materiality']) && ! in_array($delta['measure'], $oldMeasures, true)) {
                return FollowUpResolution::clarify('К какому показателю применить порог отбора?');
            }
            unset($arguments['summary_measures'], $arguments['daily_mean'], $arguments['product_ranking']);
            $arguments['measures'] = [$delta['measure']];

            if (isset($arguments['order_by']) && in_array($arguments['order_by'], $oldMeasures, true)) {
                $arguments['order_by'] = $delta['measure'];
            }

            $changes[] = 'показатель';
        }

        if ($delta['dimension'] !== null) {
            $sortedByDimension = in_array($arguments['order_by'] ?? null, $arguments['dimensions'] ?? [], true);
            $arguments['dimensions'] = [$delta['dimension']];
            unset($arguments['ratio_in_order'], $arguments['rank_among'], $arguments['daily_mean'], $arguments['product_ranking']);
            $firstMeasure = ((array) ($arguments['measures'] ?? []))[0] ?? 'revenue';

            if (in_array($delta['dimension'], self::TIME_DIMENSIONS, true)) {
                $arguments['order_by'] = $delta['dimension'];
                $arguments['order_direction'] = 'asc';
                $arguments['limit'] = 100;
            } elseif ($sortedByDimension) {
                $arguments['order_by'] = $firstMeasure;
                $arguments['order_direction'] = 'desc';
                $arguments['limit'] = 20;
            } else {
                $arguments['order_by'] = $arguments['order_by'] ?? $firstMeasure;
                $arguments['order_direction'] = $arguments['order_direction'] ?? 'desc';
                $arguments['limit'] = $arguments['limit'] ?? 20;
            }

            $changes[] = 'разрез';
        }

        if ($delta['limit'] !== null) {
            $arguments['limit'] = $delta['limit'];

            $changes[] = 'сколько строк';
        }

        if ($delta['direction'] !== null) {
            if (empty($arguments['dimensions']) || empty($arguments['measures'])) {
                return FollowUpResolution::clarify('Что ранжировать — магазины, категории или товары?');
            }
            if (! in_array($arguments['order_by'] ?? null, $arguments['measures'], true)) {
                $arguments['order_by'] = $arguments['measures'][0];
            }
            $arguments['order_direction'] = $delta['direction'];
            if ($delta['limit'] === null) {
                $changes[] = 'сортировка';
            }
        }

        if ($isPivot && $delta['filters'] !== []) {
            $columns = array_column($delta['filters'], 'column');
            $selection = $arguments['catalog_request']['kind'] ?? null;
            if (($selection === 'product' && array_intersect($columns, ['product_name', 'sku']))
                || (in_array($selection, ['category', 'department'], true) && in_array('category', $columns, true))) {
                unset($arguments['catalog_request']);
            }
            $kept = array_values(array_filter(
                (array) ($arguments['filters'] ?? []),
                static fn (mixed $filter): bool => is_array($filter) && ! in_array($filter['column'] ?? null, $columns, true),
            ));
            $arguments['filters'] = [...$kept, ...$delta['filters']];
            $changes[] = 'отбор';
        }

        if ($asksForRest) {
            $inverted = $this->invertedFilters((array) ($arguments['filters'] ?? []));

            if ($inverted === null) {
                return FollowUpResolution::clarify(__(self::ASK_WHAT_REST, ['question' => $frame->question]));
            }

            $arguments['filters'] = $inverted;
            $changes[] = 'отбор: остальные';
        }

        if ($changes !== [] || $delta['exclusion']) {
            unset($arguments['offset']);
        }
        if ($delta['view'] && $changes === []) {
            $changes[] = 'вид ответа';
        }

        // Смена предмета или магазина снимает всё, что было привязано к прежнему: участников рейтинга, составленного при нём.
        $arguments = SubjectSwitch::rebind($previous->arguments, $arguments);

        $plan = new QueryPlan(
            tool: $previous->tool,
            arguments: $arguments,
            stage: $previous->stage,
            rationale: $previous->rationale.', продолжение диалога: изменено — '.implode(', ', $changes),
            focus: $this->focusOf($frame, $changes),
            periodIsDeliberate: $previous->periodIsDeliberate || $delta['period'] !== null,
        );

        if ($delta['exclusion']) {
            $plan = $this->planner->withExclusionOf($plan, $utterance);
            $changes[] = 'исключение';
        }

        if ($isPivot && ! $this->planner->validPivotEdit($plan)) {
            return FollowUpResolution::clarify('Этот отбор, период и показатель несовместимы с прошлым источником. Что нужно посчитать?');
        }

        if ($frame->comparing && $delta['period'] === null) {
            return $this->compareWindows($frame, $plan, $changes);
        }

        return FollowUpResolution::plans([$plan], $changes);
    }

    /**
     * Магазин в аргументах инструмента, который не сводная таблица: «то же для магазина 4» после остатков или среднего чека.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<array<string, mixed>>  $filters  отбор, названный в реплике
     * @return array<string, mixed>|null null — реплика называет не только магазин либо инструмент магазин не принимает
     */
    private function storesOf(QueryPlan $previous, array $arguments, array $filters): ?array
    {
        $names = [];

        foreach ($filters as $filter) {
            if (($filter['column'] ?? null) !== 'warehouse' || ! in_array($filter['operator'] ?? 'eq', ['eq', 'in'], true)) {
                return null;
            }

            array_push($names, ...array_values(array_filter(array_map('strval', (array) ($filter['value'] ?? [])), static fn (string $name): bool => $name !== '')));
        }

        $names = array_values(array_unique($names));
        $mode = $this->planner->storeArgumentOf($previous->tool);

        if ($names === [] || $mode === null) {
            return null;
        }

        if ($mode === 'filters') {
            $kept = array_values(array_filter((array) ($arguments['filters'] ?? []), static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) !== 'warehouse'));
            $arguments['filters'] = [...$kept, ['column' => 'warehouse', 'operator' => count($names) > 1 ? 'in' : 'eq', 'value' => count($names) > 1 ? $names : $names[0]]];

            return $arguments;
        }

        unset($arguments['warehouse'], $arguments['warehouses']);

        if (count($names) === 1) {
            $arguments['warehouse'] = $names[0];
        } elseif (isset($previous->arguments['warehouses'])) {
            $arguments['warehouses'] = $names;
        } else {
            return null;
        }

        return $arguments;
    }

    /**
     * Прошлый результат — одно названное значение: разреза нет либо каждый разрез сужен отбором по нему же («магазин 5» по магазинам).
     *
     * @param  list<mixed>  $dimensions
     * @param  list<array<string, mixed>>  $filters
     */
    private function dimensionsAreNamedByFilters(array $dimensions, array $filters): bool
    {
        $named = [];

        foreach ($filters as $filter) {
            if (in_array($filter['operator'] ?? 'eq', ['eq', 'in'], true) && is_string($filter['column'] ?? null)) {
                $named[] = $filter['column'];
            }
        }

        foreach ($dimensions as $dimension) {
            if (! in_array($dimension, $named, true) && ! in_array($dimension, self::TIME_DIMENSIONS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Просьба поверх прошлого ответа: сравнить окно с другим или посчитать долю строк прошлого результата в целом.
     *
     * Ссылка привязывается к полям прошлого результата: «он» — показатель и окно, «они» — участники рейтинга. Не привязалась
     * (нет окна, нет рейтинга, названо что-то новое) — реплика не такого рода, и разбор идёт дальше обычным путём; если же на
     * прошлый результат сослались явно, а считать нечего, вопрос уточняется, а не отвечается чужим числом.
     */
    private function replyOverResult(DialogueFrame $frame, string $text, string $lower, string $operation, bool $referring): ?FollowUpResolution
    {
        $shift = PeriodShift::in($lower);
        $delta = $this->planner->followUpDelta($shift?->without($text) ?? $text);

        // Названа новая сущность (магазин, категория, товар) или разрез: это новый предмет, а не действие над прежним ответом.
        if ($delta['filters'] !== [] || $delta['dimension'] !== null || $delta['limit'] !== null || $delta['exclusion']) {
            return null;
        }

        return $operation === ReplyReferences::COMPARE
            ? $this->comparisonReply($frame, $delta, $lower, $shift, $referring)
            : $this->shareReply($frame, $delta, $lower, $referring);
    }

    /**
     * «А в октябре и на сколько процентов он изменился»: показатель прошлого ответа за названное окно и за окно прошлого ответа.
     *
     * Окно, названное словами «по сравнению с …», — точка отсчёта; без таких слов названное окно — то, о чём спрашивают, а
     * окно прошлого ответа — база. Окна не названо — база это предыдущее окно той же длины.
     *
     * @param  array<string, mixed>  $delta
     */
    private function comparisonReply(DialogueFrame $frame, array $delta, string $lower, ?PeriodShift $shift, bool $referring): ?FollowUpResolution
    {
        $namesBase = ReplyReferences::namesTheBase($lower);

        // Без ссылки на прошлый ответ «а на сколько изменилась выручка в октябре» — самостоятельный вопрос о росте.
        if (! $referring && ! $namesBase) {
            return null;
        }

        $previous = $frame->toPlan();
        $window = $this->planner->windowOf($previous->arguments);

        if ($window === null) {
            return FollowUpResolution::clarify(__(self::ASK_BASE_PERIOD, ['question' => $frame->question]));
        }

        $named = match (true) {
            $shift !== null => $shift->applyTo($window),
            $delta['period'] !== null => $this->planner->windowOf($delta['period']),
            default => null,
        };

        [$current, $against] = match (true) {
            $named === null => [$window, null],
            $namesBase => [$window, $named],
            default => [$named, $window],
        };

        if ($against !== null && $current === $against) {
            return FollowUpResolution::clarify('Какие два периода сравнить?');
        }

        $plans = $this->planner->windowComparison($previous, $current, $against, $delta['measure'] !== null ? [$delta['measure']] : null);

        return $plans === null ? null : FollowUpResolution::plans($plans, ['период', 'сравнение']);
    }

    /**
     * «Какую долю от всей выручки сети они вместе дают»: доля участников прошлого рейтинга (или прошлого отбора) в целом.
     *
     * Участники — строки результата, который человек видел (разрез, отбор и период прошлого рейтинга), а не новый топ.
     * Целое — тот же показатель без отбора за то же окно; долю считает инструмент.
     *
     * @param  array<string, mixed>  $delta
     */
    private function shareReply(DialogueFrame $frame, array $delta, string $lower, bool $referring): ?FollowUpResolution
    {
        $togetherWord = ReplyReferences::asksForTotal($lower);

        if (! $referring && ! $togetherWord) {
            return null;
        }

        $previous = $frame->toPlan();
        $arguments = $previous->arguments;
        $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);
        $measures = array_values((array) ($arguments['measures'] ?? []));
        $measure = $delta['measure'] ?? (in_array($arguments['order_by'] ?? null, $measures, true) ? $arguments['order_by'] : ($measures[0] ?? null));

        if ($previous->tool !== 'run_pivot_query' || ! is_string($measure) || ! (new SemanticLayer(new AnalyticsSchema))->isAdditive($table, $measure)) {
            return $referring ? FollowUpResolution::clarify(__(self::ASK_WHAT_SHARE, ['question' => $frame->question])) : null;
        }

        $members = ReplyReferences::refersToRows($lower) || $togetherWord ? $this->planner->participantsOf($arguments) : null;
        $filters = array_values(array_filter((array) ($arguments['filters'] ?? []), 'is_array'));
        $single = $filters !== [] && $this->dimensionsAreNamedByFilters((array) ($arguments['dimensions'] ?? []), $filters);

        if ($members === null && ! $single) {
            return FollowUpResolution::clarify(__(self::ASK_WHAT_SHARE, ['question' => $frame->question]));
        }

        // Строки результата складываются в одно число: разреза, порядка и предела у такого расчёта нет.
        unset($arguments['dimensions'], $arguments['order_by'], $arguments['order_direction'], $arguments['limit'], $arguments['offset'],
            $arguments['list_measures'], $arguments['list_page'], $arguments['summary_measures'], $arguments['ratio_in_order'],
            $arguments['rank_among'], $arguments['order_by_share'], $arguments['product_ranking'], $arguments['daily_mean']);
        $arguments['measures'] = [$measure];
        $arguments['share_of_whole'] = true;

        if ($members !== null) {
            $arguments['within_top'] = $members;
        }

        $changes = ['доля в целом'];

        if ($delta['period'] !== null) {
            unset($arguments['period'], $arguments['period_start'], $arguments['period_end'], $arguments['assumed_period']);
            $arguments = [...$arguments, ...$delta['period']];
            $changes[] = 'период';
        }

        $plan = new QueryPlan(
            tool: 'run_pivot_query',
            arguments: $arguments,
            stage: 'Считаю долю в общем итоге',
            rationale: $previous->rationale.', продолжение диалога: доля '.($members !== null ? 'участников прошлого рейтинга' : 'прошлого отбора').' в общем итоге',
            focus: 'Это продолжение прошлого вопроса «'.$frame->question.'»: спрошена ДОЛЯ '.($members !== null ? 'всех участников прошлого рейтинга вместе' : 'прошлого отбора')
                .' в общем итоге того же периода. Готовая доля — share_of_whole_percent (общий итог без отбора — whole_totals). Назови её как есть и первой строкой скажи, '
                .'чья это доля и от какого целого; долю сам не считай и не заменяй долей строк без себестоимости или другой.',
            periodIsDeliberate: $previous->periodIsDeliberate || $delta['period'] !== null,
        );

        return $this->planner->validPivotEdit($plan)
            ? FollowUpResolution::plans([$plan], $changes)
            : FollowUpResolution::clarify(__(self::ASK_WHAT_SHARE, ['question' => $frame->question]));
    }

    /** @param list<string> $changes */
    private function compareWindows(DialogueFrame $frame, QueryPlan $plan, array $changes): FollowUpResolution
    {
        $window = $frame->previousWindow;
        if ($window === null || $plan->tool !== 'run_pivot_query' || $window === $this->planner->windowOf($plan->arguments)) {
            return FollowUpResolution::clarify('Какие два периода сравнить?');
        }
        $args = $plan->arguments;
        unset($args['period']);
        $args['period_start'] = $window['start'];
        $args['period_end'] = $window['end'];
        $base = new QueryPlan($plan->tool, $args, $plan->stage, 'Сопоставляю с ранее указанным периодом', periodIsDeliberate: true);

        return FollowUpResolution::plans([$plan, $base], $changes);
    }

    /**
     * Отбор наоборот: «в списке» становится «не в списке», по магазинам и категориям; null — переворачивать нечего.
     *
     * @param  list<mixed>  $filters
     * @return list<array<string, mixed>>|null
     */
    private function invertedFilters(array $filters): ?array
    {
        $result = [];
        $inverted = false;

        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }

            if (in_array($filter['column'] ?? null, self::FILTER_COLUMNS, true) && in_array($filter['operator'] ?? null, ['eq', 'in'], true)) {
                $filter['operator'] = 'not_in';
                $filter['value'] = array_values((array) $filter['value']);
                $inverted = true;
            }

            $result[] = $filter;
        }

        return $inverted ? $result : null;
    }

    private function focusOf(DialogueFrame $frame, array $changes): string
    {
        return sprintf(
            'Это продолжение прошлого вопроса «%s»: изменено — %s; остальное (показатель, период, отбор, разрез) взято из него без изменений. '
            .'Первой строкой скажи, что изменено и что унаследовано, чтобы читатель видел, о чём число.',
            $frame->question,
            implode(', ', $changes),
        );
    }

    /**
     * Слово после предлога («а по зюзюкам», «а для ХХХ»), которого нет в названиях товаров. Основа — слово без двух
     * последних букв: окончание не должно мешать найти «молоко» по «молоку». null — слова нет или оно известно.
     */
    private function unknownWordAfterPreposition(string $lower): ?string
    {
        if (preg_match('/^[\s\-–—,.]*(?:[а-яё]{1,5}\s+)?(?:по|для|в|во|на|у|без|кроме)\s+(\p{L}{4,})/u', $lower, $match) !== 1) {
            return null;
        }

        $word = $match[1];

        return $this->planner->productWordIsKnown(mb_substr($word, 0, max(3, mb_strlen($word) - 2))) === false ? $word : null;
    }

    private function whatToChange(DialogueFrame $frame): string
    {
        return __(self::ASK_WHAT_TO_CHANGE, ['question' => $frame->question]);
    }

    /**
     * Начинается ли реплика со слова-связки: «а», «теперь», «то же», «а если».
     */
    private function startsWithLead(string $lower): bool
    {
        $leads = QuestionLexicon::group('followup_lead');

        if ($leads === []) {
            return false;
        }

        usort($leads, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/^[\s\-–—,.]*(?:'.implode('|', array_map(static fn (string $lead): string => preg_quote($lead, '/'), $leads)).')(?![\p{L}])/u';

        return preg_match($pattern, $lower) === 1;
    }

    private function mentionsAny(string $lower, string $group): bool
    {
        foreach (QuestionLexicon::group($group) as $phrase) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($phrase, '/').'(?![\p{L}])/u', $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    private function editReport(DialogueFrame $frame, ReportEdit $edit): FollowUpResolution
    {
        $previous = $frame->toPlan();
        $args = $previous->arguments;
        if ($edit->network) {
            $args['filters'] = array_values(array_filter($args['filters'] ?? [],
                static fn (array $filter): bool => ($filter['column'] ?? null) !== 'warehouse'));
            $dimensions = array_values(array_diff($args['dimensions'] ?? [], ['warehouse']));
            if ($edit->byStore) {
                array_unshift($dimensions, 'warehouse');
            }
            $args['dimensions'] = $dimensions;
            if (($args['order_by'] ?? null) === 'warehouse' && ! $edit->byStore) {
                unset($args['order_by'], $args['order_direction']);
            }
            unset($args['offset'], $args['rank_among'], $args['ratio_in_order']);
            $changes = ['отбор по магазинам'];
        } elseif ($edit->replace) {
            if (array_diff(array_column($args['materiality'] ?? [], 'measure'), $edit->metrics) !== []) {
                return FollowUpResolution::clarify('К какому показателю применить порог отбора?');
            }
            if (in_array($args['order_by'] ?? null, $args['measures'], true)) {
                $args['order_by'] = $edit->metrics[0];
            }
            unset($args['summary_measures'], $args['daily_mean'], $args['offset'], $args['ratio_in_order'], $args['list_page'], $args['list_measures']);
            unset($args['product_ranking']);
            $args['measures'] = $edit->metrics;
            if (count($edit->metrics) > 1) {
                if (empty($args['dimensions'])) {
                    $args['summary_measures'] = $edit->metrics;
                } else {
                    $args['list_measures'] = true;
                }
            }
            $changes = ['показатель'];
        } else {
            unset($args['product_ranking']);
            $args['measures'] = array_values(array_unique([...$args['measures'], ...$edit->metrics]));
            $args['summary_measures'] = array_values(array_unique([...($args['summary_measures'] ?? []), ...$edit->metrics]));
            $changes = ['дополнительные показатели'];
        }
        $plan = new QueryPlan($previous->tool, $args, $previous->stage, $previous->rationale,
            focus: $this->focusOf($frame, $changes), periodIsDeliberate: $previous->periodIsDeliberate);
        if (! $this->planner->validPivotEdit($plan)) {
            return FollowUpResolution::clarify('Какие показатели и группировку оставить в отчёте?');
        }

        return $frame->comparing ? $this->compareWindows($frame, $plan, $changes) : FollowUpResolution::plans([$plan], $changes);
    }
}
