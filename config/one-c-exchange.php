<?php

declare(strict_types=1);

/**
 * Соответствие таблиц обменной базы MySQL и витрины.
 *
 * Обменную базу наполняет 1С, и её устройство у каждого своё: имена таблиц
 * и колонок зависят от того, кто писал обмен. Поэтому соответствие вынесено
 * в настройку, а не зашито в код выгрузки.
 *
 * Значения по умолчанию описывают пробную базу one_c_probe и служат
 * образцом, а не догадкой о вашей базе. Перед выгрузкой соответствие
 * СВЕРЯЕТСЯ с настоящей схемой: команда `etl:mysql-inspect` показывает,
 * что в базе есть на самом деле, а `etl:mysql-to-clickhouse` отказывается
 * работать, если хоть одной колонки из описанных ниже в базе нет.
 *
 * Так устроено намеренно. Выгрузка, которая читает «что нашлось», молча
 * заполняет витрину пустыми полями: числа в ответах остаются настоящими
 * по форме и не относятся ни к чему по существу.
 */
return [

    /*
     * Номенклатура: справочник товаров.
     */
    'nomenclature' => [
        'table' => env('EXCHANGE_NOMENCLATURE_TABLE', 'Catalog_Nomenclature'),
        'columns' => [
            // слева — колонка витрины, справа — колонка обменной базы
            'sku' => env('EXCHANGE_NOMENCLATURE_SKU', 'Code'),
            'name' => env('EXCHANGE_NOMENCLATURE_NAME', 'Description'),
            'category' => env('EXCHANGE_NOMENCLATURE_CATEGORY', 'Category'),
            'unit' => env('EXCHANGE_NOMENCLATURE_UNIT', 'Unit'),
            'price' => env('EXCHANGE_NOMENCLATURE_PRICE', 'Price'),
        ],
        // Колонки, которые грузятся, если они есть в источнике, а их отсутствие
        // выгрузку не останавливает.
        'optional_columns' => [
            'ref_key' => env('EXCHANGE_NOMENCLATURE_KEY', 'Ref_Key'),
            'is_folder' => env('EXCHANGE_NOMENCLATURE_FOLDER', 'IsFolder'),
        ],
    ],

    /*
     * Остатки: регистр по складам.
     *
     * Ключ номенклатуры соединяется со справочником, потому что в регистре
     * лежит ссылка, а витрине нужен артикул и наименование.
     */
    'stock' => [
        'table' => env('EXCHANGE_STOCK_TABLE', 'Register_StockBalances'),
        'columns' => [
            'nomenclature_key' => env('EXCHANGE_STOCK_KEY', 'Nomenclature_Key'),
            'warehouse' => env('EXCHANGE_STOCK_WAREHOUSE', 'Warehouse'),
            'quantity' => env('EXCHANGE_STOCK_QUANTITY', 'Quantity'),
            'period' => env('EXCHANGE_STOCK_PERIOD', 'Period'),
        ],
        // Колонка справочника, по которой регистр с ним соединяется.
        'nomenclature_key_column' => env('EXCHANGE_NOMENCLATURE_KEY', 'Ref_Key'),
        'optional_columns' => [
            'line_id' => env('EXCHANGE_STOCK_ID', 'Id'),
        ],
    ],

    /*
     * Продажи: документы реализации, построчно.
     *
     * Таблицы продаж в пробной базе нет — она появляется в настоящей
     * обменной базе. Проверка схемы об этом прямо скажет, а выгрузка
     * без неё просто не станет трогать таблицу продаж.
     */
    'sales' => [
        'table' => env('EXCHANGE_SALES_TABLE', 'Document_SalesLines'),
        'columns' => [
            'date' => env('EXCHANGE_SALES_DATE', 'Period'),
            'sku' => env('EXCHANGE_SALES_SKU', 'Code'),
            'product_name' => env('EXCHANGE_SALES_PRODUCT', 'Description'),
            'category' => env('EXCHANGE_SALES_CATEGORY', 'Category'),
            'warehouse' => env('EXCHANGE_SALES_WAREHOUSE', 'Warehouse'),
            'document_id' => env('EXCHANGE_SALES_DOCUMENT', 'Document_Number'),
            'quantity' => env('EXCHANGE_SALES_QUANTITY', 'Quantity'),
            'revenue' => env('EXCHANGE_SALES_REVENUE', 'Amount'),
            'cost' => env('EXCHANGE_SALES_COST', 'Cost'),
        ],
        // Необязательные колонки: есть — загружаются, нет — выгрузка идёт без них
        // и соответствие не считается нарушенным.
        //
        // Идентификатор строки нужен для точной сверки и докачки: одинаковые
        // по содержанию строки продаж в источнике настоящие (две одинаковые
        // позиции в чеке), и различить их можно только по нему.
        'optional_columns' => [
            'line_id' => env('EXCHANGE_SALES_ID', 'Id'),
        ],
    ],

    /*
     * Магазины: справочник складов с городом, форматом и площадью.
     *
     * Необязательная сущность: если такой таблицы в базе нет, выгрузка идёт
     * без неё. Данные лежат в витрине (таблица stores); инструменты чата
     * их пока не читают — сначала они должны быть на месте.
     */
    'stores' => [
        'table' => env('EXCHANGE_STORES_TABLE', 'Catalog_Stores'),
        'columns' => [
            'code' => env('EXCHANGE_STORES_CODE', 'Code'),
            'name' => env('EXCHANGE_STORES_NAME', 'Description'),
            'city' => env('EXCHANGE_STORES_CITY', 'City'),
            'format' => env('EXCHANGE_STORES_FORMAT', 'Format'),
            'area_m2' => env('EXCHANGE_STORES_AREA', 'Area_M2'),
            'opened' => env('EXCHANGE_STORES_OPENED', 'Opened'),
            'is_distribution_center' => env('EXCHANGE_STORES_DC', 'IsDistributionCenter'),
        ],
        'optional_columns' => [
            'ref_key' => env('EXCHANGE_STORES_KEY', 'Ref_Key'),
        ],
    ],

    /*
     * Отделы: простой справочник «код — название».
     *
     * Это не карта «отдел → категория» (таблица `departments` в витрине, её
     * строит выгрузка по OData): в обменной базе у отдела нет связи с
     * категорией. Справочник загружается как есть, чтобы в витрине было всё,
     * что есть в источнике.
     */
    'department_list' => [
        'table' => env('EXCHANGE_DEPARTMENTS_TABLE', 'Catalog_Departments'),
        'columns' => [
            'code' => env('EXCHANGE_DEPARTMENTS_CODE', 'Code'),
            'name' => env('EXCHANGE_DEPARTMENTS_NAME', 'Description'),
        ],
        'optional_columns' => [
            'ref_key' => env('EXCHANGE_DEPARTMENTS_KEY', 'Ref_Key'),
        ],
    ],

    /*
     * Розничная база на MS SQL Server (база BI, схема raw_roz).
     *
     * Здесь соответствие другое, чем у плоской обменной базы MySQL: справочники
     * лежат читаемыми представлениями, а продажи — регистром 1С, где товар,
     * магазин и документ указаны ссылками (GUID). Поэтому выгрузка читает
     * справочники целиком, продажи — по одному дню, а соединения считает
     * сама витрина (см. SqlServerRetailLoader).
     *
     * Продажи читаются НЕ через представление: оно собрано через OPENQUERY
     * без отбора, и фильтр по дате не доходит до боевой 1С — она отдавала
     * бы весь регистр на каждый запрос. Прямое обращение к таблице регистра
     * по четырёхчастному имени отбор по дню на сторону 1С передаёт.
     */
    'sqlserver_retail' => [
        'powershell' => env('MART_SQLSERVER_PWSH'),
        'schema' => env('EXCHANGE_SQLSRV_SCHEMA', 'raw_roz'),

        // Доверять сертификату сервера (самоподписанный сертификат внутренней сети).
        'trust_server_certificate' => (bool) env('EXCHANGE_SQLSRV_TRUST_CERT', true),

        // Окно продаж по умолчанию, месяцев: с той же даты столько месяцев назад по сегодня включительно
        // (сегодня 04.12 и 3 месяца — 04.09–04.12).
        'window_months' => (int) env('EXCHANGE_SQLSRV_WINDOW_MONTHS', 3),

        // Какая из ссылок номенклатуры даёт «категорию» в витрине: category — «Товарные категории»,
        // group — «Товарные группы».
        'category_source' => env('EXCHANGE_SQLSRV_CATEGORY_SOURCE', 'category'),

        // Продажи — строки чеков ККМ (документ «Чек ККМ», табличная часть «Товары»).
        //
        // Регистр накопления «Продажи» для этого не годится: он складывает позиции по
        // документам смены (по ~250 позиций на документ) и содержит оптовые документы,
        // так что «чек» из него получить нельзя — а число чеков и средний чек у чата
        // считаются по document_id. В строках чека document_id — настоящий чек.
        //
        // Чтение — соединением заголовка и табличной части на стороне 1С (REMOTE JOIN),
        // по неделям: каждый запрос просматривает табличную часть, и недельные куски
        // дают меньше просмотров, чем дневные.
        'checks' => [
            'header_table' => env('EXCHANGE_SQLSRV_CHECK_TABLE', '[192.168.90.82].Retail.dbo._Document445'),
            'lines_table' => env('EXCHANGE_SQLSRV_CHECK_LINES_TABLE', '[192.168.90.82].Retail.dbo._Document445_VT10285'),
            'header_columns' => [
                'id' => '_IDRRef',
                'date' => '_Date_Time',
                'posted' => '_Posted',
                'marked' => '_Marked',
                'operation' => '_Fld10248RRef',
                'store' => '_Fld10260RRef',
                'status' => '_Fld10274RRef',
                'amount' => '_Fld10275',
            ],
            'lines_columns' => [
                'header' => '_Document445_IDRRef',
                'nomenclature' => '_Fld10294RRef',
                'quantity' => '_Fld10291',
                'amount' => '_Fld10304',
            ],
            'chunk_days' => (int) env('EXCHANGE_SQLSRV_CHECK_CHUNK_DAYS', 7),

            // Значения перечислений в том виде, как их отдают представления (GUID).
            // Сверено с raw_roz.Перечисление_ВидыОперацийЧекККМ и Перечисление_СтатусыЧековККМ.
            'operation_sale' => 'D0EDFEA4-A67D-480D-4EE4-8B6C4BE07A6A',
            'operation_return' => 'AF25C99A-2E75-8749-4F08-7740D1C06FE7',
            // В продажи идут пробитые и архивные чеки; отложенные и аннулированные — нет.
            'valid_statuses' => [
                'F17AF589-7D60-E302-48AA-4420D45671C8', // Пробитый
                '9407BCA5-0D15-5943-4A2D-ACE5EDBD2DDA', // Архивный
            ],
        ],

        // Остатки — итоговая таблица регистра накопления «Товары на складах»: 1С держит в ней
        // текущие остатки по складам и номенклатуре, и читать 75 млн движений не нужно.
        'stock_totals' => [
            'table' => env('EXCHANGE_SQLSRV_STOCK_TABLE', '[192.168.90.82].Retail.dbo._AccumRgT18153'),
            'columns' => [
                'period' => '_Period',
                'warehouse' => '_Fld18146RRef',
                'nomenclature' => '_Fld18147RRef',
                'quantity' => '_Fld18149',
                'reserved' => '_Fld18150',
            ],
            // Строка итогов на «сейчас» хранится с периодом 5999-11-01.
            'current_period' => env('EXCHANGE_SQLSRV_STOCK_PERIOD', '5999-11-01'),
            // Остатки от этого количества — условные (товары собственного производства без учёта), в витрину не идут.
            'virtual_quantity_from' => (int) env('EXCHANGE_SQLSRV_STOCK_VIRTUAL_FROM', 90000),
        ],

        // Движения регистра «Товары на складах» (приход и расход по дням): из них собирается история
        // остатков. Читается основная таблица регистра с отбором по периоду — по нему 1С использует
        // индекс, и день читается около десяти секунд. Полный просмотр регистра (75 млн движений)
        // занимает минуты и боевой базе не по силам, поэтому без отбора по периоду таблицу не читать.
        'stock_movements' => [
            'table' => env('EXCHANGE_SQLSRV_MOVEMENTS_TABLE', '[192.168.90.82].Retail.dbo._AccumRg18145'),
            'columns' => [
                'period' => '_Period',
                'kind' => '_RecordKind',
                'warehouse' => '_Fld18146RRef',
                'nomenclature' => '_Fld18147RRef',
                'quantity' => '_Fld18149',
                'recorder_type' => '_RecorderTRef',
            ],
            'chunk_days' => (int) env('EXCHANGE_SQLSRV_MOVEMENTS_CHUNK_DAYS', 7),
        ],

        // Регистр сведений «Себестоимость номенклатуры»: цена единицы по магазину.
        // Читается напрямую и по месяцам, а не через представление: оно собрано с отбором
        // по одному только периоду, а все остальные условия выполняются уже после того,
        // как 1С отдала регистр целиком (2,7 млн строк одним запросом, он обрывается).
        'cost_register' => [
            'table' => env('EXCHANGE_SQLSRV_COST_TABLE', '[192.168.90.82].Retail.dbo._InfoRg16157'),
            'columns' => [
                'period' => '_Period',
                'active' => '_Active',
                'store' => '_Fld16158RRef',
                'nomenclature' => '_Fld16159RRef',
                'price' => '_Fld16161',
            ],
            // Сколько месяцев до начала окна продаж читать себестоимость. Регистр периодический,
            // и 1С при выборке по периоду просматривает его целиком: месяц читается минуты.
            'history_months' => (int) env('EXCHANGE_SQLSRV_COST_HISTORY_MONTHS', 3),
        ],

        // 1С хранит даты со смещением в 2000 лет.
        'year_offset' => 2000,

        // Базы 1С за представлениями BI, к которым ходит выгрузка закупок и поставщиков
        // (SqlServerSupplyLoader). Представления BI поставщиков и закупок не содержат вовсе:
        // они лежат в самих базах, доступных с сервера BI как связанные серверы.
        'supply' => [
            // Розничная база: регистры закупок, расчётов с поставщиками, заказов; документы склада.
            'retail_prefix' => env('EXCHANGE_SQLSRV_SUPPLY_RETAIL', '[192.168.90.82].Retail.dbo.'),
            // Бухгалтерская база: контрагенты, поступления и возвраты поставщикам, оприходования, инвентаризации.
            'accounting_prefix' => env('EXCHANGE_SQLSRV_SUPPLY_ACCOUNTING', '[192.168.90.84].Accounting.dbo.'),
            // Наибольшее окно выгрузки в днях; по умолчанию 400, для разовой загрузки всей истории поднимается переменной.
            'max_window_days' => (int) env('EXCHANGE_SQLSRV_SUPPLY_MAX_DAYS', 400),
        ],
    ],

    /*
     * Сколько строк читать за один запрос.
     *
     * Обменная база стоит на чужом сервере, и выгрузка не должна занимать
     * его целиком: страницами по пять тысяч она идёт дольше, но не мешает
     * тем, кто с этой базой работает.
     */
    'page_size' => (int) env('EXCHANGE_PAGE_SIZE', 5000),

    /*
     * Наполнять витрину из базы сразу после сохранения нового подключения.
     *
     * Чат отвечает по витрине, поэтому без выгрузки смена подключения ничего
     * не меняет в ответах. Выключается в тестах, где сохранение настроек
     * не должно запускать настоящую выгрузку.
     */
    'auto_sync' => (bool) env('EXCHANGE_AUTO_SYNC', true),
];
