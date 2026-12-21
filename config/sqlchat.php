<?php

/**
 * Режим «ответ по SQL»: модель пишет запрос к логическим представлениям витрины (`App\Services\SqlChat\Catalog`).
 * Здесь — настройки безопасности и исполнения; смысл данных записан в самих представлениях.
 */
return [
    // Валюта данных витрины. Знак рубля в данных не используется: деньги в сомони.
    'currency' => 'сомони',

    // Максимальная сумма абсолютных ошибок за проверочные дни в процентах от факта.
    'forecast_max_wape' => (float) env('SQLCHAT_FORECAST_MAX_WAPE', 20),

    // Предел строк результата: больший LIMIT урезается до него, запрос без LIMIT получает его.
    'row_limit' => (int) env('SQLCHAT_ROW_LIMIT', 1000),

    // Принимать ли в запросе модели собственные блоки WITH name AS (SELECT …), … над представлениями каталога.
    'allow_with' => (bool) env('SQLCHAT_ALLOW_WITH', true),

    // Блоков WITH в одном запросе: не больше (составной вопрос — это несколько промежуточных таблиц).
    'max_ctes' => (int) env('SQLCHAT_MAX_CTES', 4),

    // Соединения между представлениями каталога (INNER/LEFT JOIN с условием): не больше стольких на один SELECT.
    'max_joins' => (int) env('SQLCHAT_MAX_JOINS', 3),

    // Подзапросов в одном запросе модели: не больше (кроме внешнего SELECT).
    'max_subqueries' => (int) env('SQLCHAT_MAX_SUBQUERIES', 6),

    // Предел длины запроса модели, символов, и сложности: вложенность скобок и число слов.
    'max_query_length' => 12000,
    'max_nesting' => 8,
    'max_tokens' => 4000,

    // База, в которой выполняется запрос модели. Она нарочно не содержит таблиц: неподписанное имя таблицы не может
    // попасть в сырую таблицу витрины, а определения представлений ссылаются на неё по полному имени.
    'query_database' => env('SQLCHAT_QUERY_DATABASE', 'default'),

    // Лимиты исполнения (ClickHouse): время, память, строки результата, строки правой части соединения.
    // Журнал пробелов: отказы, уточнения, исчерпанные исправления и пустые результаты — одна строка JSON на случай, с ротацией по размеру.
    'gaps' => [
        'enabled' => (bool) env('SQLCHAT_GAPS_LOG', true),
        'path' => storage_path('logs/sqlchat-gaps.jsonl'),
        'max_bytes' => 2 * 1024 * 1024,
        'keep' => 2,
    ],

    // Уточнение не показывается, если варианты дают числа, различающиеся не больше чем на эту долю.
    'clarify_tolerance' => (float) env('SQLCHAT_CLARIFY_TOLERANCE', 0.02),

    'limits' => [
        'max_execution_time' => (int) env('SQLCHAT_MAX_EXECUTION_TIME', 30),
        'max_memory_usage' => (int) env('SQLCHAT_MAX_MEMORY_USAGE', 4294967296),
        'max_rows_in_join' => (int) env('SQLCHAT_MAX_ROWS_IN_JOIN', 30000000),
        'max_bytes_in_join' => (int) env('SQLCHAT_MAX_BYTES_IN_JOIN', 2147483648),
        'join_overflow_mode' => 'throw',
        'join_use_nulls' => 1,
        'max_rows_to_read' => (int) env('SQLCHAT_MAX_ROWS_TO_READ', 800000000),
        'max_ast_elements' => 20000,
    ],

];
