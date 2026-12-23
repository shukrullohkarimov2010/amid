<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Analytics\DataFreshnessProbe;
use Carbon\CarbonImmutable;

/**
 * Агент-аналитик: рекомендации и вопросы о рынке — в роли специалиста по теме вопроса.
 *
 * Один агент, три роли, и роль выбирается кодом по теме: маркетолог-аналитик (клиенты, акции, лояльность, трафик),
 * аналитик продаж (динамика, причины изменений, слабые места сети), категорийный менеджер (категории, ассортимент,
 * маржа, запас, цены). Роль задаёт, какие факты собираются из базы и как построен ответ; числа о сети в ответе по-прежнему
 * только из результатов инструментов, а общие сведения о рынке — только из интернета и только с источниками.
 *
 * Класс ничего не вычисляет и никуда не обращается: он узнаёт вопрос, составляет план сбора фактов, абзац для поиска в
 * интернете и тексты для модели. Абзац для поиска собирается из закрытого перечня тем и названий категорий — вопрос
 * пользователя в него не попадает ни целиком, ни частями, поэтому ни числа, ни названия магазинов, товаров и клиентов
 * наружу уйти не могут.
 */
final class AnalystAdvisor
{
    public const MARKETING = 'marketing';

    public const SALES = 'sales';

    public const CATEGORY = 'category';

    private const LABELS = [
        self::MARKETING => 'Маркетолог-аналитик',
        self::SALES => 'Аналитик продаж',
        self::CATEGORY => 'Категорийный менеджер',
    ];

    /** Слова, по которым роль узнаётся: чем больше совпадений, тем увереннее выбор. */
    private const ROLE_WORDS = [
        self::MARKETING => [
            'акци', 'промо', 'лояльн', 'клиент', 'покупател', 'реклам', 'привлеч', 'удержан', 'скидк', 'маркетинг', 'трафик',
            'бонус', 'рассылк', 'аудитор', 'повторн', 'программ лояльности', 'посещаем',
        ],
        self::CATEGORY => [
            'категори', 'ассортимент', 'полк', 'закуп', 'поставщик', 'ценообраз', 'наценк', 'маржинальн', 'матриц', 'sku',
            'abc', 'выкладк', 'мерчандайз', 'стм', 'собственн', 'оборачиваем', 'неликвид', 'запас', 'остатк', 'цен',
        ],
        self::SALES => [
            'продаж', 'выручк', 'динамик', 'причин', 'выросл', 'упал', 'просел', 'магазин', 'точк', 'сеть', 'сети', 'сетью',
        ],
    ];

    /** Тема внешнего поиска → слова вопроса. Порядок важен: первая совпавшая тема побеждает. */
    private const TOPIC_WORDS = [
        'loyalty' => ['лояльн', 'удержан', 'повторн', 'бонус', 'клиентск', 'возвращ'],
        'promo' => ['акци', 'промо', 'скидк', 'маркетинг', 'реклам'],
        'pricing' => ['ценообраз', 'наценк', 'цен', 'маржинальн'],
        'online' => ['онлайн', 'доставк', 'маркетплейс', 'e-grocery'],
        'private_label' => ['стм', 'собственн', 'private label'],
        'supply' => ['поставщик', 'закупк', 'логистик', 'оборачиваем', 'неликвид', 'запас'],
        'assortment' => ['ассортимент', 'категори', 'матриц', 'полк', 'выкладк', 'sku'],
        'traffic' => ['трафик', 'посещаем', 'средн', 'чек', 'конверси'],
        'competitors' => ['конкурент', 'рынк', 'доля рынка', 'отрасл'],
    ];

    /** Абзац темы для внешнего поиска. Цифр здесь нет вовсе: наружу уходит только слово и год. */
    private const TOPIC_TEXT = [
        'loyalty' => 'удержание покупателей, программы лояльности и повторные покупки',
        'promo' => 'эффективные акции, промо-механики и маркетинг в магазинах',
        'pricing' => 'ценообразование, наценка и маржинальность в розничных сетях',
        'online' => 'онлайн-доставка продуктов, электронная торговля и омниканальность',
        'private_label' => 'собственные торговые марки в продуктовом ритейле',
        'supply' => 'закупки, поставщики, оборачиваемость запасов и неликвид',
        'assortment' => 'управление ассортиментом и категориями, ассортиментная матрица и выкладка',
        'traffic' => 'трафик в магазинах и средний чек: что на них влияет',
        'competitors' => 'динамика рынка, конкуренция и доли форматов (дискаунтеры, супермаркеты, гипермаркеты)',
        'trends' => 'ключевые тренды и тенденции рынка',
        'growth' => 'факторы роста продаж розничных сетей и лучшие практики',
    ];

    public function __construct(
        private readonly SubjectResolver $subjects,
        private readonly DataFreshnessProbe $freshness,
    ) {}

    /**
     * Узнать вопрос, на который отвечает аналитик.
     *
     * Условие узости: просьба о рекомендации, совете, идее, стратегии либо о внешних сведениях (рынок, конкуренты,
     * тренды, интернет, источники). Вопрос о цифрах («какая выручка») аналитику не отдаётся — его считает планировщик.
     *
     * `webAsked` — о внешних сведениях спросили прямо (рынок, конкуренты, источники): такой вопрос не отбирается у аналитика
     * справочником пробелов в данных, ведь «данных о конкурентах в 1С нет» — не ответ на просьбу поискать в интернете.
     *
     * @return array{role: string, label: string, topic: string, wantsWeb: bool, webAsked: bool, needsData: bool, categories: list<string>}|null
     */
    public function detect(string $question): ?array
    {
        $q = mb_strtolower($question);

        // Вопрос о судьбе прошлых рекомендаций — отчёт, а не новый совет.
        if (preg_match('/прошл\p{L}*\s+рекомендац|что\s+стало\s+с\s+рекомендац|эффект\s+рекомендац|выполнен\p{L}*\s+рекомендац/u', $q) === 1) {
            return null;
        }

        $advice = preg_match(
            '/рекомендац|порекоменд|посоветуй|совет(?:ы|ов|уй)(?![\p{L}])|что\s+(?:мне\s+|нам\s+)?(?:с\s+\p{L}+\s+)?делать|(?:составь|дай|сделай|подготовь|предложи)\s+(?:\p{L}+\s+){0,2}план(?![\p{L}])|(?<![\p{L}])риск\p{L}*\s+для|как\s+(?:нам\s+|мне\s+|можно\s+)?(?:улучшить|увеличить|повысить|поднять|нарастить|снизить|сократить|оптимизировать|привлечь|удержать|вырастить|исправить|ускорить|стимулировать)'
            .'|что\s+(?:улучшить|изменить|предложишь|предложите|сделать|можно\s+сделать)|стоит\s+ли|имеет\s+ли\s+смысл|нужно\s+ли\s+нам|предложи|(?<![\p{L}])идеи|(?<![\p{L}])идей|стратеги|план\s+действий|как\s+быть|за\s+счёт\s+чего\s+(?:расти|вырасти|увеличить)/u',
            $q,
        ) === 1;

        $web = preg_match(
            '/интернет|(?<![\p{L}])ссылк|источник(?!\s+данных)|конкурент|на\s+рынке|по\s+рынку|(?<![\p{L}])рын(?:ок|к\p{L}*)|отрасл|ритейл|лучш\p{L}*\s+практик|бенчмарк|исследовани|новост|как\s+делают|в\s+других\s+сетях|у\s+других\s+сетей|за\s+рубеж|тренд\p{L}*\s+(?:рынк|ритейл|отрасл|потребител|в\s+мире|в\s+росси)/u',
            $q,
        ) === 1;

        if (! $advice && ! $web) {
            return null;
        }

        // Чистый вопрос о рынке без «у нас» не требует данных базы — иначе рынок подменялся бы выручкой магазина.
        $aboutOurs = preg_match('/(?<![\p{L}])(?:наш\p{L}*|у\s+нас|мы|нам|мне|моей|моего|магазин\p{L}*\s+сети|сети)(?![\p{L}])/u', $q) === 1;
        $needsData = $advice || $aboutOurs;
        $role = $this->roleFor($q);

        return [
            'role' => $role,
            'label' => self::LABELS[$role],
            'topic' => $this->topicFor($q, $role),
            // Совет «с учётом рынка» ищется в интернете по умолчанию; чистый вопрос о рынке — обязательно.
            'wantsWeb' => $web || $advice,
            'webAsked' => $web,
            'needsData' => $needsData,
            'categories' => $this->subjects->categoriesNamed($q),
        ];
    }

    /** Слово встречается в тексте с начала слова: «цен» находит «цены», но не «центральный». */
    private function mentions(string $q, string $word): bool
    {
        return preg_match('/(?<![\p{L}\d])'.preg_quote($word, '/').'/u', $q) === 1;
    }

    private function roleFor(string $q): string
    {
        $best = self::SALES;
        $bestScore = 0;

        foreach (self::ROLE_WORDS as $role => $words) {
            $score = 0;

            foreach ($words as $word) {
                if ($this->mentions($q, $word)) {
                    $score++;
                }
            }

            // Продажи — роль по умолчанию: при равенстве выигрывает та, что названа первой в перечне ролей выше.
            if ($score > $bestScore || ($score === $bestScore && $role === self::SALES && $bestScore === 0)) {
                $best = $role;
                $bestScore = $score;
            }
        }

        return $best;
    }

    private function topicFor(string $q, string $role): string
    {
        foreach (self::TOPIC_WORDS as $topic => $words) {
            foreach ($words as $word) {
                if ($this->mentions($q, $word)) {
                    return $topic;
                }
            }
        }

        if (preg_match('/тренд|тенденц|будущ/u', $q) === 1) {
            return 'trends';
        }

        return match ($role) {
            self::MARKETING => 'promo',
            self::CATEGORY => 'assortment',
            default => 'growth',
        };
    }

    /**
     * Факты из базы, которые собирает роль.
     *
     * Окна считаются от последней загруженной даты, а не от сегодняшней: витрина отстаёт от календаря, и окно, упирающееся
     * в сегодня, недобирает конец периода. Последний месяц неполон — инструменты сами называют это в ответе.
     *
     * @param  array{role: string}  $brief
     * @param  list<QueryPlan>  $plannerPlans  планы, которые планировщик составил по самому вопросу
     * @param  string  $question  текст вопроса: по его темам добавляются факты сверх роли
     * @return list<QueryPlan>
     */
    public function plans(array $brief, array $plannerPlans = [], string $question = ''): array
    {
        $last = substr((string) ($this->freshness->probe()['sales_last_date'] ?? ''), 0, 10);

        if ($last === '') {
            return $plannerPlans;
        }

        $end = new CarbonImmutable($last);
        $window = ['period_start' => $end->subDays(89)->format('Y-m-d'), 'period_end' => $last];
        $monthStart = $end->startOfMonth();
        $days = (int) $end->format('j');
        $previousStart = $monthStart->subMonth()->startOfMonth();

        $own = match ($brief['role']) {
            self::MARKETING => [
                new QueryPlan(
                    tool: 'run_pivot_query',
                    arguments: ['measures' => ['revenue', 'orders_count', 'average_check', 'days_count'], 'dimensions' => ['weekday'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 7] + $window,
                    stage: 'Смотрю, как продажи и чеки распределены по дням недели',
                    rationale: 'аналитик: профиль недели — когда покупают и какой чек',
                    focus: 'Это профиль по дням недели за последние 90 дней. В строках разное число дней — сравнивай день с днём по средним, а не по итогам.',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'customer_retention',
                    arguments: ['action' => 'overview', 'period' => 'last_12_months'],
                    stage: 'Смотрю клиентов заказов: возвраты и отток',
                    rationale: 'аналитик: удержание клиентов считается по заказам',
                    focus: 'Это клиенты ЗАКАЗОВ; в розничном чеке покупателя нет. Назови, что данные о заказах могут отставать от продаж.',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'run_pivot_query',
                    arguments: ['measures' => ['revenue', 'margin_percent'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 30] + $window,
                    stage: 'Смотрю, какие категории приносят выручку',
                    rationale: 'аналитик: вклад категорий — на что опереть акции',
                    periodIsDeliberate: true,
                ),
            ],
            self::CATEGORY => [
                new QueryPlan(
                    tool: 'run_pivot_query',
                    arguments: ['measures' => ['revenue', 'margin', 'margin_percent'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 30] + $window,
                    stage: 'Смотрю структуру категорий: выручка и маржа',
                    rationale: 'категорийный менеджер: вклад и рентабельность категорий',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'abc_xyz_analysis',
                    arguments: ['dimension' => 'product_name', 'measure' => 'revenue', 'include_xyz' => true] + $window,
                    stage: 'Считаю вклад позиций и стабильность спроса',
                    rationale: 'категорийный менеджер: ABC/XYZ — что держать на полке',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'inventory_analytics',
                    arguments: ['action' => 'dead_stock', 'include_warehouses' => false] + $window,
                    stage: 'Считаю замороженные в запасе деньги',
                    rationale: 'категорийный менеджер: неликвид — деньги, которые не работают',
                    periodIsDeliberate: true,
                ),
            ],
            default => [
                new QueryPlan(
                    tool: 'run_pivot_query',
                    arguments: ['measures' => ['revenue', 'margin_percent', 'orders_count', 'average_check'], 'dimensions' => ['month'], 'order_by' => 'month', 'order_direction' => 'asc', 'limit' => 12, 'period_start' => $end->subMonths(3)->startOfMonth()->format('Y-m-d'), 'period_end' => $last],
                    stage: 'Смотрю динамику по месяцам',
                    rationale: 'аналитик продаж: динамика выручки, маржи и чека',
                    focus: 'Последний месяц загружен не целиком — не называй его падением продаж.',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'explain_change',
                    arguments: [
                        'measure' => 'revenue', 'dimension' => 'category',
                        'period_start' => $monthStart->format('Y-m-d'), 'period_end' => $last,
                        'baseline_start' => $previousStart->format('Y-m-d'),
                        'baseline_end' => $previousStart->addDays($days - 1)->format('Y-m-d'),
                    ],
                    stage: 'Раскладываю изменение выручки по категориям',
                    rationale: 'аналитик продаж: что изменило выручку — равные по длине отрезки двух месяцев',
                    periodIsDeliberate: true,
                ),
                new QueryPlan(
                    tool: 'analyze_underperformance',
                    arguments: ['limit' => 10] + $window,
                    stage: 'Ищу, где именно недобираем',
                    rationale: 'аналитик продаж: слабые места — пары товар — магазин',
                    periodIsDeliberate: true,
                ),
            ],
        };

        // Тема вопроса добавляет свои факты поверх роли: «какие дни слабые» без профиля недели отвечалось «разбивки по дням нет».
        $own = [...$this->topicalPlans($question, $window), ...$own];

        // Планы планировщика идут первыми — они отвечают на сам вопрос; роль добавляет недостающее.
        $plans = $plannerPlans;
        $tools = array_map(static fn (QueryPlan $plan): string => $plan->tool.'|'.json_encode($plan->arguments['dimensions'] ?? []), $plans);

        foreach ($own as $plan) {
            $key = $plan->tool.'|'.json_encode($plan->arguments['dimensions'] ?? []);

            if (! in_array($key, $tools, true) && ! in_array($plan->tool, array_map(static fn (QueryPlan $p): string => $p->tool, $plannerPlans), true)) {
                $plans[] = $plan;
                $tools[] = $key;
            }
        }

        return array_slice($plans, 0, 6);
    }

    /**
     * Факты, которые просит сама тема вопроса, какую бы роль ни выбрал код.
     *
     * @param  array{period_start: string, period_end: string}  $window
     * @return list<QueryPlan>
     */
    private function topicalPlans(string $question, array $window): array
    {
        $q = mb_strtolower($question);
        $plans = [];

        if (preg_match('/дн(?:и|ей|ям|ях)\s+недел|день\s+недел|будн|выходн|по\s+дням/u', $q) === 1) {
            $plans[] = new QueryPlan(
                tool: 'run_pivot_query',
                arguments: ['measures' => ['revenue', 'orders_count', 'average_check', 'days_count'], 'dimensions' => ['weekday'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 7] + $window,
                stage: 'Смотрю профиль по дням недели',
                rationale: 'в вопросе названы дни недели',
                focus: 'Это профиль по дням недели за последние 90 дней. В строках разное число дней — сравнивай день с днём по средним, а не по итогам.',
                periodIsDeliberate: true,
            );
        }

        if (preg_match('/клиент|покупател|лояльн|удержан|повторн/u', $q) === 1) {
            $plans[] = new QueryPlan(
                tool: 'customer_retention',
                arguments: ['action' => 'overview', 'period' => 'last_12_months'],
                stage: 'Смотрю клиентов заказов: возвраты и отток',
                rationale: 'в вопросе названы клиенты',
                focus: 'Это клиенты ЗАКАЗОВ; в розничном чеке покупателя нет.',
                periodIsDeliberate: true,
            );
        }

        if (preg_match('/категори|ассортимент|наценк|марж/u', $q) === 1) {
            $plans[] = new QueryPlan(
                tool: 'run_pivot_query',
                arguments: ['measures' => ['revenue', 'margin', 'margin_percent'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 30] + $window,
                stage: 'Смотрю структуру категорий: выручка и маржа',
                rationale: 'в вопросе названы категории или маржа',
                periodIsDeliberate: true,
            );
        }

        return $plans;
    }

    /**
     * Абзац для внешнего поиска — только тема розничного рынка и, если названы, общие названия категорий.
     *
     * Вопроса пользователя здесь нет: его слова не копируются. Цифр нет, кроме года.
     *
     * @param  array{topic: string, categories: list<string>}  $brief
     */
    public function webBrief(array $brief): string
    {
        $text = self::TOPIC_TEXT[$brief['topic']] ?? self::TOPIC_TEXT['growth'];
        $categories = $brief['categories'] === []
            ? ''
            : ' Особое внимание — категориям: '.implode(', ', array_slice($brief['categories'], 0, 3)).'.';

        return sprintf(
            'Российский продуктовый ритейл (гипермаркеты, супермаркеты, магазины у дома): %s.%s '
            .'Найди два-три свежих авторитетных источника за %d год: отраслевые исследования, аналитику, новости торговых сетей. '
            .'Дай три-четыре коротких вывода с цифрами рынка, у каждого укажи источник. '
            .'Не давай рекомендаций для конкретной компании. Отвечай по-русски.',
            $text,
            $categories,
            now()->year,
        );
    }

    /**
     * Инструкция роли: как строить ответ и что запрещено.
     *
     * @param  array{label: string, role: string}  $brief
     */
    public function systemPrompt(array $brief, bool $hasWeb, bool $webWanted): string
    {
        $focus = match ($brief['role']) {
            self::MARKETING => 'Смотри на клиентов, трафик, средний чек, дни недели, акции и лояльность. Предлагай механики, которые опираются на найденные в данных закономерности.',
            self::CATEGORY => 'Смотри на структуру категорий, маржу, группы ABC/XYZ, неликвид, ассортиментные и ценовые решения. Предлагай, что расширить, сократить или пересмотреть.',
            default => 'Смотри на динамику, причины изменений, слабые места сети. Предлагай шаги, которые закрывают найденный недобор.',
        };

        return implode("\n", [
            "Ты — {$brief['label']} розничной сети. Отвечай как опытный специалист: выводы, причины, конкретные шаги. {$focus}",
            'ПРАВИЛА (нарушение делает ответ недействительным):',
            '1. Любое число о вашей сети, магазинах, категориях, товарах, клиентах — только из блока «ДАННЫЕ ИЗ БАЗЫ», дословно, как оно там записано. Своих вычислений (разности, доли, проценты, прогнозы, целевые значения) не делай.',
            '2. Названия магазинов, товаров, категорий — как в данных, без искажений.',
            $hasWeb
                ? '3. Сведения о рынке — только из блока «ИНТЕРНЕТ», каждое с пометкой «по данным <источник>». Числа рынка не сравнивай с числами сети и не смешивай в одной фразе.'
                : ($webWanted
                    ? '3. Сведений из интернета у тебя нет: о рынке, конкурентах и трендах ничего не утверждай, прямо скажи, что внешних данных нет.'
                    : '3. О рынке и конкурентах ничего не утверждай: внешних данных у тебя нет.'),
            '4. Не выдумывай числа, названия и источники. Чего нет в данных — так и скажи в разделе «Чего не хватает».',
            '5. Структура: «Что видно в данных» → «Что это значит» → «Рекомендации» (три-пять пунктов; у каждого: что сделать, на чём основано — база или интернет, как проверить эффект) → '.($hasWeb ? '«Что говорит рынок» (кратко, с источниками) → ' : '').'«Чего не хватает».',
            '6. Рекомендации — действия, а не лозунги. Не обещай конкретный рост в процентах или рублях. Не более трёхсот пятидесяти слов. Пиши по-русски.',
        ]);
    }

    /**
     * Сообщения для модели: вопрос, факты из базы, сведения из интернета.
     *
     * @param  array{label: string, role: string}  $brief
     * @param  list<string>  $dataBlocks  результаты инструментов в сжатом виде, по одному блоку на вызов
     * @return list<array{role: string, content: string}>
     */
    public function messages(array $brief, string $question, array $dataBlocks, ?string $webText, bool $webWanted): array
    {
        $parts = ['ВОПРОС ПОЛЬЗОВАТЕЛЯ:', $question, ''];

        if ($dataBlocks !== []) {
            $parts[] = 'ДАННЫЕ ИЗ БАЗЫ (единственный источник чисел о сети):';
            array_push($parts, ...$dataBlocks);
        } else {
            $parts[] = 'ДАННЫЕ ИЗ БАЗЫ: по этому вопросу не запрашивались.';
        }

        if ($webText !== null) {
            $parts[] = '';
            $parts[] = 'ИНТЕРНЕТ (общие сведения о рынке, не про вашу сеть; ссылки приложение добавит само):';
            $parts[] = $webText;
        }

        return [
            ['role' => 'system', 'content' => $this->systemPrompt($brief, $webText !== null, $webWanted)],
            ['role' => 'user', 'content' => implode("\n", $parts)],
        ];
    }

    /**
     * Нижняя часть ответа, которую дописывает приложение, а не модель: источники и пояснение про интернет.
     *
     * @param  array{sources: list<array{title: string, url: string}>, queries: list<string>}|null  $web
     */
    public function footer(?array $web, bool $webWanted, bool $webCapable, bool $webOffered = true): string
    {
        if ($web !== null) {
            $lines = ["\n\n**Источники из интернета**"];

            foreach (array_slice($web['sources'], 0, 5) as $index => $source) {
                $lines[] = sprintf('%d. [%s](%s)', $index + 1, str_replace(['[', ']'], '', $source['title']), $source['url']);
            }

            if ($web['queries'] !== []) {
                $lines[] = '';
                $lines[] = '_Поиск шёл по общим запросам, без данных вашей сети: '.implode('; ', array_map(static fn (string $q): string => '«'.$q.'»', array_slice($web['queries'], 0, 3))).'._';
            }

            return implode("\n", $lines);
        }

        if (! $webWanted) {
            return '';
        }

        if ($webCapable) {
            return "\n\n_Поиск в интернете не удался — выводы выше основаны только на данных вашей базы._";
        }

        // Совет «выберите модель» уместен, лишь когда такая модель есть в списке чата.
        return $webOffered
            ? "\n\n_Внешние источники из интернета доступны только в облачных моделях OpenAI: выберите такую модель в шапке чата, чтобы добавить сведения о рынке._"
            : "\n\n_Поиск в интернете отключён — выводы выше основаны только на данных вашей базы._";
    }
}
