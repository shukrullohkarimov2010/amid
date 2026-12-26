<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Agent\ProductGroups;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use Generator;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Цикл ответа: планировщик пишет запрос, валидатор и исполнитель его проверяют, и ошибка один раз за попытку
 * возвращается модели текстом (не больше `chat.sql.max_fixes` исправлений).
 *
 * Сбой самой модели или витрины (`LlmConnectionException`, `DataSourceUnavailableException`) здесь не ловится:
 * это отказ источника, а не ошибка запроса, и отвечает на него вызывающий код.
 */
final class SqlRunLoop
{
    /** Сколько категорий из подобранных шаблоном называется в ответе и в исправлении. */
    private const CATEGORIES_SHOWN = 30;

    public function __construct(
        private readonly SqlPlanner $planner,
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
        private readonly SemanticCatalog $catalog,
        private readonly ?DiagnosesEmptyResults $diagnostics = null,
        private readonly ?CostProbe $costProbe = null,
        private readonly ?FilterProbes $probes = null,
        private readonly ?JoinCheck $joinCheck = null,
        private readonly ?AttributeCoverage $attributes = null,
        private readonly ?RefusalReview $refusals = null,
        private readonly ?ClarificationReview $clarifications = null,
        private readonly ?AnswerReview $answerReview = null,
        private readonly ?CrossCheck $crossCheck = null,
    ) {}

    /**
     * Проверка отказа и уточнения. Замечание модели — когда нужен повторный вызов; иначе итоговый план (возможно, уточнение снято).
     *
     * @param  list<string>  $reviews
     * @return array{plan: SqlPlan, correction: string|null}
     */
    private function review(SqlPlan $plan, SqlPlanRequest $request, ?AccessScope $scope, array &$reviews, bool $final): array
    {
        if ($plan->refusal !== null && ($plan->refusal['kind'] ?? null) === SqlPlan::REFUSAL_NO_DATA && $this->refusals !== null && ! in_array('refusal', $reviews, true) && ! $final) {
            $reviews[] = 'refusal';

            return ['plan' => $plan, 'correction' => $this->refusals->correction($request, $plan)];
        }

        if ($plan->clarification === null || $plan->refusal !== null || $this->clarifications === null) {
            return ['plan' => $plan, 'correction' => null];
        }

        $correction = $this->clarifications->correction($plan);

        if ($correction !== null) {
            if (in_array('clarification', $reviews, true) || $final) {
                return ['plan' => $plan, 'correction' => null];
            }

            $reviews[] = 'clarification';

            return ['plan' => $plan, 'correction' => $correction];
        }

        $compared = $this->clarifications->compare($plan, $scope);

        if ($compared !== null && ! $compared['significant']) {
            $reviews[] = 'clarification_dropped';

            return ['plan' => $plan->answeringFirstOption(
                $plan->clarification['sql'][0],
                __('Вопрос допускал несколько вариантов, они дают почти одинаковые числа: показан первый — «:option».', ['option' => $plan->clarification['options'][0]], $request->language),
            ), 'correction' => null];
        }

        $reviews[] = $compared === null ? 'clarification_unproven' : 'clarification_confirmed';

        return ['plan' => $plan, 'correction' => null];
    }

    /**
     * Если проверка смысла вернула выполненный запрос на доработку, а доработка не дала ответа, остаётся прежний результат:
     * замечание второй модели не должно превращать ответ в отказ. Но и молча показывать забракованное нельзя: прежний
     * результат идёт с предупреждением первой строкой.
     *
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlRun>
     */
    public function run(SqlPlanRequest $request, ?AccessScope $scope): Generator
    {
        $accepted = null;

        try {
            $run = yield from $this->attempts($request, $scope, $accepted);
        } catch (Throwable $e) {
            if ($accepted === null) {
                throw $e;
            }

            Log::warning('SQL-чат: доработка после проверки ответа не удалась', ['error' => $e->getMessage()]);

            return $accepted;
        }

        return $accepted === null || self::answers($run) ? $run : $accepted;
    }

    private static function noted(SqlRun $run, string $note): SqlRun
    {
        return new SqlRun(...array_merge(get_object_vars($run), ['notes' => [...$run->notes, $note]]));
    }

    /**
     * Годится ли итог доработки на замену уже полученному результату.
     */
    private static function answers(SqlRun $run): bool
    {
        if ($run->failure !== null || $run->joinFailure !== null || $run->absent !== null || $run->plan->refusal !== null
            || $run->unresolved !== [] || $run->missingDimensions !== []) {
            return false;
        }

        return $run->result === null ? true : ! $run->result->isEmpty() && ! self::isZero($run->result);
    }

    /**
     * Группа товаров из вопроса отбирается списком её категорий, а не куском слова в названии: «молочны» в названии
     * находит молочный шоколад, а не молочную продукцию.
     */
    private static function groupSearchError(SqlPlan $plan, string $question): ?string
    {
        preg_match_all('/\b(?:product_name|category)\b\s*\)?\s*(?:,|(?:not\s+)?i?like\b)\s*\'([^\']*)\'/iu', (string) $plan->sql, $found);

        foreach (ProductGroups::namedIn($question) as $group) {
            foreach ($found[1] as $literal) {
                if (in_array($literal, $group['categories'], true)) {
                    continue;
                }

                foreach ($group['stems'] as $stem) {
                    if (str_contains(mb_strtolower($literal), $stem)) {
                        return "Слова вопроса называют группу «{$group['title']}»: отбирай её списком категорий, а не поиском «{$literal}» в названии — category IN ('".implode("', '", $group['categories'])."').";
                    }
                }
            }
        }

        return null;
    }

    /**
     * Просит ли вопрос совет: прямо («что с этим делать», «что посоветуешь», «как продвинуть») или как поднять показатель.
     */
    private static function asksForAdvice(string $question): bool
    {
        if (preg_match('/\bчто\s+(?:мне\s+|нам\s+)?(?:(?:с\s+(?:ним|ними|этим|этими|такими)|теперь|дальше)\s+)?(?:делать|сделать|предпринять)\b|\b(?:посовет\p{L}*|порекоменд\p{L}*|рекомендаци\p{L}*|подскажи\p{L}*,?\s+что\s+делать)\b|\b(?:дай|нужен|какой)\s+совет\b|\bкак\s+(?:\p{L}+\s+){0,3}?(?:продвинуть|расшевелить|разогнать|распродать|подтолкнуть)\b/iu', $question) === 1) {
            return true;
        }

        return preg_match('/\bкак\b.{0,85}\b(?:прода\p{L}*|выруч\p{L}*|марж\p{L}*|средн\p{L}*\s+чек\p{L}*|списани\p{L}*)\b/iu', $question) === 1
            && preg_match('/\b(?:лучше|рост\p{L}*|увелич\p{L}*|поднять|повыс\p{L}*|улучш\p{L}*|нараст\p{L}*|уменьш\p{L}*|сократ\p{L}*|снизить)\b/iu', $question) === 1;
    }

    /** Строка в кавычках в тексте запроса. */
    private const LITERAL = "'(?:[^'\\\\]|\\\\.|'')*'";

    /** Значения, с которыми запрос сравнивает колонку категории. */
    private const CATEGORY_VALUES = "/(?<![\w.])((?:\w+\.)?category\s*(?:=|!=|<>|(?:not\s+)?in\s*\()\s*)((?:".self::LITERAL."\s*,?\s*)+)/iu";

    /**
     * Название категории, отличающееся от настоящего только похожими латинскими буквами, «ё», регистром, пробелами
     * или точкой в конце, исправляется на настоящее: из-за одной такой буквы не стоит переписывать весь запрос.
     * Меняются только значения колонки категории: поиск по названию товара остаётся как написан.
     */
    private function respelledCategories(SqlPlan $plan, ?AccessScope $scope): SqlPlan
    {
        $inSql = preg_match(self::CATEGORY_VALUES, (string) $plan->sql) === 1;
        $inFilters = in_array('category', array_column($plan->filters, 'column'), true);

        if (! $inSql && ! $inFilters) {
            return $plan;
        }

        $known = $this->catalog->categoryNames();

        if ($scope?->categories !== null) {
            $known = array_values(array_intersect($known, $scope->categories));
        }

        $key = static fn (string $name): string => trim((string) preg_replace('/\s+/u', ' ', strtr(
            str_replace('ё', 'е', mb_strtolower($name)),
            ['a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'x' => 'х', 'y' => 'у', 'k' => 'к', 'm' => 'м', 't' => 'т'],
        )), ' .');
        $byKey = [];

        foreach ($known as $name) {
            $byKey[$key($name)][] = $name;
        }

        $real = array_flip($known);
        $respell = static function (string $value) use ($byKey, $key, $real): string {
            $candidates = isset($real[$value]) ? [] : ($byKey[$key($value)] ?? []);

            return count($candidates) === 1 ? $candidates[0] : $value;
        };

        if ($inFilters) {
            $plan = $plan->withFilters(array_map(static function (array $filter) use ($respell): array {
                if ($filter['column'] === 'category' && in_array($filter['op'], ['=', '!='], true)) {
                    $filter['value'] = $respell((string) $filter['value']);
                }

                return $filter;
            }, $plan->filters));
        }

        if (! $inSql) {
            return $plan;
        }

        $fixed = preg_replace_callback(self::CATEGORY_VALUES, static fn (array $condition): string => $condition[1].preg_replace_callback(
            '/'.self::LITERAL.'/u',
            static function (array $literal) use ($respell): string {
                $value = strtr(substr($literal[0], 1, -1), ["''" => "'", "\\'" => "'", '\\\\' => '\\']);
                $spelled = $respell($value);

                return $spelled === $value ? $literal[0] : SqlEscaper::literal($spelled);
            },
            $condition[2],
        ), (string) $plan->sql);

        return $fixed === null || $fixed === $plan->sql ? $plan : $plan->withSql($fixed);
    }

    /**
     * Категории, названные в плане, которых в базе нет. Запрос по ним не падает, а молча отвечает не про всё, что
     * спросили: «Конфеты» и «Торты» не совпадают ни с чем, хотя в базе есть «Конфеты батончики» и «Торты (все) СП».
     *
     * @return array{error: string, plan: SqlPlan}|null
     */
    private function unknownCategories(SqlPlan $plan, ?AccessScope $scope): ?array
    {
        $named = [];
        $byFilters = $plan->consultation !== null || $plan->forecast !== null;

        if ($byFilters) {
            foreach ($plan->filters as $filter) {
                if ($filter['column'] === 'category' && in_array($filter['op'], ['=', '!='], true)) {
                    $named[] = (string) $filter['value'];
                }
            }
        } elseif ($plan->hasQuery()) {
            preg_match_all(self::CATEGORY_VALUES, (string) $plan->sql, $conditions);

            foreach ($conditions[2] as $list) {
                preg_match_all('/'.self::LITERAL.'/u', $list, $values);
                foreach ($values[0] as $value) {
                    $named[] = strtr(substr($value, 1, -1), ["''" => "'", "\\'" => "'", '\\\\' => '\\']);
                }
            }
        }

        $known = $named === [] ? [] : $this->catalog->categoryNames();

        if ($known !== [] && $scope?->categories !== null) {
            $known = array_values(array_intersect($known, $scope->categories));
        }

        $missing = $known === [] ? [] : array_values(array_unique(array_diff($named, $known)));

        if ($missing === []) {
            return null;
        }

        // Настоящие названия по первому слову выдуманного: «Конфеты» → все «Конфеты …».
        $similar = [];
        foreach ($missing as $name) {
            $word = preg_split('/[^\p{L}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
            $stem = mb_substr($word, 0, max(4, mb_strlen($word) - 2));
            foreach ($stem === '' ? [] : $known as $real) {
                if (mb_stripos($real, $stem) !== false) {
                    $similar[$real] = $real;
                }
            }
        }
        sort($similar);
        $list = static fn (array $names): string => '«'.implode('», «', $names).'»';
        $error = 'Таких категорий в базе нет: '.$list($missing).'. Бери только точные названия.'
            .($similar === [] ? '' : ' Похожие настоящие: '.$list(array_slice($similar, 0, 80)).'. Если названа группа общим словом, перечисли все подходящие из них и остальные категории этой группы.');

        return ['error' => $error, 'plan' => ! $byFilters ? $plan : $plan->withFilters(array_values(array_filter(
            $plan->filters,
            static fn (array $filter): bool => $filter['column'] !== 'category' || ! in_array((string) $filter['value'], $missing, true),
        )))];
    }

    /**
     * Запрос сравнивает отрезки сильно разной длины и показывает изменение между ними.
     *
     * @return array{long: array{start: string, end: string, days: int}, short: array{start: string, end: string, days: int}}|null
     */
    private function unequalComparison(SqlPlan $plan, ValidatedSql $validated): ?array
    {
        $compares = $plan->comparison !== null
            || preg_match('/change|diff|delta|growth|изменени|прирост|разниц/iu', $plan->sql.' '.implode(' ', array_column($plan->resultColumns, 'title'))) === 1;

        if (! $compares) {
            return null;
        }

        foreach ($validated->views as $view) {
            $window = $this->catalog->dataWindow($view);

            if (($window['last_date'] ?? null) !== null) {
                return SqlPeriod::unequalWindows((string) $plan->sql, $window['first_date'] ?? null, $window['last_date']);
            }
        }

        return null;
    }

    /**
     * @param  array{long: array{start: string, end: string, days: int}, short: array{start: string, end: string, days: int}}  $unequal
     */
    private static function windowsError(array $unequal): string
    {
        ['long' => $long, 'short' => $short] = $unequal;
        $same = SqlPeriod::shift($long['start'], $short['days'] - 1);

        return "Сравниваются отрезки разной длины: {$long['days']} дн. ({$long['start']} — {$long['end']}) и {$short['days']} дн. ({$short['start']} — {$short['end']}), разница сумм тогда в основном из-за числа дней. "
            ."Сравни одинаковое число дней ({$long['start']} — {$same} против {$short['start']} — {$short['end']}) или выручку в среднем за день (сумма / uniqExact(date)). Если человек сам назвал именно эти отрезки, повтори план без изменений.";
    }

    /** Числа, которыми «первые N» чаще называют словами. */
    private const NUMBER_WORDS = [5 => 'пят(?:ь|и|ью|[её]рк\p{L}*)', 7 => 'сем(?:ь|и|ью|[её]рк\p{L}*)', 10 => 'десят(?:ь|и|ью|к\p{L}*)', 15 => 'пятнадцат\p{L}*', 20 => 'двадцат\p{L}*', 30 => 'тридцат\p{L}*', 50 => 'пят(?:ьдесят|идесят\p{L}*)', 100 => '(?:сто|ста|сотн\p{L}*)'];

    /**
     * «Считано не по всем»: запрос сам сузил круг до первых N, а в вопросе этого числа нет.
     */
    private static function cutNote(string $sql, string $question, string $language): ?string
    {
        $cut = SqlClauses::cutUniverse($sql);

        if ($cut === null) {
            return null;
        }

        $asked = '(?<!\d)'.$cut['limit'].'(?!\d)';

        if (isset(self::NUMBER_WORDS[$cut['limit']])) {
            $asked .= '|(?<!\p{L})'.self::NUMBER_WORDS[$cut['limit']].'(?!\p{L})';
        }

        if (preg_match('/'.$asked.'/iu', $question) === 1) {
            return null;
        }

        $what = ['product' => 'товарам', 'category' => 'категориям', 'store' => 'магазинам', 'supplier' => 'поставщикам', 'row' => 'строкам'][$cut['what']];
        $by = ['receipts' => 'по числу чеков', 'revenue' => 'по выручке', 'quantity' => 'по количеству', 'amount' => 'по сумме', 'order' => 'по сортировке запроса'][$cut['by']];

        return __('**Считано не по всем :what:** взяты только первые :count :by, остальные в расчёт не входят.', ['what' => __($what, [], $language), 'count' => $cut['limit'], 'by' => __($by, [], $language)], $language);
    }

    /**
     * Запрос выполнится, но ответит не то: такие ошибки модели известны заранее и возвращаются ей до выполнения.
     *
     * @return list<array{kind: string, error: string}>
     */
    private function meaningErrors(SqlPlan $plan, ValidatedSql $validated, string $question): array
    {
        $sql = (string) $plan->sql;
        $errors = [];

        if (in_array('sales', $validated->views, true)
            && preg_match('/как в учёт|по учёт|по всем строк|бухгалтер|(?<![\p{L}\d])1\s?[сc](?![\p{L}])/iu', $question) !== 1
            && preg_match('/\b(?:sum|avg)(?:If)?\s*\(\s*(?:round\s*\(\s*)?(?:[A-Za-z_]\w*\.)?margin\b|\brevenue\s*-\s*(?:[A-Za-z_]\w*\.)?cost\b/i', $sql) === 1) {
            $errors[] = ['kind' => 'margin', 'error' => 'sum(margin) и revenue - cost считают и строки без себестоимости, где маржа равна выручке: итог завышен в полтора раза. Бери sum(margin_known), а процент — 100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0).'];
        }

        if (in_array('sales', $validated->views, true) && SqlClauses::dividesKnownMarginByAllRevenue($sql)) {
            $errors[] = ['kind' => 'margin', 'error' => 'Маржа по известной себестоимости делится на всю выручку, и процент выходит заниженным. Знаменатель процента маржи — выручка тех же строк: 100 * sum(margin_known) / nullIf(sum(revenue_with_cost), 0).'];
        }

        if (preg_match('/(?:uniqExact|uniq)(?:If)?\s*\(\s*(?:[A-Za-z_]\w*\.)?date\b|count\s*\(\s*distinct\s+(?:[A-Za-z_]\w*\.)?date\b/i', $sql) === 1
            && str_contains($sql, '/') && preg_match('/\bday_complete\b/i', $sql) !== 1 && $this->reachesUnfinishedDay($plan, $validated)) {
            $errors[] = ['kind' => 'average', 'error' => 'Среднее за день захватывает последний день, загруженный не полностью, и занижает последний период. Добавь day_complete = 1 и в сумму, и в число дней.'];
        }

        if (SqlClauses::dividesByOtherViewTotal($sql, $validated->views) && preg_grep('/сет[ьи]/iu', array_column($plan->resultColumns, 'title')) === []) {
            $errors[] = ['kind' => 'share', 'error' => 'Показатель группы делится на общий итог другого представления без той же разбивки: выходит доля от всей сети, а читается как доля внутри группы. Сверни обе стороны подзапросами по ключу группы, соедини и дели на значение той же группы; если нужна именно доля от всей сети, так и назови это в подписи колонки («от выручки всей сети»).'];
        }

        if (in_array('writeoffs', $validated->views, true) && preg_match('/\boperation\b/i', $sql) !== 1
            && (preg_match('/причин|видам|типам|брак|просроч|недостач/iu', $question)
                || ! preg_match('/\b(?:магазин\p{L}*|склад\p{L}*|товар\p{L}*|категори\p{L}*|итого|всего|сумм\p{L}*|общ\p{L}*|документ\p{L}*)\b/iu', $question))) {
            $errors[] = ['kind' => 'writeoffs', 'error' => 'Списания бывают разных видов (operation): брак, просрочка, питание, недостача по инвентаризации — это разные вещи, одной суммой их давать нельзя. Добавь operation в группировку или отбор по смыслу вопроса; «чаще» — это число документов, а не сумма.'];
        }

        if (in_array('sales', $validated->views, true)) {
            foreach (Popularity::objections($question, $sql) as $complaint) {
                $errors[] = ['kind' => 'measure', 'error' => $complaint];
            }
        }

        if (SqlClauses::countsBeforeFilter($sql)) {
            $errors[] = ['kind' => 'count', 'error' => 'count() OVER () посчитан во вложенном запросе, а внешний запрос ещё отбирает строки: общее число не совпадёт со списком. Считай общий итог во внешнем запросе после отбора.'];
        }

        return $errors;
    }

    /**
     * Те же проверки кодом, что и у основного запроса: второй расчёт с известной ошибкой мерилом не служит.
     *
     * @return list<string>
     */
    private function objections(SqlPlan $plan, ValidatedSql $validated, SqlPlanRequest $request, ?AccessScope $scope): array
    {
        $sql = (string) $plan->sql;
        $period = SqlPeriod::mismatch($plan, $request->periodOverride);
        $picked = $this->patternCategories($validated, $plan, $scope);

        return array_values(array_filter([
            ...array_column($this->meaningErrors($plan, $validated, $request->question), 'error'),
            self::incompleteBreakdown($validated, $request->question),
            self::groupSearchError($plan, $request->question),
            $period !== null && $period['hard'] ? $period['message'] : null,
            SqlClauses::ranksDifferentUnitsTogether($sql) ? 'В одном рейтинге смешаны кг и шт: ранжируй их отдельно или по числу чеков.' : null,
            SqlClauses::lagsOverTextLabel($sql) ? 'lag по текстовой подписи периода идёт по алфавиту: посчитай оба периода в одной строке через sumIf.' : null,
            SqlClauses::idleByPlaceMaximum($sql) !== null ? 'max(days_without_sales) показывает место, а не товар: бери min(days_without_sales).' : null,
            $this->joinCheck?->multiplication($validated, $scope) !== null ? 'Соединение размножает строки: сначала агрегируй каждую сторону до ключа соединения.' : null,
            $picked !== null && $picked['homeMade'] ? 'Категории отобраны шаблоном из нескольких корней: перепиши отбор как category IN (точные названия).' : null,
        ]));
    }

    /** Проверяем и последнюю попытку: сверка по отдельным способам оплаты не подтверждает их пересечение. */
    private static function incompleteBreakdown(ValidatedSql $validated, string $question): ?string
    {
        $objection = (new QuestionConstraints($question))->objection($validated);
        if ($objection !== null) {
            return $objection;
        }
        $sql = $validated->sql;
        $withoutStores = EntityHints::withoutStoreNumbers($question);
        if ($withoutStores !== $question && ! preg_match('/кроме|исключ\p{L}*\s+(?:магазин\p{L}*\s+)?амид|\bбез\s+(?:магазин\p{L}*\s+)?амид/iu', $question)) {
            $expected = EntityHints::storeNumbers($question);
            $actual = StoreActivity::numbersIn($sql);
            if (($actual !== [] && array_diff($expected, $actual) !== [])
                || ($actual === [] && ! preg_match('/\b(?:store|store_number)\b/i', $sql))) {
                return 'В вопросе явно указаны номера магазинов Амид: '.implode(', ', $expected).'. Примени их через store_number в SQL и filters. Числа из диапазонов показателей не являются номерами магазинов.';
            }
        }
        if ($withoutStores !== $question
            && preg_match("/\bstore\b\s*\)?\s*(?:,|=|I?LIKE|IN\s*\()\s*'%?амид\s*[-–—№]?\s*\d{1,3}%?'/iu", $sql)) {
            return 'Для магазина с номером используй store_number = номер (или IN для списка) во всех частях SQL и в filters. Краткое имя не совпадает с полным, а поиск по части номера захватывает другие магазины.';
        }
        if ($withoutStores !== $question && ! preg_match('/\bамид\b/iu', $withoutStores)
            && preg_match("/\bsupplier(?:_family)?\b\s*\)?\s*(?:,|=|I?LIKE|IN\s*\()\s*'%?амид(?:\s*[-–—№]?\s*\d+)?%?'/iu", $sql)) {
            return 'Амид с номером обозначает магазин. Оставь отбор по store_number, убери ошибочное условие по названию поставщика из SQL и filters.';
        }
        if (preg_match('/поставщик|контрагент/iu', $question) && ! preg_match('/семейств|групп\p{L}*\s+(?:поставщик|контрагент)|перв\p{L}*\s+слов/iu', $question)
            && preg_match('/\bGROUP\s+BY\s+(?:(?!\b(?:HAVING|ORDER|LIMIT|SELECT|WHERE)\b)[^()])*?\bsupplier_family\b/i', $sql)
            && ! preg_match('/\bGROUP\s+BY\s+(?:\w+\.)?supplier\b/i', $sql)) {
            return 'Нужны отдельные поставщики. Используй supplier в SELECT и GROUP BY. supplier_family объединяет разные названия и меняет рейтинг.';
        }
        if (in_array('cash_shifts', $validated->views, true)
            && preg_match('/совпад/iu', $question) && preg_match('/раньше/iu', $question)
            && preg_match('/позже/iu', $question) && preg_match('/отсутств|нет отметк/iu', $question)
            && preg_match('/\bGROUP\s+BY\b/i', $sql) && ! preg_match('/\b(?:countIf|sumIf|UNION)\b/i', $sql)) {
            return 'GROUP BY пропустит отсутствующие статусы. Выведи четыре отдельных countIf по shift_time_status в одной строке без группировки по статусу. Для средней длительности используй avgIf.';
        }

        if (preg_match('/\bчек\p{L}*/iu', $question) && preg_match('/наличн/iu', $question)
            && preg_match('/\bкарт(?:а|ой|ами|у|е|ы)?\b/iu', $question)
            && preg_match('/одновременн|смешанн|в одном чеке|частично/iu', $question)
            && (! in_array('check_payments', $validated->views, true)
                || ! preg_match('/\bGROUP\s+BY\b[^()]*?\bdocument_id\b/i', $sql)
                || ! preg_match('/\bpayment_method\b/i', $sql))) {
            return 'Нужны оба способа в одном чеке. Внутри запроса сгруппируй check_payments по document_id и получи две суммы через sumIf по payment_method. Снаружи посчитай смешанные чеки через countIf и сохрани остальные запрошенные суммы.';
        }

        if (preg_match('/кассов\p{L}*\s+ордер/iu', $question) && preg_match('/приход/iu', $question) && preg_match('/расход/iu', $question)
            && ! preg_match('/розниц|розничн/iu', $question)
            && array_diff(['cash_in_documents', 'cash_out_documents'], $validated->views) !== []) {
            return 'Для прихода и расхода по ордерам нужны оба источника cash_in_documents и cash_out_documents. Используй UNION ALL с признаком направления и общим отбором по дате.';
        }

        if (in_array('writeoffs', $validated->views, true)
            && preg_match('/магазин/iu', $question) && preg_match('/лидир|рейтинг|топ|наибольш|наименьш|по каждому|для каждого|по магазинам/iu', $question)
            && ! preg_match('/причин|вид[ауыеовм]*\s+списан|типам|брак|просроч|недостач/iu', $question)
            && preg_match('/\bGROUP\s+BY\b[^()]*?\boperation\b/i', $sql)) {
            return 'Нужен итог по магазину, одна строка на магазин. Убери operation из группировки. Сумма — sum(amount), число документов — uniqExact(document_id).';
        }

        return null;
    }

    /** @param  array{column:string,op:string,value:mixed}  $filter */
    private static function isNetworkScope(array $filter): bool
    {
        $column = mb_strtolower(trim($filter['column']));
        $phrases = ['по всей сети', 'вся сеть', 'во всей сети', 'по сети в целом'];
        if (! in_array($column, ['network', 'сеть', ...$phrases], true)
            || ! in_array(mb_strtolower(trim($filter['op'])), ['=', '==', 'in', 'is'], true)) {
            return false;
        }

        $values = is_array($filter['value']) ? array_values($filter['value']) : [$filter['value']];
        if (count($values) !== 1) {
            return false;
        }

        $value = mb_strtolower(trim((string) $values[0]));

        return in_array($value, ['all', 'all stores', 'entire network', 'все', 'все магазины', ...$phrases], true)
            || (in_array($column, $phrases, true) && in_array($value, ['', '1', 'true', 'да'], true));
    }

    private function reachesUnfinishedDay(SqlPlan $plan, ValidatedSql $validated): bool
    {
        foreach ($validated->views as $view) {
            $window = $this->catalog->dataWindow($view);
            $last = $window['last_date'] ?? null;

            if ($last !== null && ! ($window['last_day_complete'] ?? true) && ($plan->period === null || $plan->period['end'] >= $last)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Что попало под отбор категорий по куску названия. Одна категория под простым шаблоном неоднозначности не даёт.
     *
     * @return array{categories: list<string>, homeMade: bool}|null
     */
    private function patternCategories(ValidatedSql $validated, SqlPlan $plan, ?AccessScope $scope): ?array
    {
        $patterns = CategoryPatterns::in((string) $plan->sql);
        $probe = CategoryPatterns::probe($patterns, $plan->period, self::CATEGORIES_SHOWN + 1, in_array('sales', $validated->views, true));

        if ($probe === null) {
            return null;
        }

        try {
            $rows = $this->executor->run($this->validator->validate($probe), $scope)->rows;
        } catch (UnsafeSqlException|SqlExecutionException) {
            return null;
        }

        $categories = array_values(array_map(static fn (array $row): string => (string) $row['category'], $rows));

        return count($categories) < 2 ? null : ['categories' => $categories, 'homeMade' => CategoryPatterns::isHomeMadeGroup($patterns)];
    }

    /**
     * @param  list<string>  $categories
     */
    private static function categoryNote(array $categories, string $language): string
    {
        $items = self::quoted(array_slice($categories, 0, self::CATEGORIES_SHOWN));

        return count($categories) > self::CATEGORIES_SHOWN
            ? __('Категории отобраны по словам в названии; крупнейшие из них: :items.', ['items' => $items], $language)
            : __('Категории отобраны по словам в названии: :items.', ['items' => $items], $language);
    }

    /**
     * @param  list<string>  $names
     */
    private static function quoted(array $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => '«'.rtrim($name, '.').'»', $names));
    }

    /**
     * @return Generator<int, array{id: string, title: string, status: string}, mixed, SqlRun>
     */
    private function attempts(SqlPlanRequest $request, ?AccessScope $scope, ?SqlRun &$accepted): Generator
    {
        $maxFixes = min(2, max(0, (int) config('chat.sql.max_fixes', 2)));
        $corrections = [];
        $problems = [];
        $plan = null;
        $lastError = null;
        $pendingFilters = [];
        $reviews = [];
        $second = null;
        $savedPlan = SalesSelection::quantityPlan($request);
        if ($savedPlan !== null) {
            $maxFixes = 0;
        }

        for ($attempt = 0; $attempt <= $maxFixes; $attempt++) {
            $final = $attempt === $maxFixes;

            yield ['id' => 'plan', 'title' => $attempt === 0 ? 'Составляю запрос к данным' : 'Исправляю запрос', 'status' => 'running'];

            $raw = $savedPlan === null ? $this->planner->raw($request, $corrections) : '';

            try {
                $plan = $savedPlan ?? SalesSelection::boundRanking(SqlPlanner::parse($raw), $request->question);
                if ($attempt === 0 && ! $final && $plan->consultation === null && $plan->clarification === null && $plan->forecast === null
                    && self::asksForAdvice($request->question)) {
                    throw new PlanFormatException('Если просят совет, как улучшить показатель или что делать, верни consultation. Если вместе с советом просят список, перечисли его в show: список и совет даются одним ответом, не откладывай совет на следующий вопрос. Для ссылки на прошлый список нужен scope=previous. Если спрашивают только о фактах, повтори исходный план.');
                }
                if ($plan->forecast === null && $plan->clarification === null && $attempt === 0 && ! $final
                    && preg_match('/\b(?:прогноз\p{L}*|спрогноз\p{L}*|forecast\w*)\b/iu', $request->question)
                    && ($plan->hasQuery() || ($plan->refusal['kind'] ?? null) === SqlPlan::REFUSAL_FORECAST)) {
                    throw new PlanFormatException('В вопросе упомянут прогноз. Если запрошена оценка продаж, верни forecast с будущими датами и period для фактов. Для неподдерживаемой оценки сохрани SQL фактической части. Если прогноз не нужен, повтори исходный план.');
                }
            } catch (PlanFormatException $e) {
                $lastError = $e->getMessage();
                $problems[] = ['kind' => 'format', 'error' => $lastError];
                $corrections[] = ['raw' => $raw, 'error' => $lastError];

                continue;
            }

            $plan = $this->respelledCategories($plan, $scope);
            $unknown = $this->unknownCategories($plan, $scope);

            if ($unknown !== null) {
                $problems[] = ['kind' => 'category', 'error' => $unknown['error']];

                if (! $final) {
                    $corrections[] = ['raw' => $raw, 'error' => $unknown['error']];

                    continue;
                }

                // Попытки кончились: в отборе остаются только настоящие категории.
                $plan = $unknown['plan'];
            }

            yield ['id' => 'plan', 'title' => 'Запрос составлен', 'status' => 'done'];

            // Отказ «нет данных» и уточнение принимаются на веру не сразу: код проверяет их и один раз возвращает модели с доказательствами.
            if (! $plan->hasQuery() && $plan->consultation === null && $plan->forecast === null) {
                $review = $this->review($plan, $request, $scope, $reviews, $final);

                if ($review['correction'] !== null) {
                    $corrections[] = ['raw' => $raw, 'error' => $review['correction']];

                    continue;
                }

                $plan = $review['plan'];
            }

            if (! $plan->hasQuery()) {
                return new SqlRun($plan, problems: $problems, reviews: $reviews);
            }

            $errors = [];
            $validated = null;
            // На последней попытке переписывать некому: код сам меняет max на min.
            $idle = SqlClauses::idleByPlaceMaximum((string) $plan->sql);
            if ($idle !== null && $final) {
                $plan = $plan->withSql($idle);
            }

            try {
                $validated = $this->validator->validate((string) $plan->sql);
            } catch (UnsafeSqlException $e) {
                $message = $e->getMessage();
                if (preg_match('/\bCROSS\s+JOIN\b|\bON\s+1\s*=\s*1\b/i', (string) $plan->sql)) {
                    $message .= ' Для однострочного итога оставь его отдельным блоком и подставь значение скалярным подзапросом: SELECT b.store AS store, b.n AS n, (SELECT n_total FROM totals) AS total_count FROM ranked AS b ORDER BY n DESC. Замени имена своими. Не соединяй итог с рейтингом через JOIN и не придумывай фиктивный ключ.';
                }
                $errors[] = ['kind' => 'validation', 'error' => $message, 'sql' => mb_substr((string) $plan->sql, 0, 900)];
            }

            $periodError = SqlPeriod::mismatch($plan, $request->periodOverride);

            if (SqlClauses::ranksDifferentUnitsTogether((string) $plan->sql)) {
                $errors[] = ['kind' => 'units', 'error' => 'В одном рейтинге количества смешаны кг и шт. Для общего рейтинга без указанной метрики упорядочи по числу чеков uniqExact(document_id). Если человек попросил количество, используй row_number() OVER (PARTITION BY unit ORDER BY sum(quantity) ...) и QUALIFY, без общего LIMIT.'];
            }

            if ($periodError !== null) {
                $derived = $periodError['hard'] ? null : SqlPeriod::derivedFrom((string) $plan->sql);

                if (! $periodError['hard'] && ($final || $this->coversTheSameData($plan, $derived, $validated))) {
                    $plan = $plan->withPeriod($derived);
                } else {
                    $errors[] = ['kind' => 'period', 'error' => $periodError['message']];
                }
            }

            $dropped = [];
            $unresolved = [];

            if ($errors === [] && $validated !== null) {
                if ($request->asksForWholeNetwork()) {
                    $plan = $plan->withFilters(array_values(array_filter($plan->filters, static fn (array $filter): bool => ! self::isNetworkScope($filter))));
                }
                $grounded = $this->ground($plan, $request, $final);
                $plan = $grounded['plan'];
                $dropped = $grounded['dropped'];
                $unresolved = $grounded['unresolved'];
                array_push($errors, ...$grounded['errors']);

                if ($grounded['changed'] && $errors === [] && $unresolved === []) {
                    try {
                        $validated = $this->validator->validate((string) $plan->sql);
                    } catch (UnsafeSqlException $e) {
                        $errors[] = ['kind' => 'validation', 'error' => $e->getMessage()];
                    }
                }
            }

            if ($errors === [] && $unresolved !== []) {
                return new SqlRun($plan, $validated, problems: $problems, unresolved: $unresolved);
            }

            // Реестр условий: условие вопроса из filters либо есть в выполненном SQL, либо честно «такого разреза нет».
            $unapplied = $errors === [] && $validated !== null ? $this->unappliedFilters($plan, $validated, $pendingFilters) : [];

            if ($unapplied !== []) {
                $pendingFilters = array_column($unapplied, 'column');
                if ($final) {
                    return new SqlRun($plan, $validated, problems: $problems, missingDimensions: $unapplied);
                }

                $names = implode(', ', array_map(static fn (array $item): string => '«'.$item['column'].'»', $unapplied));
                $errors[] = ['kind' => 'filters', 'error' => "В filters названы условия {$names}, но в SQL их нет"
                    .(array_filter($unapplied, static fn (array $item): bool => ! $item['exists']) === [] ? '' : ', а колонки для них нет в представлениях')
                    .'. Не подменяй условие общим итогом: примени его в WHERE по подходящей колонке; если такого разреза в данных нет — верни refusal kind=no_data и назови, что в данных есть вместо него.'];
            }

            if ($errors === [] && $validated !== null && ($incomplete = self::incompleteBreakdown($validated, $request->question)) !== null) {
                $errors[] = ['kind' => 'parts', 'error' => $incomplete];
            }

            if ($errors === [] && $validated !== null && ($partsError = $this->partsError($plan, $request->question, null)) !== null) {
                $errors[] = ['kind' => 'parts', 'error' => $partsError];
            }

            if ($errors === [] && ! $final && ($groupError = self::groupSearchError($plan, $request->question)) !== null) {
                $errors[] = ['kind' => 'group', 'error' => $groupError];
            }

            if ($errors === [] && ! $final && $idle !== null) {
                $errors[] = ['kind' => 'idle', 'error' => 'max(days_without_sales) по товару показывает место, где он лежит дольше всего, а не товар: в других магазинах он может продаваться каждый день. Бери min(days_without_sales) и так же назови это в assumptions.'];
            }

            if ($errors === [] && ! $final && SqlClauses::lagsOverTextLabel((string) $plan->sql)) {
                $errors[] = ['kind' => 'order', 'error' => 'lag по текстовой подписи периода идёт по алфавиту («Декабрь» раньше «Ноябрь»), и изменение выходит задом наперёд. Посчитай оба периода в одной строке через sumIf и изменение как (новый − старый) / старый.'];
            }

            if ($errors === [] && ! $final && $validated !== null) {
                array_push($errors, ...$this->meaningErrors($plan, $validated, $request->question));
            }

            // Разные по длине отрезки возвращаются модели один раз: человек мог назвать их сам.
            if ($errors === [] && ! $final && $validated !== null && ! in_array('windows', array_column($problems, 'kind'), true)
                && ($unequal = $this->unequalComparison($plan, $validated)) !== null) {
                $errors[] = ['kind' => 'windows', 'error' => self::windowsError($unequal)];
            }

            if ($errors === [] && $validated !== null) {
                // Права проверяются до чтения: ни окно данных, ни пустой результат не должны говорить о закрытом разделе.
                ViewAccess::assert(ViewAccess::actor(), $validated->views, true, $scope);

                if ($scope?->isRestricted()) {
                    $this->catalog->withClause($validated->views, ViewAccess::scope(ViewAccess::actor(), $validated->views, $scope));
                }
                $absent = $this->absentWindow($plan, $validated);

                if ($absent !== null) {
                    return new SqlRun($plan, $validated, absent: $absent, problems: $problems, dropped: $dropped);
                }

                yield ['id' => 'fetch', 'title' => 'Выполняю запрос', 'status' => 'running'];

                try {
                    $result = $this->executor->run($validated, $scope);
                } catch (SqlExecutionException $e) {
                    yield ['id' => 'fetch', 'title' => 'Запрос не выполнился', 'status' => 'failed'];
                    $errors[] = ['kind' => 'execution', 'error' => $e->getMessage(), 'sql' => mb_substr($validated->sql, 0, 900)];
                    $result = null;
                }

                if ($result !== null) {
                    yield ['id' => 'fetch', 'title' => 'Данные получены', 'status' => 'done'];

                    if ($result->isEmpty() || self::isZero($result)) {
                        $retry = $this->retryWithoutForeignWords($plan, $request, $scope);

                        if ($retry !== null) {
                            [$plan, $validated, $result, $note] = $retry;
                            $dropped[] = $note;
                        }
                    }

                    $multiplied = $this->joinCheck?->multiplication($validated, $scope);

                    if ($multiplied !== null) {
                        $message = "Соединение размножило строки: после JOIN {$multiplied['joined']} строк, а у стороны «много» ({$multiplied['source']}) их {$multiplied['base']} при тех же отборах, значит суммы завышены. "
                            .'Сначала агрегируй каждую сторону подзапросом GROUP BY до ключа соединения и соединяй уже свёрнутые результаты.';

                        if ($final) {
                            return new SqlRun($plan, $validated, problems: [...$problems, ['kind' => 'join', 'error' => $message]], joinFailure: $message);
                        }

                        $errors[] = ['kind' => 'join', 'error' => $message];
                    } elseif (($partsError = $this->partsError($plan, $request->question, $result)) !== null) {
                        $errors[] = ['kind' => 'parts', 'error' => $partsError];
                    } else {
                        $picked = $this->patternCategories($validated, $plan, $scope);

                        if ($picked !== null && $picked['homeMade'] && ! $final) {
                            $errors[] = ['kind' => 'categories', 'error' => 'Категории отобраны шаблоном из нескольких корней: в названия категорий попадают посторонние, а нужные пропускаются. Под отбор попали (крупнейшие по выручке первыми): '
                                .self::quoted($picked['categories']).'. Оставь только те, что по смыслу отвечают на вопрос, добавь недостающие из подсказки и перепиши отбор как category IN (точные названия), без шаблона.'];
                            $lastError = implode(' ', array_column($errors, 'error'));
                            array_push($problems, ...$errors);
                            $corrections[] = ['raw' => $raw, 'error' => $lastError];

                            continue;
                        }

                        $cohort = (new StoreCohort($this->validator, $this->executor))->note($plan, $validated, $scope, $request->language);
                        $cut = self::cutNote((string) $plan->sql, $request->question, $request->language);
                        $unequal = $this->unequalComparison($plan, $validated);
                        $unequalNote = $unequal === null ? null : __('**Отрезки разной длины:** :long дн. против :short дн. Разница в суммах во многом из-за числа дней, по ней нельзя судить о росте или падении.', ['long' => $unequal['long']['days'], 'short' => $unequal['short']['days']], $request->language);
                        $stockGaps = new SoldWithoutStock($this->catalog, $this->validator, $this->executor);
                        $unchecked = $stockGaps->unchecked($validated, $scope, $request->language);
                        $run = new SqlRun(
                            $plan,
                            $validated,
                            $result,
                            $this->diagnose($validated, $result, $scope),
                            problems: $problems,
                            dropped: $dropped,
                            probes: $this->costProbe?->probe($plan, $validated, $scope, $request->language) ?? [],
                            totalRows: $this->totalRows($validated, $result, $scope, $request->question),
                            notes: [...array_filter([
                                $cohort !== null && ! $cohort['decisive'] ? $cohort['text'] : null,
                                // Общая строка о товарах без остатка не нужна, когда названы пропавшие из самого списка.
                                $unchecked === null ? $stockGaps->note($validated, $scope, $request->language) : null,
                            ]), ...($picked === null ? [] : [self::categoryNote($picked['categories'], $request->language)]), ...($this->probes?->notes($plan, $validated, $result, $scope, $request->language) ?? []), ...($this->attributes?->notes($plan, $validated, $result, $scope, $request->language) ?? [])],
                            reviews: $reviews,
                            headlines: array_values(array_filter([$cohort !== null && $cohort['decisive'] ? $cohort['text'] : null, $unequalNote, $cut, $unchecked])),
                        );

                        // Прогноз считает код: проверять в нём вторым расчётом нечего.
                        if ($plan->forecast !== null) {
                            return $run;
                        }

                        // Замечание второй модели возвращает запрос на доработку один раз и только когда остаётся попытка.
                        $complaint = null;

                        if (! $final && $accepted === null && $this->answerReview !== null) {
                            yield ['id' => 'fetch', 'title' => 'Сверяю результат с вопросом', 'status' => 'running'];
                            $complaint = $this->answerReview->complaint($request, $plan, $validated->sql, $result, $run->totalRows, array_map(
                                fn (string $view): string => $view.' — '.$this->catalog->viewDescription($view),
                                $validated->views,
                            ));
                            yield ['id' => 'fetch', 'title' => 'Результат сверен', 'status' => 'done'];
                        }

                        if ($complaint !== null) {
                            // Останется этот результат, только если доработка не даст ответа: тогда он идёт с предупреждением.
                            $accepted = new SqlRun(...array_merge(get_object_vars($run), ['headlines' => [...$run->headlines, __('**Внимание: проверка этого расчёта нашла неточность, а исправить её не получилось.** Числа ниже могут отвечать не совсем на ваш вопрос: сверьте «Как получено» или переспросите, назвав период и отбор.', [], $request->language)]]));
                            $reviews[] = 'answer';
                            $errors[] = ['kind' => 'review', 'error' => 'Проверка смысла: '.$complaint.' Исправь запрос так, чтобы он отвечал на вопрос целиком. Если замечание ошибочно, повтори прежний план без изменений.'];
                        } elseif ($this->crossCheck?->enabled() === true && ! $result->isEmpty()) {
                            if ($second === null) {
                                yield ['id' => 'fetch', 'title' => 'Перепроверяю вторым расчётом', 'status' => 'running'];
                                $second = $this->crossCheck->second($request, $scope, fn (SqlPlan $other, ValidatedSql $checked): array => $this->objections($other, $checked, $request, $scope));
                                yield ['id' => 'fetch', 'title' => 'Перепроверка выполнена', 'status' => 'done'];
                            }

                            if ($second === null) {
                                return $run;
                            }

                            $agreement = CrossCheck::agree($result, $second['result']);
                            if ($agreement === null) {
                                return $run;
                            }
                            if ($agreement) {
                                // Если запрос уже переписан по второму расчёту, совпадение с ним — не независимое подтверждение.
                                return self::noted($run, in_array('cross', $reviews, true)
                                    ? __('Два расчёта разошлись: запрос уточнён после их сравнения, и числа в ответе совпадают со вторым расчётом.', [], $request->language)
                                    : __('Проверено вторым расчётом: числа совпали.', [], $request->language));
                            }

                            $differs = self::noted($run, __('Второй расчёт того же вопроса дал другие числа: проверьте период и условия в «Как получено», а при сомнении уточните вопрос.', [], $request->language));

                            // Переписывать второй раз некому или незачем: расхождение просто называется.
                            if ($final || $accepted !== null) {
                                return $differs;
                            }

                            $accepted = $differs;
                            $reviews[] = 'cross';
                            $errors[] = ['kind' => 'cross', 'error' => CrossCheck::complaint($second['sql'], $second['result'])];
                        } else {
                            return $run;
                        }
                    }
                }
            }

            $lastError = implode(' ', array_column($errors, 'error'));
            array_push($problems, ...$errors);
            $corrections[] = ['raw' => $raw, 'error' => $lastError];
        }

        return new SqlRun($plan ?? new SqlPlan('', null, null, [], [], [], null, null), failure: $lastError ?? 'ответ модели не принят', problems: $problems);
    }

    /**
     * Заземление отборов по названиям (`NameFilters`): слово формы («банка») снимается с запроса с пояснением, обрезок слова
     * вопроса («карт» из «картам») возвращается модели, а если исправлений не осталось — вопрос уходит человеку.
     *
     * @return array{plan: SqlPlan, errors: list<array{kind: string, error: string}>, dropped: list<string>, unresolved: list<string>, changed: bool}
     */
    private function ground(SqlPlan $plan, SqlPlanRequest $request, bool $final): array
    {
        $result = ['plan' => $plan, 'errors' => [], 'dropped' => [], 'unresolved' => [], 'changed' => false];
        $findings = NameFilters::assess((string) $plan->sql, $request->question, $request->candidates);
        $remove = [];

        foreach ($findings as $finding) {
            $cuts = array_column(array_filter($finding['bad'], static fn (array $bad): bool => $bad['kind'] === 'cut'), 'word');
            $forms = array_column(array_filter($finding['bad'], static fn (array $bad): bool => $bad['kind'] === 'form'), 'word');

            if ($cuts !== []) {
                $words = '«'.implode('», «', $cuts).'»';

                if ($final) {
                    array_push($result['unresolved'], ...$cuts);
                } else {
                    $result['errors'][] = ['kind' => 'grounding', 'error' => "Слово {$words} в условии по названию ({$finding['condition']}) — обрезок слова из вопроса, а не название товара: такой отбор находит посторонние товары. "
                        .'Если речь о дисконтных или платёжных картах — используй представления discount_card_sales и card_payments; если о товаре — ищи целое слово как оно записано в справочнике; если неясно, что имеется в виду, верни clarification.'];
                }

                continue;
            }

            if ($forms !== [] && $finding['strong'] === [] && $finding['weak'] === [] && count($forms) === count($finding['bad'])) {
                $remove[$finding['index']] = '«'.implode('», «', $forms).'»';

                continue;
            }

            if ($forms !== []) {
                $result['errors'][] = ['kind' => 'grounding', 'error' => 'Слово '.'«'.implode('», «', $forms)."» в условии ({$finding['condition']}) — слово формы или общее слово, а не название товара: не ищи его подстрокой в названии. Оставь только слова, которые называют товар, категорию или магазин."];
            }
        }

        if ($remove !== [] && $result['errors'] === [] && $result['unresolved'] === []) {
            $sql = (string) $plan->sql;
            krsort($remove);

            foreach ($remove as $index => $words) {
                $without = SqlClauses::withoutCondition($sql, (int) $index);

                if ($without === null) {
                    $result['errors'][] = ['kind' => 'grounding', 'error' => "Слово {$words} в условии по названию — слово формы или общее слово, а не название товара: убери это условие."];

                    continue;
                }

                $sql = $without;
                $result['dropped'][] = __('Не использовал слово :words как название товара: это слово формы упаковки или общее слово, поэтому отбор по нему снят.', ['words' => $words], $request->language);
            }

            if ($result['errors'] === []) {
                $result['plan'] = $plan->withSql($sql);
                $result['changed'] = true;
            }
        }

        return $result;
    }

    /**
     * Пустой или нулевой результат при условии по слову, которого нет ни в вопросе, ни в справочниках: условие снимается,
     * и если без него данные есть, ответ строится по ним — с пометкой первой строкой, что условие убрано и почему.
     *
     * @return array{0: SqlPlan, 1: ValidatedSql, 2: SqlResult, 3: string}|null
     */
    private function retryWithoutForeignWords(SqlPlan $plan, SqlPlanRequest $request, ?AccessScope $scope): ?array
    {
        $findings = array_filter(
            NameFilters::assess((string) $plan->sql, $request->question, $request->candidates),
            static fn (array $finding): bool => $finding['foreign'] !== [] && $finding['strong'] === [] && $finding['bad'] === [] && count($finding['foreign']) === count($finding['weak']),
        );

        foreach (array_slice($findings, 0, 2) as $finding) {
            $without = SqlClauses::withoutCondition((string) $plan->sql, $finding['index']);

            if ($without === null) {
                continue;
            }

            if (array_intersect([$finding['column']], SqlClauses::predicateColumns($without)) === []) {
                continue;
            }

            try {
                $validated = $this->validator->validate($without);
                if ($this->unappliedFilters($plan->withSql($without), $validated) !== []) {
                    continue;
                }
                $result = $this->executor->run($validated, $scope);
            } catch (UnsafeSqlException|SqlExecutionException) {
                continue;
            }

            if ($result->isEmpty() || self::isZero($result)) {
                continue;
            }

            $words = '«'.implode('», «', $finding['foreign']).'»';

            return [
                $plan->withSql($without),
                $validated,
                $result,
                __('Условие по слову :words убрано: с ним в данных ничего не нашлось, а самого слова нет в вашем вопросе как названия. Показан результат без этого условия.', ['words' => $words], $request->language),
            ];
        }

        return null;
    }

    /**
     * Условия из filters плана, которых нет в выполняемом SQL.
     *
     * Даты проверяет SqlPeriod. При повторе модель не может убрать пропущенное условие из плана.
     *
     * @param  list<string>  $pending
     * @return list<array{column: string, exists: bool}>
     */
    private function unappliedFilters(SqlPlan $plan, ValidatedSql $validated, array $pending = []): array
    {
        $names = array_unique([...$pending, ...array_column($plan->filters, 'column')]);
        if ($plan->forecast !== null || $names === []) {
            return [];
        }

        $predicates = SqlClauses::predicateColumns($validated->sql);
        $known = [];

        foreach ($validated->views as $view) {
            array_push($known, ...$this->catalog->columnsOf($view));
        }

        $unapplied = [];

        foreach ($names as $name) {
            $column = mb_strtolower(trim($name));
            $column = str_contains($column, '.') ? explode('.', $column, 2)[1] : $column;
            $column = ['магазин' => 'store', 'склад' => 'store', 'категория' => 'category', 'товар' => 'product_name', 'продукт' => 'product_name', 'поставщик' => 'supplier', 'единица' => 'unit'][$column] ?? $column;

            if (in_array($column, ['date', 'period', 'day', 'month', 'year', 'период', 'дата'], true)) {
                continue;
            }

            $alternatives = match ($column) {
                'store' => ['store', 'store_number'],
                'supplier' => ['supplier', 'supplier_family'],
                'product' => ['product', 'product_name', 'sku'],
                default => [$column],
            };
            if ($column === 'unit' && array_intersect(['quantity_kg', 'quantity_pcs', 'quantity_real_kg', 'quantity_real_pcs'], array_merge(...array_values($validated->columns))) !== []) {
                continue;
            }
            if ($column === 'is_internal_supplier' && $this->excludesInternalSupplierByName($validated->sql, $predicates)) {
                continue;
            }
            if (array_intersect($alternatives, $predicates) === []) {
                $unapplied[] = ['column' => $name, 'exists' => array_intersect($alternatives, $known) !== []];
            }
        }

        return $unapplied;
    }

    /**
     * Внутренний поставщик назван в условии по имени («поставщик != 'Амид РЦ'»): это тот же отбор, что и признак
     * is_internal_supplier, потому что признак определён этим именем. Другое имя поставщика отбором по признаку не считается.
     *
     * @param  list<string>  $predicates  колонки, которые стоят в условиях запроса
     */
    private function excludesInternalSupplierByName(string $sql, array $predicates): bool
    {
        if (array_intersect(['supplier', 'supplier_family'], $predicates) === []) {
            return false;
        }

        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/u", $sql, $literals);

        foreach ($literals[1] as $literal) {
            if (in_array(mb_strtolower(trim($literal)), Fragments::internalSupplierNames(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Части вопроса, которым не хватает периода или колонки в результате.
     *
     * Периоды, названные словами («вчера» и «на этой неделе»), требуют своих частей с периодом; колонка части должна быть в результате.
     */
    private function partsError(SqlPlan $plan, string $question, ?SqlResult $result): ?string
    {
        if (preg_match('/\b(?:сколько|количество)\s+(?:(?:всего|разных|было|есть|у нас|уникальных)\s+)*(?:магазинов|постав[шщ]иков|товаров|категорий|контрагентов)\b[^?]{0,100}?\bи\s+(?:какие\s+|покажи\s+|кто\s+в\s+)?топ[\s–—-]*(\d{1,3})\b/iu', $question, $match)
            && ! preg_match('/\b(?:по каждому|в каждом|отдельно по|для каждого|по группам|по категориям)\b/iu', $question)
            && preg_match_all('/\bтоп[\s–—-]*\d+/iu', $question) === 1) {
            $limit = (int) $match[1];
            if ($result === null && (! preg_match('/\bAS\s+matches_total\b/i', (string) $plan->sql)
                || ! preg_match('/\bLIMIT\s+'.$limit.'\s*$/i', (string) $plan->sql))) {
                return "Пользователь попросил и количество, и топ-{$limit}. Выведи отдельную колонку AS matches_total с общим числом до ограничения, в конце запроса поставь LIMIT {$limit}.";
            }
            if ($result !== null && ! $result->isEmpty() && ($result->matchesTotal() === null || count($result->rows) > $limit)) {
                return 'Нужен один общий итог matches_total для всех строк и только запрошенное число позиций в рейтинге.';
            }
        }
        if ($result === null) {
            $phrases = SqlPeriod::relativePhrases($question);
            $withPeriod = count(array_filter($plan->parts, static fn (array $part): bool => $part['period'] !== null));

            if (count($phrases) >= 2 && $plan->comparison === null && $withPeriod < count($phrases)) {
                return 'В вопросе названо несколько периодов ('.implode(', ', $phrases).'): каждому нужна своя величина в результате. '
                    .'Верни parts с отдельной частью и её period для каждого периода и отдельным столбцом или строкой результата на каждую.';
            }

            return null;
        }

        $missing = (new QuestionConstraints($question))->missingMeasures(count($result->rows), count($result->columns));
        if ($missing !== null) {
            return $missing;
        }
        $columns = array_map('mb_strtolower', $result->columns);

        foreach ($plan->parts as $part) {
            if ($part['column'] !== null && ! in_array(mb_strtolower($part['column']), $columns, true)) {
                return "Часть вопроса «{$part['what']}» ссылается на столбец {$part['column']}, которого нет в результате. Добавь его в запрос или поправь parts.";
            }
        }

        return null;
    }

    /**
     * Сколько строк в результате всего. Результат, обрезанный пределом строк, пересчитывается COUNT-ом от того же запроса:
     * количества в тексте берутся только отсюда, а не из таблицы-превью. Если модель сама просила немного («топ-5»), это не обрезка.
     */
    private function totalRows(ValidatedSql $validated, SqlResult $result, ?AccessScope $scope, string $question): ?int
    {
        $shown = count($result->rows);
        $cap = max(1, min(1000, (int) config('sqlchat.row_limit')));

        // Малый LIMIT — это и есть просьба показать столько («топ-5», «самые продаваемые»); если о числе и рейтинге человек
        // не говорил, предел придуман моделью, и список из десяти строк не должен выглядеть как всё найденное.
        if (! $result->truncated || ($validated->limit < $cap && $validated->limit < 100 && self::askedForRanking($question, $validated->limit))) {
            return $shown;
        }

        $base = SqlClauses::withoutTail($validated->sql);

        if ($base === null) {
            return null;
        }

        try {
            $row = $this->executor->run($this->validator->validate(SqlClauses::rowCount($base)), $scope)->rows[0] ?? null;
        } catch (UnsafeSqlException|SqlExecutionException|DataSourceUnavailableException) {
            return null;
        }

        return is_numeric($row['total_rows'] ?? null) && (int) $row['total_rows'] >= $shown ? (int) $row['total_rows'] : null;
    }

    private static function askedForRanking(string $question, int $limit): bool
    {
        return preg_match('/(?<![\p{L}])(?:топ|top|сам(?:ый|ая|ое|ые|ых|ую|ым|ыми|ому)|лидер\p{L}*|лучш\p{L}*|худш\p{L}*|перв(?:ые|ых|ая|ый)|крупнейш\p{L}*|популярн\p{L}*|(?:больше|меньше|чаще|реже|дольше|дороже|дешевле) всего)(?![\p{L}])/iu', $question) === 1
            || preg_match('/(?<![\d.,])'.$limit.'(?![\d.,])/u', $question) === 1;
    }

    /**
     * Запрос и период плана расходятся только на одну правую границу, и это тот же отрезок данных: последний день периода
     * ещё не загружен («по сегодня» при данных по вчера), загружен не полностью, или это «< 1 января» в запросе против
     * «по 1 января» в периоде, то есть целые месяцы. Период берётся из запроса, переспрашивать модель незачем.
     *
     * @param  array{start: string, end: string}|null  $derived
     */
    private function coversTheSameData(SqlPlan $plan, ?array $derived, ?ValidatedSql $validated): bool
    {
        if ($derived === null || $plan->period === null || $validated === null || $derived['start'] !== $plan->period['start']
            || $derived['end'] !== SqlPeriod::shift($plan->period['end'], -1)) {
            return false;
        }

        if (str_ends_with($plan->period['end'], '-01') && $derived['end'] > $derived['start']) {
            return true;
        }

        $dated = false;

        foreach ($validated->views as $view) {
            $window = $this->catalog->dataWindow($view);
            $last = $window['last_date'] ?? null;

            if ($last === null) {
                continue;
            }

            if ($last > $plan->period['end'] || ($last === $plan->period['end'] && ($window['last_day_complete'] ?? true))) {
                return false;
            }

            $dated = true;
        }

        return $dated;
    }

    /**
     * Запрошенное окно целиком позже последнего загруженного дня всех представлений запроса, у которых есть дата.
     *
     * @return array{start: string, end: string, last: string}|null
     */
    private function absentWindow(SqlPlan $plan, ValidatedSql $validated): ?array
    {
        if ($plan->period === null) {
            return null;
        }

        $last = null;

        foreach ($validated->views as $view) {
            $date = $this->catalog->dataWindow($view)['last_date'] ?? null;

            if ($date !== null) {
                $last = $last === null ? $date : max($last, $date);
            }
        }

        if ($last === null || $plan->period['start'] <= $last) {
            return null;
        }

        return ['start' => $plan->period['start'], 'end' => $plan->period['end'], 'last' => $last];
    }

    /**
     * @return list<string>
     */
    private function diagnose(ValidatedSql $validated, SqlResult $result, ?AccessScope $scope): array
    {
        if ($this->diagnostics === null || (! $result->isEmpty() && ! self::isZero($result))) {
            return [];
        }

        return $this->diagnostics->diagnose($validated, $result, $scope);
    }

    /**
     * Все числа результата — нули (и хотя бы одно число есть): итог «0» без единой строки-основания.
     */
    public static function isZero(SqlResult $result): bool
    {
        $numbers = 0;

        foreach ($result->rows as $row) {
            foreach ($row as $value) {
                if (is_numeric($value)) {
                    $numbers++;

                    if ((float) $value !== 0.0) {
                        return false;
                    }
                }
            }
        }

        return $numbers > 0;
    }
}
