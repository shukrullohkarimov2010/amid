<?php

/**
 * Словарь понимания вопросов: английский.
 *
 * Данные, а не логика. Английская фраза переводится в слова, которые знает разбор (`lang/ru/lexicon.php` и планировщик):
 * «revenue by stores last month» → «выручка по магазинам за прошлый месяц». Перевод молчит (`silent`): это не исправление
 * опечатки. Названия товаров, магазинов и категорий не переводятся — они остаются такими, как в данных.
 *
 * Лексикон написан без носителя и без полного покрытия: что не узнано, остаётся как есть и уходит в обычный разбор.
 */
/*
 * Периоды и сравнение по таблице: единица времени × (последняя | прошлая | эта) и «N единиц»; база сравнения — предыдущий
 * период. Русская база — слова, которые уже знает `PeriodResolver`.
 */
$periodUnits = [
    ['en' => 'week', 'plural' => 'недель', 'instrumental' => 'прошлой неделей', 'current' => 'за эту неделю'],
    ['en' => 'month', 'plural' => 'месяцев', 'instrumental' => 'прошлым месяцем', 'current' => 'за этот месяц'],
    ['en' => 'quarter', 'plural' => null, 'instrumental' => 'прошлым кварталом', 'current' => 'за этот квартал'],
    ['en' => 'year', 'plural' => 'лет', 'instrumental' => 'прошлым годом', 'current' => 'за этот год'],
];
$connector = '(?:compared\s+(?:to|with)|in\s+comparison\s+(?:to|with)|relative\s+to|versus|vs\.?|against|than|with)';

$comparisonRules = [];
$relativeCountRules = [];

foreach ($periodUnits as $unit) {
    $comparisonRules[] = ['pattern' => '(?<![\p{L}\d])'.$connector.'\s+(?:the\s+)?(?:(?:previous|prior|preceding|last|past)\s+'.$unit['en'].'|'.$unit['en'].'\s+(?:before|prior))(?![\p{L}])', 'to' => 'в сравнении с '.$unit['instrumental'], 'silent' => true];

    if ($unit['plural'] !== null) {
        $relativeCountRules[] = ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+|over\s+|during\s+)?(?:the\s+)?(?:last|past)\s+(\d{1,3})\s+'.$unit['en'].'s(?![\p{L}])', 'to' => 'за последние $1 '.$unit['plural'], 'silent' => true];
    }
}

// База сравнения — предыдущий период той же длины: «the previous 7», «the previous 7 days», «the prior period».
array_unshift($comparisonRules, ['pattern' => '(?<![\p{L}\d])'.$connector.'\s+(?:the\s+)?(?:(?:previous|prior|preceding)\s+(?:\d{1,3}(?:\s+(?:days?|weeks?|months?))?|days?|period)|period\s+(?:before|prior))(?![\p{L}\d])', 'to' => 'в сравнении с предыдущим периодом', 'silent' => true]);
$comparisonRules[] = ['pattern' => '(?<![\p{L}\d])'.$connector.'\s+(?:the\s+)?same\s+(?:period|month|week|day|quarter)\s+(?:last|a|of\s+last)\s+year(?![\p{L}])', 'to' => 'в сравнении с тем же периодом прошлого года', 'silent' => true];

return [

    'phrases' => [
        // Приветствие в начале вопроса не называет товар: «hello, revenue for yesterday» — вопрос про выручку. Одно «hello» остаётся
        // приветствием (разговорный слой) — за ним должен идти текст.
        ['pattern' => '^\s*(?:hi|hello|hey|greetings|good\s+(?:morning|afternoon|evening))(?![\p{L}])[\s,.!;:\-—]*+(?=[\p{L}\d])', 'to' => '', 'silent' => true],

        // Сравнение с прошлым периодом — раньше самих периодов: «compared to last month» → «в сравнении с прошлым месяцем».
        ...$comparisonRules,

        // Показатели: «по <показатель>» раньше самого показателя.
        ['pattern' => '(?<![\p{L}\d])(?:by|per|in terms of)\s+(?:revenue|sales|turnover)(?![\p{L}])', 'to' => 'по выручке', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|in terms of)\s+(?:gross\s+)?(?:margin|profit)(?![\p{L}])', 'to' => 'по марже', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|in terms of)\s+(?:quantity|units|volume)(?![\p{L}])', 'to' => 'по количеству', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|in terms of)\s+average\s+(?:check|ticket|receipt|basket|bill)(?![\p{L}])', 'to' => 'по среднему чеку', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])net\s+profit(?![\p{L}])', 'to' => 'чистая прибыль', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])net\s+revenue(?![\p{L}])', 'to' => 'чистая выручка', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])average\s+(?:check|ticket|receipt|basket|bill)(?![\p{L}])', 'to' => 'средний чек', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:number|count|amount|quantity)\s+of\s+(?:checks|receipts|tickets|transactions|orders)|(?:how\s+many|сколько)\s+(?:checks|receipts|tickets|transactions)(?:\s+(?:were|are)\s+there)?)(?![\p{L}])', 'to' => 'количество чеков', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:revenue|sales|turnover)(?![\p{L}])', 'to' => 'выручка', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:gross\s+)?margin(?![\p{L}])', 'to' => 'маржа', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])profit(?![\p{L}])', 'to' => 'прибыль', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:quantity|units(?:\s+sold)?|pieces)(?![\p{L}])', 'to' => 'количество', 'silent' => true],

        // Разрезы.
        ['pattern' => '(?<![\p{L}\d])(?:by|per|across|for each|broken down by|split by)\s+(?:stores?|shops?|branch(?:es)?|outlets?)(?![\p{L}])', 'to' => 'по магазинам', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|across|for each|broken down by|split by)\s+categor(?:y|ies)(?![\p{L}])', 'to' => 'по категориям', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|across|for each|broken down by|split by)\s+(?:products?|items?|goods|skus?)(?![\p{L}])', 'to' => 'по товарам', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|for each)\s+day(?![\p{L}])|(?<![\p{L}\d])daily(?![\p{L}])', 'to' => 'по дням', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|for each)\s+week(?![\p{L}])|(?<![\p{L}\d])weekly(?![\p{L}])', 'to' => 'по неделям', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|for each)\s+month(?![\p{L}])|(?<![\p{L}\d])monthly(?![\p{L}])', 'to' => 'по месяцам', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:by|per|for each)\s+year(?![\p{L}])|(?<![\p{L}\d])yearly(?![\p{L}])', 'to' => 'по годам', 'silent' => true],

        // Рейтинг, число строк, сравнение, исключение.
        ['pattern' => '(?<![\p{L}\d])top[\s\-]*(\d{1,3})(?![\p{L}\d])', 'to' => 'топ $1', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:the\s+)?(?:best[\s\-]selling|best)(?![\p{L}])', 'to' => 'лучшие', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:the\s+)?worst(?![\p{L}])', 'to' => 'худшие', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])compar(?:e|ed|ing|ison)\s+(?:to|with)(?![\p{L}])', 'to' => 'в сравнении с', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])compar(?:e|ison)(?![\p{L}])', 'to' => 'сравни', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:vs\.?|versus|against)(?![\p{L}])', 'to' => 'против', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:excluding|except|without)(?![\p{L}])', 'to' => 'без', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])and(?![\p{L}])', 'to' => 'и', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])why(?![\p{L}])', 'to' => 'почему', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])previous\s+period(?![\p{L}])', 'to' => 'предыдущий период', 'silent' => true],

        // Объекты. Один магазин — «магазин», а не «магазины»: «store 3», «shop #3», «branch no. 3» называют номер, и во
        // множественном числе он читался разрезом по всем магазинам, а условие молча пропадало.
        ['pattern' => '(?<![\p{L}\d])(?:store|shop|branch|outlet)\s*(?:no\.?|number|num\.?|#|№)?\s*(\d{1,3})(?![\p{L}\d])', 'to' => 'магазин $1', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:store|shop|branch|outlet)(?![\p{L}])', 'to' => 'магазин', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:stores?|shops?|branch(?:es)?|outlets?)(?![\p{L}])', 'to' => 'магазины', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])categor(?:y|ies)(?![\p{L}])', 'to' => 'категории', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:products?|items|goods)(?![\p{L}])', 'to' => 'товары', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])warehouses?(?![\p{L}])', 'to' => 'склады', 'silent' => true],

        // Группы товаров обычными словами («dairy», «vegetables»): это не названия товаров, а те же группы, что в русском вопросе
        // («молочка», «овощи»), и разбор находит их по `ProductGroups`. Без перевода «without dairy» не называло ничего, и условие терялось.
        ['pattern' => '(?<![\p{L}\d])dairy(?:\s+products?)?(?![\p{L}])', 'to' => 'молочка', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:soft\s+drinks|drinks|beverages)(?![\p{L}])', 'to' => 'напитки', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])vegetables?(?![\p{L}])', 'to' => 'овощи', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])fruits?(?![\p{L}])', 'to' => 'фрукты', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])juices?(?![\p{L}])', 'to' => 'соки', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])bread(?![\p{L}])', 'to' => 'хлеб', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])eggs?(?![\p{L}])', 'to' => 'яйца', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:stock|inventory|remaining(?:\s+stock)?|balances?)(?![\p{L}])', 'to' => 'остатки', 'silent' => true],

        // Вид ответа.
        ['pattern' => '(?<![\p{L}\d])(?:as\s+)?(?:a\s+)?table(?![\p{L}])', 'to' => 'таблицей', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:as\s+)?(?:a\s+)?(?:chart|graph|plot|diagram)(?![\p{L}])', 'to' => 'графиком', 'silent' => true],

        // Сдвиг периода в продолжении: «the previous 7», «a week ago», «3 days earlier», «year over year».
        ['pattern' => '(?<![\p{L}\d])day\s+before\s+yesterday(?![\p{L}])', 'to' => 'позавчера', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:the\s+)?(?:previous|prior|preceding)\s+(\d{1,3})(?:\s+days?)?(?![\p{L}\d])', 'to' => 'предыдущие $1 дней', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:the\s+)?(?:previous|prior|preceding)\s+(\d{1,3})\s+weeks?(?![\p{L}])', 'to' => 'предыдущие $1 недель', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:the\s+)?(?:previous|prior|preceding)\s+(\d{1,3})\s+months?(?![\p{L}])', 'to' => 'предыдущие $1 месяцев', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(\d{1,3})\s+days?\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => '$1 дней назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(\d{1,3})\s+weeks?\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => '$1 недель назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(\d{1,3})\s+months?\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => '$1 месяцев назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(\d{1,3})\s+years?\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => '$1 лет назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:an?\s+|one\s+)?day\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => 'день назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:an?\s+|one\s+)?week\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => 'неделю назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:an?\s+|one\s+)?month\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => 'месяц назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:an?\s+|one\s+)?year\s+(?:ago|earlier|before)(?![\p{L}])', 'to' => 'год назад', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:year[\s\-]over[\s\-]year|yoy)(?![\p{L}])', 'to' => 'год к году', 'silent' => true],

        // Периоды: относительные. «Last 2 weeks / 3 months / 1 year» — по таблице выше.
        ...$relativeCountRules,
        ['pattern' => '(?<![\p{L}\d])(?:year[\s\-]to[\s\-]date|ytd)(?![\p{L}])', 'to' => 'за этот год', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:month[\s\-]to[\s\-]date|mtd)(?![\p{L}])', 'to' => 'за этот месяц', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:in\s+|for\s+|during\s+|of\s+)?(?:the\s+)?year\s+((?:19|20)\d{2})(?![\p{L}\d])', 'to' => 'за $1 год', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:in|for|during)\s+((?:19|20)\d{2})(?![\p{L}\d])', 'to' => 'за $1 год', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:this|current)\s+quarter(?![\p{L}])', 'to' => 'за этот квартал', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+|over\s+)?(?:the\s+)?(?:last|past)\s+(\d{1,3})\s+days(?![\p{L}])', 'to' => 'за последние $1 дней', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:last|previous|past)\s+week(?![\p{L}])', 'to' => 'за прошлую неделю', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:last|previous|past)\s+month(?![\p{L}])', 'to' => 'за прошлый месяц', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:last|previous|past)\s+quarter(?![\p{L}])', 'to' => 'за прошлый квартал', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:last|previous|past)\s+year(?![\p{L}])', 'to' => 'за прошлый год', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:this|current)\s+week(?![\p{L}])', 'to' => 'за эту неделю', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:this|current)\s+month(?![\p{L}])', 'to' => 'за этот месяц', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+|in\s+)?(?:the\s+)?(?:this|current)\s+year(?![\p{L}])', 'to' => 'за этот год', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+)?(?:the\s+)?day\s+before\s+yesterday(?![\p{L}])', 'to' => 'за позавчера', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+)?yesterday(?![\p{L}])', 'to' => 'за вчера', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:for\s+)?today(?![\p{L}])', 'to' => 'за сегодня', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])quarter(?![\p{L}])', 'to' => 'квартал', 'silent' => true],

        // Периоды: месяцы («in October», «October 2025»). «May» без предлога — модальный глагол, а не месяц.
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?january(?![\p{L}])', 'to' => 'за январь', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?february(?![\p{L}])', 'to' => 'за февраль', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?march(?![\p{L}])', 'to' => 'за март', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?april(?![\p{L}])', 'to' => 'за апрель', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:in|for|during|of)\s+may(?![\p{L}])', 'to' => 'за май', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])may(?=\s+(?:19|20)\d{2})', 'to' => 'за май', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?june(?![\p{L}])', 'to' => 'за июнь', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?july(?![\p{L}])', 'to' => 'за июль', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?august(?![\p{L}])', 'to' => 'за август', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?september(?![\p{L}])', 'to' => 'за сентябрь', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?october(?![\p{L}])', 'to' => 'за октябрь', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?november(?![\p{L}])', 'to' => 'за ноябрь', 'silent' => true],
        ['pattern' => '(?<![\p{L}\d])(?:(?:in|for|during|of)\s+)?december(?![\p{L}])', 'to' => 'за декабрь', 'silent' => true],
    ],

    /*
     * Слова-показатели для исправления опечаток: у английского своих нет — слова переводятся правилами выше.
     */
    'measure_words' => [],

    'groups' => [
        // Служебные слова: названием товара не бывают.
        'service' => [
            'the', 'a', 'an', 'of', 'for', 'in', 'on', 'at', 'by', 'to', 'with', 'from', 'our', 'we', 'is', 'was', 'are', 'were',
            'did', 'do', 'does', 'me', 'us', 'you', 'i', 'my', 'it', 'this', 'that', 'what', 'whats', "what's", 'how', 'much', 'many',
            'total', 'overall', 'all', 'show', 'tell', 'give', 'get', 'list', 'display', 'see', 'find', 'can', 'could', 'would',
            'please', 'has', 'have', 'been', 'be', 'during', 'over', 'per', 'across', 'each', 'every', 'sold', 'sell', 'made', 'make',
        ],
        'presentation' => ['table', 'chart', 'graph', 'plot', 'diagram', 'histogram'],
        'detail' => ['detailed', 'details', 'detail', 'more'],
        'separately' => ['separately', 'individually'],
        'filler' => ['now', 'then', 'and', 'also', 'ok', 'okay', 'well', 'so', 'just', 'again', 'same'],
        'day_today' => ['today'],
        'day_yesterday' => ['yesterday'],
        'day_before_yesterday' => [],
        'followup_lead' => ['and now', 'what about', 'how about', 'and what about', 'and', 'now', 'then', 'same', 'the same', 'again'],
        'followup_rest' => ['rest', 'others', 'other', 'remaining'],
        'followup_vague' => ['differently', 'another way', 'in another way', 'otherwise'],
        'followup_ref_one' => ['it', 'this', 'that'],
        'followup_ref_many' => ['they', 'them', 'their', 'these', 'those', 'the same ones'],
        'followup_together' => ['together', 'combined', 'in total', 'altogether'],
        'followup_op_compare' => ['by how much', 'how much did', 'changed', 'change', 'grew', 'dropped', 'fell', 'increased', 'decreased', 'difference', 'compared to', 'compared with'],
        'followup_op_share' => ['share', 'what percent', 'what percentage', 'percent of', 'percentage of'],
        'followup_base_marker' => ['compared to', 'compared with', 'relative to', 'versus', 'vs'],
        'question_words' => ['how', 'what', 'which', 'who', 'where', 'when', 'why'],
        // Слова периода: остались в вопросе после перевода — значит, период назван так, как словарь не знает.
        'period_words' => ['day', 'days', 'week', 'weeks', 'weekend', 'fortnight', 'month', 'months', 'quarter', 'quarters', 'year', 'years', 'season', 'yesterday', 'today', 'tomorrow'],
        'smalltalk_greeting' => ['hi', 'hello', 'hey', 'good morning', 'good afternoon', 'good evening'],
        'smalltalk_thanks' => ['thanks', 'thank you', 'thanks a lot', 'thx', 'many thanks'],
        'smalltalk_who' => ['who are you', 'what are you', 'what can you do', 'what do you do', 'help', 'introduce yourself'],
        'smalltalk_ack' => ['okay', 'got it', 'understood', 'i see', 'sure', 'yes', 'right'],
    ],

    'concepts' => [
        'returns' => ['return*', 'refund*'],
    ],

    'modified_measures' => [
        [
            'pattern' => '(?<![\p{L}\d])(?:net|clean|adjusted)\s+(?<m>revenue|sales|turnover)(?![\p{L}])',
            'nearest' => 'revenue',
            'fact' => '«%s» is not defined in the data: there is no ready-made revenue measure with deductions, and I will not build one by subtracting from other tables without a definition.',
        ],
        [
            'pattern' => '(?<m>revenue|sales|turnover)\s+(?:net|after\s+(?:returns|discounts|tax))(?![\p{L}])',
            'nearest' => 'revenue',
            'fact' => '«%s» is not defined in the data: there is no ready-made revenue measure with deductions, and I will not build one by subtracting from other tables without a definition.',
        ],
    ],

    'real_words' => [],

    /*
     * Просьба выбрать язык ответа по-английски («answer in Tajik», «reply in Russian please», «switch to English»).
     */
    'language_choice' => [
        'verbs' => ['answer\w*', 'repl(?:y|ies)', 'respond\w*', 'write', 'speak', 'switch', 'talk', 'continue', 'use', 'go'],
        'prepositions' => ['in\s+(?:the\s+)?', 'to\s+(?:the\s+)?', 'using\s+(?:the\s+)?', 'with\s+(?:the\s+)?'],
        'fillers' => ['language', 'so', 'please', 'now', 'again', 'always', 'from\s+now\s+on', 'and'],
        'names' => [
            'auto' => ['(?:the\s+)?language\s+of\s+(?:my|the)\s+question', 'my\s+language'],
            'en' => ['english', 'eng'],
            'tg' => ['tajik', 'tajiki', 'tadjik', 'tajik\s+cyrillic'],
            'ru' => ['russian'],
        ],
    ],

    /*
     * Слова, по которым определяется язык вопроса (`LanguageDetector`): служебные слова, которых нет в других языках.
     */
    'language_markers' => [
        'en' => ['the', 'is', 'are', 'was', 'were', 'what', 'how', 'much', 'many', 'for', 'by', 'in', 'of', 'show', 'me', 'last', 'month', 'week', 'year', 'revenue', 'sales', 'stores', 'store', 'top', 'compare', 'yesterday', 'today', 'total', 'average', 'profit', 'margin', 'quantity', 'products', 'categories', 'stock', 'why', 'and', 'with', 'our', 'we', 'please', 'days', 'check', 'checks'],
    ],
];
