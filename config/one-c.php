<?php

return [
    'readonly' => true,
    'allowed_http_methods' => ['get', 'head'],
    'forbidden_http_methods' => ['post', 'put', 'patch', 'delete'],
    'ca_allowed_paths' => [
        '/etc/ssl/certs/',
        '/usr/local/share/ca-certificates/',
        storage_path('app/certs/'),
    ],
    // Валюта на случай, когда базы в настройках ещё нет. По умолчанию её нет:
    // рубль, которого никто не выбирал, числам не приписывается.
    'currency' => env('ONE_C_CURRENCY'),
    // Автообновление витрины: раз в пять минут перечитываются последние дни продаж,
    // остатки и номенклатура подключённой базы (команда mart:refresh).
    'auto_refresh' => (bool) env('MART_AUTO_REFRESH', true),
    'refresh_days' => (int) env('MART_REFRESH_DAYS', 2),
    // Розничная база на MS SQL Server: продажи целиком обновляет ночная полная загрузка
    // (около часа чтения боевой 1С), днём перечитываются только остатки.
    // Часы ниже — по времени магазинов, а не приложения (оно живёт в UTC).
    'sqlserver' => [
        'timezone' => env('MART_SQLSERVER_TZ', 'Asia/Dushanbe'),
        'full_load_at' => env('MART_SQLSERVER_FULL_AT', '02:00'),
        // Сколько последних дней перечитывать, сохраняя историю: чеки и документы приходят в 1С и задним числом.
        'reread_days' => (int) env('MART_SQLSERVER_REREAD_DAYS', 31),
        // Когда ночью обновлять закупки, списания, перемещения и остальные документы (например, 04:30).
        // Пусто — не обновлять: это лишнее чтение рабочей 1С, его включает владелец базы.
        'documents_at' => env('MART_SQLSERVER_DOCUMENTS_AT', ''),
        'stock_every_minutes' => (int) env('MART_SQLSERVER_STOCK_MINUTES', 60),
        'stock_from' => env('MART_SQLSERVER_STOCK_FROM', '06:00'),
        'stock_to' => env('MART_SQLSERVER_STOCK_TO', '23:00'),
    ],
    'timeout' => (int) env('ONE_C_TIMEOUT', 5),
    'retry_times' => (int) env('ONE_C_RETRY_TIMES', 2),
    'retry_sleep_ms' => (int) env('ONE_C_RETRY_SLEEP_MS', 200),
    'test_throttle' => env('ONE_C_TEST_THROTTLE', '10,1'),
    // Подача запросов на подключение базы: «число,минут» на пользователя.
    'db_access_store_throttle' => env('DB_ACCESS_STORE_THROTTLE', '5,60'),
    // Серверы, к которым вообще можно подключать базу. Пусто — без ограничения
    // (кроме link-local, 0.0.0.0 и мультикаста). Точное имя или маска «*.example.com».
    'sql_allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('ONE_C_SQL_ALLOWED_HOSTS', ''))))),
    'allowed_private_ips' => array_filter(array_map('trim', explode(',', (string) env('ONE_C_ALLOWED_PRIVATE_IPS', '')))),
];
