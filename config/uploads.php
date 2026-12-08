<?php

declare(strict_types=1);

/**
 * Пределы загрузки файлов как источника для чата.
 *
 * Числа консервативные для локальной инсталляции: витрина магазина
 * держит пять миллионов строк продаж, и разовый файл для анализа
 * такого объёма не подразумевает по смыслу задачи.
 */
return [
    'max_size_bytes' => (int) env('UPLOAD_MAX_SIZE_BYTES', 50 * 1024 * 1024),

    // Предел строк для xlsx/xls: PhpSpreadsheet держит лист в памяти целиком,
    // и на 100 тысячах строк процесс занимает около 700 МБ. Больше — просим
    // сохранить файл как csv.
    'max_rows' => (int) env('UPLOAD_MAX_ROWS', 100000),

    // csv читается потоком, память от размера файла не зависит.
    'max_rows_csv' => (int) env('UPLOAD_MAX_ROWS_CSV', 5000000),

    // Сколько дней таблица файла живёт в витрине. Сам файл удаляется сразу
    // после разбора.
    'ttl_days' => (int) env('UPLOAD_TTL_DAYS', 7),

    // Сколько минут запись может быть «обрабатывается», прежде чем её сочтут
    // оборвавшейся (процесс упал по памяти и статус не сменил).
    'stale_minutes' => (int) env('UPLOAD_STALE_MINUTES', 30),

    // Больше листов в одной книге не подключается.
    'max_sheets' => (int) env('UPLOAD_MAX_SHEETS', 10),

    'max_columns' => (int) env('UPLOAD_MAX_COLUMNS', 100),

    // Строк на выборку для угадывания типа столбца (число/дата/текст).
    'type_sample_rows' => (int) env('UPLOAD_TYPE_SAMPLE_ROWS', 500),

    'allowed_tabular_extensions' => ['csv', 'xls', 'xlsx', 'xlsm'],

    'allowed_document_extensions' => ['doc', 'docx'],

    'disk' => env('UPLOAD_DISK', 'local'),
];
