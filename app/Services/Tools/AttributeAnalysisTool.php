<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\ProductAttributeExtractor;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;

/**
 * Анализ того, какие свойства товара связаны с его продажами.
 *
 * Отвечает на вопросы вида «на что смотрит покупатель напитков — на объём
 * или на вкус», «какие лимонады берут», «что общего у товаров, которые
 * продаются лучше». До появления инструмента такой вопрос был для агента
 * ловушкой: витрина не хранит характеристик, вкус и объём спрятаны внутри
 * наименования, и модель, не найдя данных, отвечала общими соображениями
 * о рынке напитков — то есть выдумкой, звучащей как аналитика.
 *
 * Устройство ответа:
 *  1. берётся срез продаж по товарам (период, категория, слово в названии);
 *  2. наименования раскладываются на признаки по явным правилам
 *     (ProductAttributeExtractor) — объём, упаковка, вкус, вид товара;
 *  3. для каждого признака считается, какую долю разброса продаж между
 *     товарами он объясняет (Metrics::varianceExplained), и признаки
 *     упорядочиваются по этой величине.
 *
 * Именно шаг 3 превращает вопрос «на что смотрят» из предмета рассуждения
 * в измеримую величину: «объём объясняет 38% разброса выручки, вкус — 4%».
 * Все числа считает приложение; модели остаётся изложить результат.
 *
 * Ограничение, которое инструмент сообщает в каждом ответе: это структура
 * фактических продаж, а не исследование поведения покупателей. Данных
 * о просмотрах, сравнении и мотивах выбора в системе нет, и подменять
 * одно другим нельзя.
 */
final class AttributeAnalysisTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /**
     * Разбирается та группа товаров, о которой спросили. Категория и магазин
     * берутся из вопроса либо из describe_data — не из общих представлений
     * модели о торговле.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['query', 'category', 'warehouse'];
    }

    /**
     * Сколько товаров разбирать.
     *
     * Разбор идёт в PHP, поэтому предел нужен не для базы, а для честности
     * вывода: срез из десятков тысяч позиций перестаёт быть ответом на
     * вопрос о конкретной группе товаров.
     */
    private const MAX_SKUS = 2000;

    /** Сколько товаров показать в перечне «какие это товары». */
    private const DEFAULT_TOP = 10;

    private const MAX_TOP = 50;

    /** Сколько частых слов вернуть для построения гипотез. */
    private const MAX_TOKENS = 20;

    /** Сколько значений признака показывать. */
    private const MAX_GROUPS = 15;

    /**
     * Ниже этого числа товаров вывод о признаке ненадёжен: разброс продаж
     * пяти позиций объясняется чем угодно, включая случайность.
     */
    private const MIN_SKUS_FOR_CONCLUSION = 8;

    /**
     * Какую долю показателя среза обязаны давать товары с распознанным
     * признаком, чтобы признак попал в рейтинг.
     *
     * Дело не только в честности вывода. Доля объяснённого разброса
     * считается для каждого признака на своей подвыборке — на тех товарах,
     * где признак вообще распознан. Объём распознан у 90% выручки, вкус —
     * у 35%: их величины посчитаны по разным множествам товаров, и ставить
     * такие числа в один рейтинг — сравнивать несравнимое. Порог по
     * покрытию есть условие сопоставимости рейтинга, а не только оговорка
     * для читателя.
     *
     * Признак ниже порога не исчезает из ответа: он остаётся в attributes
     * с названной причиной, по которой не измерен. Скрыть его означало бы
     * выдать неполный разбор за полный.
     */
    private const MIN_COVERAGE_PERCENT = 60.0;

    /**
     * Насколько первый признак обязан опережать второй в пунктах доли
     * объяснённого разброса, чтобы порядок между ними что-то означал.
     *
     * Доля объяснённого разброса — оценка по выборке, а не точная величина,
     * и разница «38% против 36%» держится на нескольких товарах. Ответ
     * «покупатель смотрит на объём, а не на вкус» в таком случае звучит как
     * найденная закономерность, хотя переставить признаки местами могло бы
     * добавление одной позиции в срез.
     *
     * Порог намеренно грубый и намеренно не называется критерием значимости:
     * доверительный интервал для этой величины потребовал бы распределения
     * Фишера или бутстрапа, а обещать статистическую строгость там, где её
     * нет, хуже, чем отказаться ранжировать близкие величины.
     */
    private const MIN_RANKING_GAP_POINTS = 5.0;

    public function __construct(
        AnalyticsSchema $schema,
        QueryCompiler $compiler,
        PeriodResolver $periods,
        ClickHouseService $clickHouse,
        DataFreshnessProbe $freshness,
        private readonly ProductAttributeExtractor $attributes = new ProductAttributeExtractor,
    ) {
        parent::__construct($schema, $compiler, $periods, $clickHouse, $freshness);
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'analyze_product_attributes',
            description: 'Разбор товарной группы по свойствам: какие объёмы, упаковки, вкусы и виды '
                .'товаров в неё входят и НАСКОЛЬКО каждое свойство связано с продажами (доля '
                .'объяснённого разброса выручки между товарами). Отвечает на вопросы «на что '
                .'обращают внимание покупатели — на вкус или на объём», «какие лимонады берут», '
                .'«что общего у товаров, которые продаются лучше», «чем отличается ассортимент». '
                .'Свойства извлекаются из наименований по правилам, доля распознанного возвращается '
                .'честно — вывод по свойству с низким покрытием общим не считается. '
                .'Если нужно проверить собственную гипотезу (например, разделить товары по конкретным '
                .'вкусам), передай custom_groups: {"лимон": ["лимон"], "вишня": ["вишн"]} — '
                .'инструмент посчитает по ним. Список частых слов в наименованиях возвращается '
                .'в frequent_tokens, по нему гипотезу и строй. '
                .'ВАЖНО: это структура фактических продаж, а не данные о поведении покупателей — '
                .'так и говори в ответе.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Слово в наименовании, ограничивающее группу: «лимонад», «сок», '
                            .'«шампунь». Поиск регистронезависимый по вхождению.',
                    ],
                    'category' => [
                        'type' => 'string',
                        'description' => 'Точное название категории. Узнай его через describe_data — не угадывай.',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним магазином. Точное название — через describe_data.',
                    ],
                    'warehouses' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Ограничить несколькими магазинами сразу — магазинами города или формата.',
                    ],
                    'measure' => [
                        'type' => 'string',
                        'description' => 'Что анализировать: revenue (выручка, по умолчанию) или quantity (штуки).',
                        'enum' => ['revenue', 'quantity'],
                    ],
                    'attributes' => [
                        'type' => 'array',
                        'description' => 'Какие свойства разобрать. По умолчанию все: '
                            .implode(', ', array_keys(ProductAttributeExtractor::ATTRIBUTES)).'.',
                        'items' => [
                            'type' => 'string',
                            'enum' => array_keys(ProductAttributeExtractor::ATTRIBUTES),
                        ],
                    ],
                    'custom_attribute' => [
                        'type' => 'string',
                        'description' => 'Название собственного признака для custom_groups, например «вкус».',
                    ],
                    'custom_groups' => [
                        'type' => 'object',
                        'description' => 'Собственное разбиение: {"название группы": ["подстрока", "подстрока"]}. '
                            .'Товар попадает в первую группу, чьё слово нашлось в наименовании.',
                        'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период анализа. По умолчанию last_90_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько товаров показать в перечне (по умолчанию '
                            .self::DEFAULT_TOP.', максимум '.self::MAX_TOP.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_TOP,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments, $user): array {
            $measure = (string) ($arguments['measure'] ?? 'revenue');

            if (! in_array($measure, ['revenue', 'quantity'], true)) {
                throw InvalidAnalyticsQueryException::unknownMeasure(
                    $measure,
                    AnalyticsSchema::TABLE_SALES,
                    ['revenue', 'quantity'],
                );
            }

            $period = $this->periodFor($arguments);
            $groupCategories = $this->categoriesNamedBy($arguments, $period);
            $filters = $this->filtersFrom($arguments, $groupCategories);
            $rows = $this->fetch($this->buildQuery($period, $filters));

            // Слово из вопроса может называть не товар, а товарную группу.
            //
            // «На что смотрят при выборе напитков»: в наименованиях слова
            // «напитки» нет — товары называются «Лимонад», «Сок», «Вода», —
            // зато есть категория «Напитки безалкогольные». Поиск по названию
            // давал ноль позиций, и агент отвечал «продаж нет» при полке,
            // полной напитков. Поэтому пустой результат — повод перечитать
            // слово как название категории, а не повод отказать.
            if ($rows === [] && $this->stringOrNull($arguments['query'] ?? null) !== null
                && $this->stringOrNull($arguments['category'] ?? null) === null) {
                // Поиск по вхождению, а не по точному совпадению: пользователь
                // говорит «напитков», а категория называется «Напитки
                // безалкогольные», и требовать совпадения целиком означало бы
                // не найти ничего второй раз подряд.
                $categoryFilters = $this->buildFilters([[
                    'column' => 'category',
                    'operator' => 'contains',
                    'value' => $arguments['query'],
                ]], AnalyticsSchema::TABLE_SALES);

                foreach (['warehouse'] as $extra) {
                    if (($value = $this->stringOrNull($arguments[$extra] ?? null)) !== null) {
                        $categoryFilters = array_merge($categoryFilters, $this->buildFilters(
                            [['column' => $extra, 'operator' => 'eq', 'value' => $value]],
                            AnalyticsSchema::TABLE_SALES,
                        ));
                    }
                }

                $rows = $this->fetch($this->buildQuery($period, $categoryFilters));

                if ($rows !== []) {
                    $arguments['category_matched_from_query'] = $arguments['query'];
                    $filters = $categoryFilters;
                }
            }

            if ($rows === []) {
                return $this->success(
                    [
                        'found' => false,
                        'selection' => $this->selectionDescription($arguments),
                        'conclusion' => 'В выбранной группе за период нет ни одной продажи. Это достоверный '
                            .'результат: сообщи об отсутствии продаж и не описывай ассортимент по памяти.',
                    ] + $this->sourceMeta($period),
                    'Данных для разбора нет',
                );
            }

            $products = $this->products($rows, $measure);
            $analysis = $this->analyze($products, $arguments, $measure);

            // Спрошено одно свойство — ответ это рейтинг его значений, а не то, насколько оно объясняет разброс по товарам.
            if ($this->answersWithValues($arguments) && count($analysis['attributes']) === 1) {
                $analysis = $this->asValueRanking($analysis, $measure);
            }

            $valueRanking = $this->answersWithValues($arguments) && count($analysis['attributes']) === 1
                ? $this->valueRankingRows($analysis['attributes'][0]['all_values'] ?? $analysis['attributes'][0]['values'] ?? [], $measure)
                : [];

            foreach ($analysis['attributes'] as $index => $attributeAnalysis) {
                unset($analysis['attributes'][$index]['all_values']);
            }

            $categoryBreakdown = $this->categoryBreakdown($products);

            $categoryNote = $groupCategories === [] ? '' : sprintf(
                ' Отобраны товары категорий: «%s». Товары, у которых слово «%s» есть только в названии, а категория другая, в расчёт не входят — скажи это в ответе.',
                implode('», «', $groupCategories),
                trim((string) $arguments['query']),
            ).(count($groupCategories) > 1 ? sprintf(
                ' В справочнике «%s» — это несколько отдельных категорий (%d), и ответ складывается из них всех: назови каждую категорию и её долю из category_breakdown. '
                    .'Подписи вроде «ж/б», «п/б», «с/б», «т/п» — сокращения упаковки (жестяная банка, пластиковая бутылка, стекло, тетрапак); других расшифровок не выдумывай.',
                trim((string) $arguments['query']),
                count($groupCategories),
            ) : '');

            // Выборка ограничена самыми продаваемыми артикулами. Если срез больше — это надо сказать числами,
            // а не молчать: «покрытие 80 %» считалось внутри выборки и выглядело как покрытие всего среза.
            $slice = count($rows) >= self::MAX_SKUS ? $this->sliceTotals($period, $filters, $measure, array_sum(array_column($products, 'value'))) : null;
            $sliceNote = $slice !== null
                ? sprintf(
                    ' Разобраны %d самых продаваемых артикулов из %d в срезе: они дают %s%% показателя среза, остальные %d в разбор не вошли — '
                        .'вывод относится к этой части, а не ко всему срезу.',
                    count($products),
                    $slice['sku_total'],
                    $slice['analyzed_share_percent'] ?? 'н/д',
                    max(0, $slice['sku_total'] - count($products)),
                )
                : '';
            $top = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_TOP, self::MAX_TOP);

            return $this->success(
                [
                    'found' => true,
                    'selection' => $this->selectionDescription($arguments),
                    'selected_categories' => $groupCategories,
                    'category_breakdown' => $categoryBreakdown,
                    'measure' => $measure,
                    'products_analyzed' => count($products),
                    'slice' => $slice,
                    'total_value' => Metrics::round(array_sum(array_column($products, 'value')), 2),
                    'attributes' => $analysis['attributes'],
                    'ranking' => $analysis['ranking'],
                    'measured_attributes' => $analysis['measured_attributes'],
                    // Признак ставится в рейтинг только вместе с ответом на
                    // вопрос, можно ли этим рейтингом пользоваться. Без этого
                    // флага порядок в списке читается как вывод независимо
                    // от того, держится он на разнице в сорок пунктов или
                    // в один.
                    'ranking_conclusive' => $analysis['ranking_conclusive'],
                    'ranking_gap_points' => $analysis['ranking_gap_points'],
                    'min_ranking_gap_points' => $analysis['min_ranking_gap_points'],
                    // Перечень товаров уходит из ответа, когда спрошено
                    // ОДНО свойство: ответом тогда служат значения этого
                    // свойства, а не отдельные товары.
                    //
                    // Живой прогон: на вопрос «какие бренды продаются
                    // лучше» модель называла лидером марку «Сладкий Мир»
                    // с выручкой 8 528 231,58 ₽ — это выручка одного
                    // товара «Торт бисквитный „Сладкий Мир"» из этого
                    // перечня, тогда как марка целиком дала 10 254 089,57 ₽
                    // на четырнадцати позициях. Число настоящее и взято
                    // из этого же ответа, поэтому рубеж происхождения
                    // его пропускает; неверен не источник, а то, к чему
                    // оно относится.
                    'top_products' => $this->answersWithValues($arguments)
                        ? []
                        : array_slice($products, 0, $top),
                    // Что рисовать на графике, знает инструмент.
                    //
                    // Без этой пометки сборщик брал первый попавшийся набор
                    // строк — служебную таблицу признаков, — и на графике
                    // стояли «values_count», «recognized_skus»,
                    // «coverage_percent»: семь рядов разной природы под
                    // английскими именами. Товаров, о которых спросили,
                    // на картинке не было вовсе.
                    //
                    // Спрошено ОДНО свойство — на графике его значения («яблоко», «персик»), а не товары, которых в
                    // таком ответе нет (top_products пуст), и не служебные слова наименований из frequent_tokens:
                    // сборщик подхватывал их как «первый набор строк», и на картинке стояли «сок», «т/п», «200мл»,
                    // «добрый» с числом товаров, хотя рейтинг вкусов был совсем другим.
                    'value_ranking' => $valueRanking,
                    // Подпись колонки значений на графике — название свойства («Вкус или вид»), а не «Значение».
                    ...($valueRanking === [] ? [] : ['field_labels' => ['value' => (string) ($analysis['attributes'][0]['label'] ?? 'Значение')]]),
                    'chart_rows' => $valueRanking === [] ? 'top_products' : 'value_ranking',
                    'chart_label' => $valueRanking === [] ? 'product_name' : 'value',
                    'frequent_tokens' => $this->frequentTokens($products),
                    'conclusion' => $analysis['conclusion'].$categoryNote.$sliceNote,
                    'caveats' => [
                        'Это структура фактических продаж, а не исследование поведения покупателей: '
                            .'данных о просмотрах, сравнении товаров и мотивах выбора в системе нет.',
                        'Свойства извлечены из наименований товаров по правилам разбора. Смотри coverage '
                            .'у каждого свойства: при низком покрытии вывод относится только к распознанной части.',
                        'Свойство с покрытием ниже '.self::MIN_COVERAGE_PERCENT.'% в рейтинг не включено: '
                            .'его величина посчитана по другой подвыборке товаров и с остальными несопоставима. '
                            .'Причина по каждому такому свойству указана в explains_comment.',
                        'При ranking_conclusive=false упорядоченного рейтинга нет вовсе: величины лежат '
                            .'в measured_attributes по алфавиту, потому что разрыв между ними меньше точности '
                            .'оценки. Не называй в этом случае ни одно свойство более важным, определяющим, '
                            .'решающим или имеющим наибольшее значение — их различие не измеримо.',
                        'Связь свойства с продажами не означает причины: на выручку влияют также цена, '
                            .'промо, выкладка и наличие товара на полке.',
                        ...(in_array('brand', array_column($analysis['attributes'], 'attribute'), true) || $this->answersWithValues($arguments)
                            ? ['Марка берётся из кавычек наименования, а без них — из слов между видом товара и размером '
                                .'(«Сок Добрый 1л» — марка «Добрый»). Это правило по порядку слов, а не справочник марок: '
                                .'одна марка в разных написаниях («Tropic» и «Тропик») считается разными, '
                                .'а у «Алоэ Вера Амид» в марку попало и название вкуса. Скажи об этом одной фразой.']
                            : []),
                    ],
                ] + $this->sourceMeta($period),
                'Разбор ассортимента по свойствам выполнен',
            );
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodFor(array $arguments): array
    {
        $explicit = $this->stringOrNull($arguments['period'] ?? null) !== null
            || $this->stringOrNull($arguments['period_start'] ?? null) !== null;

        return $explicit ? $this->resolvePeriod($arguments) : $this->periods->resolve('last_90_days');
    }

    /**
     * Отбор товаров: слово в наименовании, категория, магазин.
     *
     * Значения проходят обычным путём через AnalyticsFilter, то есть
     * сверяются со схемой и экранируются — модель не пишет SQL и здесь.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $groupCategories  категории, названные словом запроса
     * @return list<AnalyticsFilter>
     */
    private function filtersFrom(array $arguments, array $groupCategories = []): array
    {
        $specifications = [];

        if ($groupCategories !== []) {
            $specifications[] = ['column' => 'category', 'operator' => 'in', 'value' => $groupCategories];
        } elseif (($query = $this->stringOrNull($arguments['query'] ?? null)) !== null) {
            // Одно слово ищется по началу слова: «кола» стоит внутри
            // «шоколад», «сок» — внутри «Колосок», и вхождение приводило
            // бы разбор свойств к чужим товарам. Составной запрос остаётся
            // на вхождении: правило начала слова оставляет от значения
            // только буквы, и «родник плюс» перестало бы находиться вовсе.
            $specifications[] = [
                'column' => 'product_name',
                'operator' => preg_match('/^\p{L}+$/u', trim($query)) === 1 ? 'word_starts' : 'contains',
                'value' => $query,
            ];
        }

        if (($category = $this->stringOrNull($arguments['category'] ?? null)) !== null) {
            $specifications[] = ['column' => 'category', 'operator' => 'eq', 'value' => $category];
        }

        if (($warehouse = $this->stringOrNull($arguments['warehouse'] ?? null)) !== null) {
            $specifications[] = ['column' => 'warehouse', 'operator' => 'eq', 'value' => $warehouse];
        } elseif (($warehouseList = $this->warehouseList($arguments)) !== []) {
            $specifications[] = ['column' => 'warehouse', 'operator' => 'in', 'value' => $warehouseList];
        }

        return $this->buildFilters($specifications, AnalyticsSchema::TABLE_SALES);
    }

    /**
     * Категории, названные словом запроса: «сок» — это «Сок т/п» и «Сок п/б», а не всё, где в названии есть «сок».
     *
     * Отбор по слову в названии приносил в «соки» йогурт, консервы «в собственном соку», соковыжималки и фен.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<string>
     */
    private function categoriesNamedBy(array $arguments, array $period): array
    {
        $query = FilterValueResolver::normalize((string) $this->stringOrNull($arguments['query'] ?? null));

        if ($this->stringOrNull($arguments['category'] ?? null) !== null || preg_match('/^\p{L}{3,}$/u', $query) !== 1) {
            return [];
        }

        $rows = $this->fetch(sprintf(
            'SELECT DISTINCT category AS category_name FROM %s WHERE %s ORDER BY category_name',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, []),
        ));

        // «соки» называет категории, начинающиеся словом «Сок».
        $forms = [$query, (string) preg_replace('/[иы]$/u', '', $query)];
        $named = [];

        foreach ($rows as $row) {
            $category = (string) ($row['category_name'] ?? '');
            $first = preg_split('/[\s,(]+/u', FilterValueResolver::normalize($category))[0] ?? '';

            if ($category !== '' && in_array($first, $forms, true)) {
                $named[] = $category;
            }
        }

        return $named;
    }

    /**
     * Ответ на вопрос об одном свойстве: рейтинг его значений по продажам.
     *
     * Доля объяснённого разброса отвечает на другое — почему один ТОВАР продаётся лучше другого. На «какие вкусы
     * берут» из неё выходило «выраженного предпочтения не видно», когда яблочного сока продавали вдвое больше
     * следующего вкуса.
     *
     * @param  array{attributes: list<array<string, mixed>>, ranking: list<array<string, mixed>>, measured_attributes: list<array<string, mixed>>, ranking_conclusive: bool, ranking_gap_points: float|null, min_ranking_gap_points: float, conclusion: string}  $analysis
     * @return array<string, mixed>
     */
    private function asValueRanking(array $analysis, string $measure): array
    {
        $attribute = $analysis['attributes'][0];
        $values = $attribute['values'];

        if (count($values) < 2) {
            return $analysis;
        }

        $unit = (string) $this->schema->measure(AnalyticsSchema::TABLE_SALES, $measure)['unit'];
        $parts = [];

        foreach (array_slice($values, 0, 10) as $position => $row) {
            $parts[] = sprintf(
                '%d) «%s» — %s %s (%s%%)',
                $position + 1,
                $row['value'],
                number_format((float) $row['total'], 2, ',', ' '),
                $unit,
                str_replace('.', ',', (string) $row['share_percent']),
            );
        }

        $ratio = (float) $values[1]['total'] > 0 ? round((float) $values[0]['total'] / (float) $values[1]['total'], 1) : null;
        $leader = $ratio !== null && $ratio < 1.1
            ? sprintf('Первые два значения идут почти наравне: «%s» и «%s».', $values[0]['value'], $values[1]['value'])
            : sprintf(
                'Лидер — «%s»: %s%% распознанного%s.',
                $values[0]['value'],
                str_replace('.', ',', (string) $values[0]['share_percent']),
                $ratio === null ? '' : sprintf(', в %s раза больше, чем «%s»', str_replace('.', ',', (string) $ratio), $values[1]['value']),
            );

        $coverage = $attribute['coverage_percent'];
        $missing = $coverage === null || $coverage >= 100.0 ? '' : sprintf(
            ' Признак «%s» распознан у %s%% показателя; у остальных %s%% значения в названии нет, и в рейтинг они не входят — обязательно скажи это.',
            $attribute['label'],
            str_replace('.', ',', (string) $coverage),
            str_replace('.', ',', (string) Metrics::round(100.0 - $coverage, 2)),
        );

        $analysis['conclusion'] = sprintf(
            'Продажи по значениям признака «%s»: %s. %s%s Это рейтинг фактических продаж: отвечай по нему и не пиши, что выраженного предпочтения не видно.',
            $attribute['label'],
            implode('; ', $parts),
            $leader,
            $missing,
        );
        $analysis['attributes'][0]['explains_percent'] = null;
        $analysis['attributes'][0]['explains_percent_uncorrected'] = null;
        $analysis['attributes'][0]['explains_comment'] = '';
        $analysis['ranking'] = [];
        $analysis['measured_attributes'] = [];
        $analysis['ranking_conclusive'] = null;
        $analysis['ranking_gap_points'] = null;

        return $analysis;
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     */
    private function buildQuery(array $period, array $filters): string
    {
        // Псевдонимы намеренно не совпадают с именами колонок.
        //
        // Было `any(product_name) AS product_name`, и ClickHouse, разбирая
        // WHERE с отбором по product_name, подставлял туда псевдоним —
        // то есть агрегатную функцию — и отклонял запрос целиком
        // (ILLEGAL_AGGREGATION). Инструмент сообщал «витрина недоступна»
        // на полностью работающей витрине. То же касается revenue и quantity:
        // они участвуют и в WHERE, и в ORDER BY.
        return sprintf(
            'SELECT sku, any(product_name) AS item_name, any(category) AS item_category, '
            .'%s AS total_revenue, %s AS total_quantity, %s AS orders_count '
            .'FROM %s WHERE %s GROUP BY sku ORDER BY total_revenue DESC LIMIT %d',
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'revenue'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'quantity'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'orders_count'),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, $filters),
            self::MAX_SKUS,
        );
    }

    /**
     * Привести строки витрины к перечню товаров с разобранными свойствами.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function products(array $rows, string $measure): array
    {
        $products = [];

        // Имена полей здесь — псевдонимы из запроса, а не имена колонок
        // витрины: совпадение приводило к тому, что ClickHouse подставлял
        // агрегат в WHERE и отклонял запрос.
        $measureColumn = $measure === 'quantity' ? 'total_quantity' : 'total_revenue';

        foreach ($rows as $row) {
            $name = (string) ($row['item_name'] ?? '');

            $products[] = [
                'sku' => (string) ($row['sku'] ?? ''),
                'product_name' => $name,
                'category' => (string) ($row['item_category'] ?? ''),
                'revenue' => $this->floatOrZero($row['total_revenue'] ?? null),
                'quantity' => $this->floatOrZero($row['total_quantity'] ?? null),
                'orders_count' => (int) ($row['orders_count'] ?? 0),
                'value' => $this->floatOrZero($row[$measureColumn] ?? null),
                'attributes' => $this->attributes->extract($name),
            ];
        }

        // Сортировка по анализируемому показателю, а не по порядку из запроса:
        // запрос упорядочен по выручке, и при measure=quantity перечень
        // «какие это товары» показывал бы не тех, о ком идёт речь в разборе.
        usort($products, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return $products;
    }

    /**
     * Разбор по каждому признаку и упорядочивание признаков по силе связи.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  array<string, mixed>  $arguments
     * @return array{attributes: list<array<string, mixed>>, ranking: list<array<string, mixed>>, measured_attributes: list<array<string, mixed>>, ranking_conclusive: bool, ranking_gap_points: float|null, min_ranking_gap_points: float, conclusion: string}
     */
    private function analyze(array $products, array $arguments, string $measure): array
    {
        $requested = $this->requestedAttributes($arguments);
        $analyzed = [];

        foreach ($requested as $attribute) {
            $assignment = [];

            foreach ($products as $index => $product) {
                $assignment[$index] = $product['attributes'][$attribute] ?? null;
            }

            $analyzed[] = $this->describeAttribute(
                $attribute,
                ProductAttributeExtractor::ATTRIBUTES[$attribute],
                $assignment,
                $products,
                $measure,
            );
        }

        $custom = $this->customAssignment($arguments, $products);

        if ($custom !== null) {
            $analyzed[] = $this->describeAttribute(
                'custom',
                $custom['label'],
                $custom['assignment'],
                $products,
                $measure,
            );
        }

        // Признаки, по которым сила связи не считается (мало данных или
        // одно значение), в рейтинг не попадают: место в рейтинге означает
        // измеренную величину, а не «мы попробовали и не смогли».
        $ranked = array_values(array_filter(
            $analyzed,
            static fn (array $item): bool => $item['explains_percent'] !== null,
        ));

        usort($ranked, static fn (array $a, array $b): int => $b['explains_percent'] <=> $a['explains_percent']);

        // Разрыв между первым и вторым признаком решает, значит ли
        // что-нибудь их порядок. Один измеренный признак — не рейтинг:
        // сказать «он объясняет столько-то» можно, а «он важнее прочих»
        // нельзя, потому что прочие не измерены.
        $gap = count($ranked) >= 2
            ? Metrics::round((float) $ranked[0]['explains_percent'] - (float) $ranked[1]['explains_percent'], 2)
            : null;

        $conclusive = $gap !== null && $gap >= self::MIN_RANKING_GAP_POINTS;

        $measured = array_map(static fn (array $item): array => [
            'attribute' => $item['attribute'],
            'label' => $item['label'],
            'explains_percent' => $item['explains_percent'],
            'coverage_percent' => $item['coverage_percent'],
            'values_count' => $item['values_count'],
        ], $ranked);

        // Упорядоченный список отдаётся модели только тогда, когда порядок
        // в нём что-то означает.
        //
        // Наблюдалось на живой модели: инструмент вернул нулевую долю
        // объяснённого разброса у всех признаков и вывод «ранжировать
        // нельзя», а ответ вышел такой — «объём имеет наибольшее значение
        // среди анализируемых атрибутов, однако объясняет лишь 0%».
        // Оговорка прочитана, вывод сделан противоположный: первый элемент
        // списка с названием «ranking» читается как ответ на вопрос
        // сильнее любого текста рядом. Поэтому при незначимом разрыве
        // упорядоченного списка не существует вовсе, а величины лежат
        // в measured_attributes по алфавиту.
        $unordered = $measured;
        usort($unordered, static fn (array $a, array $b): int => strcmp((string) $a['label'], (string) $b['label']));

        return [
            'attributes' => $analyzed,
            'ranking' => $conclusive ? $measured : [],
            'measured_attributes' => $unordered,
            'ranking_conclusive' => $conclusive,
            'ranking_gap_points' => $gap,
            'min_ranking_gap_points' => self::MIN_RANKING_GAP_POINTS,
            'conclusion' => $this->conclusion($ranked, $analyzed, count($products), $measure, $gap),
        ];
    }

    /**
     * Значения свойства строками для графика: значение, величина показателя, доля.
     *
     * @param  list<array<string, mixed>>  $values
     * @return list<array<string, mixed>>
     */
    private function valueRankingRows(array $values, string $measure): array
    {
        if (count($values) < 2) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'value' => (string) $row['value'],
            $measure => $row['total'],
            'share_percent' => $row['share_percent'],
        ], array_values($values));
    }

    /**
     * Отвечают ли на вопрос значения признака, а не отдельные товары.
     *
     * Спрошено одно свойство — значит, спрошен перечень его значений
     * («какие бренды продаются лучше»), и перечень товаров в ответе
     * становится источником чужих чисел.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function answersWithValues(array $arguments): bool
    {
        $requested = $arguments['attributes'] ?? null;

        return is_array($requested) && count($requested) === 1;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function requestedAttributes(array $arguments): array
    {
        $available = array_keys(ProductAttributeExtractor::ATTRIBUTES);
        $requested = $arguments['attributes'] ?? null;

        if (! is_array($requested) || $requested === []) {
            return $available;
        }

        $selected = [];

        foreach ($requested as $attribute) {
            $attribute = is_string($attribute) ? $attribute : '';

            if (! in_array($attribute, $available, true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                    'признак «%s» неизвестен. Допустимы: %s',
                    $attribute,
                    implode(', ', $available),
                ));
            }

            $selected[] = $attribute;
        }

        return array_values(array_unique($selected));
    }

    /**
     * Разбиение по гипотезе модели.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<array<string, mixed>>  $products
     * @return array{label: string, assignment: array<int, string|null>}|null
     */
    private function customAssignment(array $arguments, array $products): ?array
    {
        $groups = $arguments['custom_groups'] ?? null;

        if (! is_array($groups) || $groups === []) {
            return null;
        }

        $normalized = [];

        foreach ($groups as $label => $needles) {
            $label = (string) $label;

            if (is_string($needles)) {
                $needles = [$needles];
            }

            if (! is_array($needles) || $needles === []) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    "группа «{$label}» должна содержать хотя бы одно слово для поиска",
                );
            }

            $normalized[$label] = array_map(
                static fn (mixed $needle): string => mb_strtolower(trim((string) $needle)),
                array_values($needles),
            );
        }

        $assignment = [];

        foreach ($products as $index => $product) {
            $name = mb_strtolower((string) $product['product_name']);
            $assignment[$index] = null;

            foreach ($normalized as $label => $needles) {
                foreach ($needles as $needle) {
                    if ($needle !== '' && str_contains($name, $needle)) {
                        $assignment[$index] = $label;

                        break 2;
                    }
                }
            }
        }

        return [
            'label' => $this->stringOrNull($arguments['custom_attribute'] ?? null) ?? 'Заданное разбиение',
            'assignment' => $assignment,
        ];
    }

    /**
     * Свести признак: значения, их доли и сила связи с продажами.
     *
     * @param  array<int, string|null>  $assignment  значение признака для каждого товара
     * @param  list<array<string, mixed>>  $products
     * @return array<string, mixed>
     */
    private function describeAttribute(
        string $attribute,
        string $label,
        array $assignment,
        array $products,
        string $measure,
    ): array {
        $groups = [];
        $recognizedValue = 0.0;
        $recognizedSkus = 0;
        $totalValue = 0.0;

        foreach ($products as $index => $product) {
            $value = (float) $product['value'];
            $totalValue += $value;
            $groupName = $assignment[$index] ?? null;

            if ($groupName === null) {
                continue;
            }

            $groups[$groupName][] = $index;
            $recognizedValue += $value;
            $recognizedSkus++;
        }

        // Сила связи считается только по распознанной части: товары
        // с неизвестным значением признака — это не отдельная группа
        // «прочее», а отсутствие наблюдения, и смешивать их с реальными
        // значениями означало бы измерять качество разбора вместо признака.
        $valuesByGroup = [];

        foreach ($groups as $groupName => $indexes) {
            $valuesByGroup[$groupName] = array_map(
                static fn (int $index): float => (float) $products[$index]['value'],
                $indexes,
            );
        }

        $coverage = Metrics::share($recognizedValue, $totalValue);

        // Покрытие считается двумя мерами, и обе обязательны.
        //
        // Доля показателя отвечает на вопрос «описывает ли разбор эту
        // группу товаров»: признак, найденный у процента выручки, о группе
        // не говорит ничего. Доля товаров отвечает на другой вопрос —
        // «сопоставима ли величина с остальными»: признак, распознанный
        // у сотни крупнейших позиций из двух тысяч, даёт 70% выручки, но
        // его ω² посчитана по другому множеству товаров, чем ω² признака,
        // распознанного у всех. Ставить такие числа в один рейтинг нельзя,
        // сколько бы выручки за ними ни стояло.
        $skuCoverage = Metrics::share((float) $recognizedSkus, (float) count($products));

        // Величина считается только тогда, когда её можно поставить в один
        // ряд с другими: есть что сравнивать (два значения), есть на чём
        // (достаточно товаров) и разбор охватывает основную часть среза
        // и по деньгам, и по позициям. Иначе число не возвращается вовсе —
        // присутствующее explains_percent означает «измерено и сопоставимо»,
        // и другого прочтения у него нет.
        $measurable = count($valuesByGroup) >= 2
            && $recognizedSkus >= self::MIN_SKUS_FOR_CONCLUSION
            && $coverage !== null
            && $coverage >= self::MIN_COVERAGE_PERCENT
            && $skuCoverage !== null
            && $skuCoverage >= self::MIN_COVERAGE_PERCENT;

        $variance = $measurable ? Metrics::varianceExplained($valuesByGroup) : null;

        $rows = [];

        foreach ($valuesByGroup as $groupName => $values) {
            $sum = array_sum($values);

            $rows[] = [
                'value' => $groupName,
                'skus' => count($values),
                'total' => Metrics::round($sum, 2),
                'share_percent' => Metrics::share($sum, $recognizedValue),
                'average_per_sku' => Metrics::mean($values),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'attribute' => $attribute,
            'label' => $label,
            'measure' => $measure,
            'values_count' => count($rows),
            'recognized_skus' => $recognizedSkus,
            'coverage_percent' => $coverage,
            'sku_coverage_percent' => $skuCoverage,
            'min_coverage_percent' => self::MIN_COVERAGE_PERCENT,
            // Основная величина — ω², с поправкой на число групп: без неё
            // признак с двадцатью значениями по два товара всегда выглядел бы
            // важнее признака с двумя значениями по сотне.
            'explains_percent' => $variance['omega_squared'] ?? null,
            'explains_percent_uncorrected' => $variance['eta_squared'] ?? null,
            'explains_comment' => $this->explainsComment(
                $variance,
                $recognizedSkus,
                count($rows),
                $coverage,
                $skuCoverage,
            ),
            'values' => array_slice($rows, 0, self::MAX_GROUPS),
            // Полный перечень значений нужен графику: из пятнадцати показанных доли и итог не сходились бы
            // с рейтингом в ответе (27 значений, ещё 12 за пределами списка). В результат инструмента не попадает.
            'all_values' => $rows,
        ];
    }

    /**
     * @param  array{eta_squared: float, omega_squared: float, groups: int, observations: int}|null  $variance
     */
    private function explainsComment(
        ?array $variance,
        int $recognizedSkus,
        int $valuesCount,
        ?float $coverage,
        ?float $skuCoverage,
    ): string {
        if ($valuesCount === 0) {
            return 'Признак не найден ни в одном наименовании этого среза — по нему сказать нечего.';
        }

        if ($valuesCount < 2) {
            return 'У всех распознанных товаров признак принимает одно значение — сравнивать нечего.';
        }

        if ($recognizedSkus < self::MIN_SKUS_FOR_CONCLUSION) {
            return sprintf(
                'Признак распознан лишь у %d товаров при минимуме %d — этого мало для вывода о связи.',
                $recognizedSkus,
                self::MIN_SKUS_FOR_CONCLUSION,
            );
        }

        // Покрытие названо числом намеренно: «мало данных» модель
        // пересказывает как «данных нет», а «распознано 34% при минимуме
        // 60%» пересказать нечем, кроме как этими же числами.
        if ($coverage === null || $skuCoverage === null
            || $coverage < self::MIN_COVERAGE_PERCENT || $skuCoverage < self::MIN_COVERAGE_PERCENT) {
            return sprintf(
                'Признак распознан у %s%% товаров среза, дающих %s%% показателя, при необходимых %s%% '
                .'по обеим долям — по такому покрытию величина несопоставима с остальными признаками, '
                .'и в рейтинг она не идёт. Вывод по этому признаку можно делать только о распознанной '
                .'части, а не о группе целиком.',
                $skuCoverage ?? 0,
                $coverage ?? 0,
                self::MIN_COVERAGE_PERCENT,
            );
        }

        if ($variance === null) {
            return 'Разброс продаж между товарами отсутствует — оценить связь невозможно.';
        }

        return sprintf(
            'Разбиение по этому признаку объясняет %s%% разброса продаж между товарами '
            .'(%d значений, %d товаров).',
            $variance['omega_squared'],
            $variance['groups'],
            $variance['observations'],
        );
    }

    /**
     * Итоговая формулировка. Собирается по посчитанным величинам,
     * а не пишется моделью: вывод «покупатель смотрит на объём» обязан
     * следовать из чисел, лежащих рядом в том же ответе.
     *
     * @param  list<array<string, mixed>>  $ranked
     * @param  list<array<string, mixed>>  $analyzed
     */
    /**
     * Лучшие значения признака — прямо в выводе, с числами.
     *
     * Вопрос «какие бренды продаются лучше» спрашивает не силу связи,
     * а перечень: марку и её выручку. Перечень в ответе инструмента был
     * (поле values), но лежал в стороне от вывода, и живая модель взяла
     * число из другого места того же ответа — выручку товара «Торт
     * бисквитный „Сладкий Мир"» (8 528 231,58 ₽) вместо выручки марки
     * «Сладкий Мир» (10 254 089,57 ₽). Число настоящее, из этого же
     * ответа, рубеж происхождения его пропускает — и оно отвечает
     * на другой вопрос.
     *
     * Правит это не указание, а состав вывода: когда нужные числа стоят
     * во фразе, которую модель пересказывает, брать чужие ей незачем.
     *
     * @param  array<string, mixed>  $attribute
     */
    private function leadingValues(array $attribute, string $measure): string
    {
        $values = array_slice(is_array($attribute['values'] ?? null) ? $attribute['values'] : [], 0, 3);

        if ($values === []) {
            return '';
        }

        $unit = ' '.$this->schema->measure(AnalyticsSchema::TABLE_SALES, $measure)['unit'];

        $parts = array_map(
            static fn (array $row): string => sprintf(
                '«%s» — %s%s (%s%% отбора, позиций: %d)',
                (string) ($row['value'] ?? '?'),
                number_format((float) ($row['total'] ?? 0), 2, ',', ' '),
                $unit,
                $row['share_percent'] ?? '—',
                (int) ($row['skus'] ?? 0),
            ),
            $values,
        );

        return sprintf(
            ' Наибольшие значения по признаку «%s»: %s. Эти числа и называй, когда спрашивают, '
                .'какие значения признака продаются лучше.',
            (string) ($attribute['label'] ?? ''),
            implode('; ', $parts),
        );
    }

    private function conclusion(array $ranked, array $analyzed, int $products, string $measure, ?float $gap): string
    {
        $what = $measure === 'revenue' ? 'выручки' : 'продаж в штуках';

        if ($ranked === []) {
            return sprintf(
                'Ни один признак не удалось измерить: в срезе %d товаров, и распознанных значений '
                .'не хватает для сравнения. Сообщи об этом прямо, не заменяя вывод рассуждением. '
                .'Причины по каждому признаку: %s',
                $products,
                $this->reasons($analyzed),
            );
        }

        $first = $ranked[0];
        $tail = array_slice($ranked, 1, 3);

        $others = implode(', ', array_map(
            static fn (array $item): string => sprintf('%s — %s%%', mb_strtolower($item['label']), $item['explains_percent']),
            $tail,
        ));

        // Один измеренный признак рейтингом не является: сказать, что он
        // важнее остальных, не с чем — остальные не измерены. Разница
        // существенная, потому что вопрос звучит именно как сравнение
        // («на вкус или на объём»), и первое место в списке из одного
        // элемента модель прочтёт как ответ на это сравнение.
        if (count($ranked) === 1) {
            $conclusion = sprintf(
                'Измерить удалось только признак «%s»: он объясняет %s%% различий %s между товарами '
                .'(покрытие %s%% показателя среза). Остальные признаки измерить не удалось, поэтому '
                .'сравнивать не с чем: говорить, что этот признак важнее прочих, нельзя. '
                .'Причины по остальным признакам: %s',
                $first['label'],
                $first['explains_percent'],
                $what,
                $first['coverage_percent'] ?? 0,
                $this->reasons($analyzed, (string) $first['attribute']),
            );

            return $this->withWeakLinkNote($conclusion, $first).$this->leadingValues($first, $measure);
        }

        // Порядок близких величин ничего не означает. Без этой ветки код
        // писал «сильнее всего связан объём» при 38% против 36% — и модель
        // законно превращала это в «покупатель смотрит на объём»,
        // хотя переставить их местами мог бы один товар в срезе.
        if ($gap !== null && $gap < self::MIN_RANKING_GAP_POINTS) {
            $second = $ranked[1];

            $conclusion = sprintf(
                'Признаки «%s» (%s%%) и «%s» (%s%%) объясняют различия %s между товарами примерно '
                .'одинаково: разрыв %s п.п. меньше необходимых %s п.п. и лежит в пределах точности '
                .'оценки. Ранжировать их нельзя — не пиши, что один важнее другого, «определяющий» '
                .'или «решающий». ВАЖНО: это результат измерения, а НЕ отсутствие данных: '
                .'товары разобраны, оба признака связаны с продажами сопоставимо.',
                $first['label'],
                $first['explains_percent'],
                $second['label'],
                $second['explains_percent'],
                $what,
                $gap,
                self::MIN_RANKING_GAP_POINTS,
            );

            if ($others !== '') {
                $conclusion .= ' Полный порядок величин: '.$others.'.';
            }

            return $this->withWeakLinkNote($conclusion, $first);
        }

        $conclusion = sprintf(
            'Сильнее всего с различиями %s между товарами связан признак «%s»: он объясняет %s%% '
            .'разброса (покрытие %s%% выручки среза), опережая следующий на %s п.п.',
            $what,
            $first['label'],
            $first['explains_percent'],
            $first['coverage_percent'] ?? 0,
            $gap,
        );

        if ($others !== '') {
            $conclusion .= ' Далее: '.$others.'.';
        }

        return $this->withWeakLinkNote($conclusion, $first);
    }

    /**
     * Причины, по которым признаки остались неизмеренными.
     *
     * Без них отказ выглядит сбоем: «измерить не удалось» читается как
     * поломка витрины, тогда как настоящая причина — разбор наименований
     * покрыл треть выручки, и это пользователю нужно знать дословно.
     *
     * @param  list<array<string, mixed>>  $analyzed
     */
    private function reasons(array $analyzed, ?string $exclude = null): string
    {
        $parts = [];

        foreach ($analyzed as $item) {
            if ($item['explains_percent'] !== null || $item['attribute'] === $exclude) {
                continue;
            }

            $parts[] = sprintf('«%s» — %s', $item['label'], $item['explains_comment']);
        }

        return $parts === [] ? 'нет.' : implode(' ', $parts);
    }

    /**
     * Оговорка о слабой связи — общая для всех веток вывода.
     *
     * @param  array<string, mixed>  $first
     */
    private function withWeakLinkNote(string $conclusion, array $first): string
    {
        if ((float) $first['explains_percent'] < 10.0) {
            // Слабейшая связь тоже занимает первое место в рейтинге —
            // и без этой оговорки «на первом месте объём» прозвучало бы
            // как найденная закономерность там, где её нет.
            $conclusion .= ' Величина мала: ни один из разобранных признаков не объясняет различий '
                .'сколько-нибудь заметно, и говорить о выраженном предпочтении нельзя. '
                // Без этой оговорки модель сворачивала измеренное «связи нет»
                // в «данные не найдены» — а это разные утверждения. Данные
                // получены, разобрано столько-то товаров; отсутствие связи
                // и есть ответ на вопрос, и подменять его отказом нельзя.
                .'ВАЖНО: это содержательный результат измерения, а НЕ отсутствие данных. '
                .'Сообщи пользователю именно это: товары разобраны, но разобранные признаки не объясняют, '
                .'почему один товар продаётся лучше другого. Это НЕ значит, что все значения признака берут '
                .'поровну: если суммы по значениям различаются, назови их. Не пиши «данных нет» и «ничего не найдено».';
        }

        return $conclusion;
    }

    /**
     * Частые слова в наименованиях — сырьё для гипотез модели.
     *
     * @param  list<array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private function frequentTokens(array $products): array
    {
        $skusByToken = [];
        $valueByToken = [];

        foreach ($products as $product) {
            $seen = [];

            foreach ($this->attributes->tokens((string) $product['product_name']) as $token) {
                if (isset($seen[$token])) {
                    continue;
                }

                $seen[$token] = true;
                $skusByToken[$token] = ($skusByToken[$token] ?? 0) + 1;
                $valueByToken[$token] = ($valueByToken[$token] ?? 0.0) + (float) $product['value'];
            }
        }

        arsort($valueByToken);

        $tokens = [];

        foreach (array_slice($valueByToken, 0, self::MAX_TOKENS, true) as $token => $value) {
            // Слово, встретившееся у одного товара, ничего не обобщает
            // и только удлиняет контекст.
            if (($skusByToken[$token] ?? 0) < 2) {
                continue;
            }

            $tokens[] = [
                'token' => $token,
                'skus' => $skusByToken[$token],
                'total' => Metrics::round($value, 2),
            ];
        }

        return $tokens;
    }

    /**
     * Из каких категорий складывается выборка и какую долю показателя даёт каждая.
     *
     * Слово из вопроса («сок») в справочнике бывает названием нескольких категорий, разведённых по упаковке.
     * Без этой разбивки ответ называл их списком и не говорил, сколько на какую приходится.
     *
     * @param  list<array<string, mixed>>  $products
     * @return list<array{category: string, skus: int, value: float, share_percent: float|null}>
     */
    private function categoryBreakdown(array $products): array
    {
        $byCategory = [];

        foreach ($products as $product) {
            $category = (string) $product['category'];
            $byCategory[$category]['skus'] = ($byCategory[$category]['skus'] ?? 0) + 1;
            $byCategory[$category]['value'] = ($byCategory[$category]['value'] ?? 0.0) + (float) $product['value'];
        }

        if (count($byCategory) < 2) {
            return [];
        }

        $total = array_sum(array_column($byCategory, 'value'));
        $rows = [];

        foreach ($byCategory as $category => $figures) {
            $rows[] = [
                'category' => (string) $category,
                'skus' => $figures['skus'],
                'value' => Metrics::round($figures['value'], 2),
                'share_percent' => Metrics::share($figures['value'], $total),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function selectionDescription(array $arguments): array
    {
        return [
            'query' => $this->stringOrNull($arguments['query'] ?? null),
            'category' => $this->stringOrNull($arguments['category'] ?? null),
            'warehouse' => $this->stringOrNull($arguments['warehouse'] ?? null),
            'warehouses' => $this->warehouseList($arguments) === [] ? null : implode(', ', $this->warehouseList($arguments)),
        ];
    }

    /**
     * Весь срез целиком: сколько в нём артикулов и какую долю показателя дают разобранные.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @param  list<AnalyticsFilter>  $filters
     * @return array{sku_total: int, total_value: float, analyzed_share_percent: float|null}|null
     */
    private function sliceTotals(array $period, array $filters, string $measure, float $analyzedValue): ?array
    {
        $row = $this->fetch(sprintf(
            'SELECT uniqExact(sku) AS sku_total, %s AS total_value FROM %s WHERE %s',
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, $measure),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, $filters),
        ))[0] ?? null;

        if ($row === null) {
            return null;
        }

        $total = $this->floatOrZero($row['total_value'] ?? null);

        return [
            'sku_total' => (int) $this->floatOrZero($row['sku_total'] ?? null),
            'total_value' => Metrics::round($total, 2),
            'analyzed_share_percent' => Metrics::share($analyzedValue, $total),
        ];
    }
}
