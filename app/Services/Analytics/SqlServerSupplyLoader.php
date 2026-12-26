<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use DateTimeImmutable;
use InvalidArgumentException;
use PDOException;
use RuntimeException;

/**
 * Выгрузка закупок, поставщиков и складских документов из баз 1С за окно в месяцах.
 *
 * В представлениях BI поставщиков и закупок нет вовсе. Они лежат в самих базах 1С, которые с сервера BI
 * видны как связанные серверы: в розничной базе — регистры закупок, расчётов с поставщиками и заказов,
 * в бухгалтерской — контрагенты, поступления и возвраты поставщикам. Читается только то, что есть,
 * и только читающими запросами через общий сторож.
 *
 * Каждая таблица собирается рядом с действующей, сверяется с прочитанным (строки и суммы) и подменяется
 * одной операцией; ошибка одной таблицы остальные и прежнюю витрину не портит. Продажи, остатки,
 * номенклатура, магазины и таблицы SqlServerRetailExtrasLoader здесь не изменяются.
 */
final class SqlServerSupplyLoader
{
    use KeepsMartHistory;

    public const ENTITIES = [
        'suppliers',
        'purchases',
        'supplier_settlements',
        'supplier_orders',
        'delivery_cost',
        'supplier_items',
        'receipts',
        'supplier_returns',
        'customer_returns',
        'transfers',
        'recounts',
        'stock_surpluses',
        'inventory_counts',
        'customer_settlements',
        'discount_card_sales',
        'card_payments',
        'pending_surplus_shortage',
        'cash_shifts',
        'cash_movements',
        'cash_register_money',
        'bonus_points',
        'assortment',
        'assortment_quotas',
        'product_segments',
        'current_prices',
        'barcodes',
        'packaging',
        'assembly',
        'transfer_orders',
        'warehouse_orders',
        'store_schedules',
        'supplier_payments',
        'contracts',
        'accounting_writeoffs',
        'vat_sales_book',
        'accounting_returns',
        'ledger',
        ...MartDetails::ENTITIES,
    ];

    /** Допуск сверки сумм: ошибка округления при сложении дробных чисел. */
    private const TOLERANCE = 0.01;

    /**
     * Количество от этого значения в документах пересчёта, инвентаризации, оприходования и в актах — условный остаток
     * товаров собственного производства (999 999 999 999 у пиццы и тортов), а не товар. То же правило, что у движений по складам.
     */
    private const VIRTUAL_QUANTITY_FROM = 90000;

    /**
     * Вторая семья условных остатков: у товаров собственного производства в пересчётах стоит 9 999 или 10 000 плюс
     * настоящее количество (10 001,642; 10 229,376; 11 004,11). Границы взяты по данным: ниже 9 990 и выше 11 100 таких значений нет.
     */
    private const VIRTUAL_BAND_FROM = 9990;

    private const VIRTUAL_BAND_TO = 11100;

    /** Строка суммой от этого значения — условная цена (999 999 за единицу), а не товар: самая крупная настоящая строка — 400 640. */
    private const VIRTUAL_AMOUNT_FROM = 500000;

    /** Столбцы справочников, читаемых заодно со всеми наборами. */
    private const DICTIONARIES = [
        'xsrc_suppliers' => ['ref', 'code', 'name', 'is_group', 'is_deleted'],
        'xsrc_acc_warehouses' => ['ref', 'name'],
        'xsrc_warehouses' => ['ref', 'name', 'store_ref'],
        'xsrc_names' => ['ref', 'name'],
        'xsrc_accounts' => ['ref', 'code', 'name'],
    ];

    /** @var callable(string): void */
    private $log;

    /** @var list<int> */
    private array $retryPauses = [10, 30, 60];

    public function __construct(
        private readonly StreamsExchangeRows $source,
        private readonly ClickHouseService $clickHouse,
    ) {
        $this->log = static function (string $message): void {};
    }

    /**
     * @param  list<int>  $pauses  паузы между повторами чтения, секунд (в проверках — нули)
     */
    public function retryingAfter(array $pauses): self
    {
        $this->retryPauses = $pauses;

        return $this;
    }

    /**
     * Выгрузить выбранные наборы за окно, оканчивающееся сегодняшним днём.
     *
     * @param  int  $days  сколько дней брать, считая $today
     * @param  list<string>  $entities  какие наборы грузить
     * @param  callable(string): void|null  $log
     * @param  bool  $preserveHistory  строки раньше окна сохранить: заменяются только перечитанные дни
     * @return array{from: string, to: string, rows: array<string, int>, warnings: list<string>, seconds: float}
     *
     * @throws RuntimeException если прочитанное и собранное не сходится: прежняя таблица остаётся
     */
    public function load(
        OneCSetting $settings,
        int $days,
        DateTimeImmutable $today,
        array $entities = self::ENTITIES,
        ?callable $log = null,
        bool $preserveHistory = false,
    ): array {
        $this->log = $log ?? static function (string $message): void {};

        if ($preserveHistory) {
            $this->assertSameSource($settings);
        }

        // Верхняя граница — страховка от случайной огромной выгрузки; для разовой загрузки всей истории документов
        // её поднимают настройкой, а не правкой кода.
        $maxDays = max(1, (int) config('one-c-exchange.sqlserver_retail.supply.max_window_days', 400));

        if ($days < 1 || $days > $maxDays) {
            throw new InvalidArgumentException(sprintf('Окно должно быть от 1 до %d дней.', $maxDays));
        }

        $entities = array_values(array_unique($entities));

        if ($entities === [] || array_diff($entities, self::ENTITIES) !== []) {
            throw new InvalidArgumentException('Грузить можно: '.implode(', ', self::ENTITIES).'.');
        }

        $started = microtime(true);
        $to = $today->setTime(0, 0);
        $from = $to->modify(sprintf('-%d days', $days - 1));
        $definitions = $this->definitions();

        $needsDictionaries = array_diff($entities, MartDetails::ENTITIES) !== [];
        if ($needsDictionaries) {
            $this->dropStage();
            $this->createDictionaryStage();
        }

        $rows = [];
        $warnings = [];

        try {
            foreach ($needsDictionaries ? self::DICTIONARIES : [] as $table => $columns) {
                $this->stageChunk($settings, $table, $columns, $this->dictionaryQuery($table), null);
            }

            foreach ($entities as $entity) {
                $definition = $definitions[$entity];
                $this->say(sprintf('== %s', $entity));

                $this->clickHouse->command(sprintf('CREATE TABLE IF NOT EXISTS %s.%s (%s) %s', $this->database(), $entity, $definition['columns'], $definition['storage']));
                $this->prepareShadow($entity);

                // Контрагенты уже лежат в справочнике xsrc_suppliers: он нужен остальным наборам, поэтому остаётся до конца.
                $ownStage = $definition['chunk'] !== 'dictionary';

                if ($ownStage) {
                    $this->createEntityStage($entity, $definition['stage']);
                }

                try {
                    $start = $preserveHistory ? $this->windowStart($entity, $definition, $from, $to) : $from;
                    [$entityRows, $entityWarnings] = $this->loadEntity($settings, $entity, $definition, $start, $to);

                    if ($preserveHistory && $definition['chunk'] === 'month') {
                        $kept = $this->keepHistory($entity, $start, $entityRows);
                        $this->say(sprintf('  сохранено прежних строк: %s', number_format($kept, 0, ',', ' ')));
                    }
                } finally {
                    if ($ownStage) {
                        $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.xsrc_%s', $this->database(), $entity));
                    }
                }

                $this->swap($entity);
                $this->say(sprintf('  %s подменена: %s строк', $entity, number_format($entityRows, 0, ',', ' ')));

                $rows[$entity] = $entityRows;
                $warnings = [...$warnings, ...$entityWarnings];
            }
        } finally {
            if ($needsDictionaries) {
                $this->dropStage();
            }

            foreach ($entities as $entity) {
                $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s_new', $this->database(), $entity));
            }
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'rows' => $rows,
            'warnings' => $warnings,
            'seconds' => round(microtime(true) - $started, 1),
        ];
    }

    /**
     * Начало окна при сохранении истории. Списки «последнее по каждой паре» (номенклатура поставщиков) читаются одним
     * запросом и заменяются целиком: их окно начинается там же, где у прежней таблицы, иначе старые записи пропали бы.
     *
     * @param  array<string, mixed>  $definition
     */
    private function windowStart(string $entity, array $definition, DateTimeImmutable $from, DateTimeImmutable $to): DateTimeImmutable
    {
        if ($definition['chunk'] === 'month') {
            return $this->historyStart($entity, $from, $to);
        }

        if ($entity !== 'supplier_items') {
            return $from;
        }

        $first = $this->clickHouse->query("SELECT minOrNull(last_receipt_date) AS first_date FROM {$this->database()}.{$entity}")[0]['first_date'] ?? null;

        return is_string($first) && $first !== '' ? min($from, new DateTimeImmutable($first, $from->getTimezone())) : $from;
    }

    /**
     * Описания наборов: таблица витрины, промежуточная таблица, запрос к источнику, сборка и сверка.
     *
     * Ключи описания:
     *  columns/storage — таблица витрины;
     *  stage           — столбцы промежуточной таблицы (первый столбец-дата нужен для повтора куска);
     *  stage_columns   — порядок столбцов в запросе к источнику;
     *  query           — запрос куска окна;
     *  chunk           — 'month' (по месяцам), 'once' (одним запросом) или 'dictionary' (уже прочитан как справочник);
     *  date_column     — столбец промежуточной таблицы, по которому стирается недочитанный кусок;
     *  build           — INSERT … SELECT в таблицу-тень;
     *  checks          — сверка: подпись, выражение над промежуточной таблицей, выражение над собранной;
     *  keys            — что считать «не найденным» в справочниках: sku, warehouse, supplier.
     *
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        $db = $this->database();
        $r = $this->retail();
        $a = $this->accounting();
        $day = static fn (string $column): string => "CONVERT(varchar(10), DATEADD(year, -2000, {$column}), 23)";
        $ref = static fn (string $column): string => "CONVERT(varchar(36), CONVERT(uniqueidentifier, {$column}))";
        // Пустая дата 1С — 01.01.0001, то есть 01.01.2001 после сдвига; такие значения отдаются пустой строкой.
        $stamp = static fn (string $column): string => "CASE WHEN {$column} >= '2001-01-02' THEN CONVERT(varchar(19), DATEADD(year, -2000, {$column}), 120) ELSE '' END";
        $dateOrEmpty = static fn (string $column): string => "CASE WHEN {$column} >= '2001-01-02' THEN CONVERT(varchar(10), DATEADD(year, -2000, {$column}), 23) ELSE '' END";
        $nameJoin = static fn (string $alias, string $column): string => "LEFT JOIN {$db}.xsrc_names AS {$alias} ON {$alias}.ref = x.{$column}";

        $store = "coalesce(nullIf(st.name, ''), '')";
        $storeJoin = "LEFT JOIN {$this->storeNames()} AS st ON st.ref_key = x.store_ref";
        $whJoin = "LEFT JOIN {$db}.xsrc_warehouses AS w ON w.ref = x.wh_ref "
            ."LEFT JOIN {$this->storeNames()} AS ws ON ws.ref_key = w.store_ref";
        $accWhJoin = "LEFT JOIN {$db}.xsrc_acc_warehouses AS aw ON aw.ref = x.wh_ref";
        $goodsJoin = "LEFT JOIN {$this->goods()} AS n ON n.ref_key = x.nom_ref";
        $supplierJoin = "LEFT JOIN {$db}.xsrc_suppliers AS sp ON sp.ref = x.sup_ref";
        $goods = "ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, '')";
        $docWarehouse = "coalesce(nullIf(st.name, ''), nullIf(ws.name, ''), nullIf(w.name, ''), '')";

        // Окно по периоду регистра или по дате документа: границы в том виде, как их хранит 1С.
        $period = fn (string $column, DateTimeImmutable $from, DateTimeImmutable $to): string => sprintf(
            "%s >= '%s' AND %s < '%s'",
            $column,
            $this->shifted($from),
            $column,
            $this->shifted($to->modify('+1 day')),
        );

        $documentTable = static fn (string $prefix, string $header, string $lines): string => "{$prefix}_{$lines} AS t JOIN {$prefix}_{$header} AS d ON d._IDRRef = t._{$header}_IDRRef";

        $goodsMart = 'sku String, product_name String, category String';
        $byMonth = 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse)';

        return [
            'suppliers' => [
                'columns' => 'ref_key String, code String, name String, is_group UInt8, is_deleted UInt8',
                'storage' => 'ENGINE = MergeTree ORDER BY ref_key',
                'stage' => '',
                'stage_columns' => [],
                'chunk' => 'dictionary',
                'date_column' => null,
                'query' => null,
                'build' => "INSERT INTO {$db}.suppliers_new (ref_key, code, name, is_group, is_deleted) "
                    ."SELECT ref, code, name, is_group, is_deleted FROM {$db}.xsrc_suppliers",
                'checks' => [['строки', 'count()', 'count()'], ['без названия', "countIf(name = '')", "countIf(name = '')"]],
                'keys' => [],
            ],

            // Закупки по регистру розничной базы: магазин, поставщик, товар, количество и сумма.
            'purchases' => [
                'columns' => "date Date, warehouse String, supplier String, {$goodsMart}, quantity Float64, amount Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, supplier)',
                'stage' => 'd Date, store_ref String, sup_ref String, nom_ref String, quantity Float64, amount Float64',
                'stage_columns' => ['d', 'store_ref', 'sup_ref', 'nom_ref', 'quantity', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld17889RRef')} AS store_ref, {$ref('_Fld17890RRef')} AS sup_ref, "
                    ."{$ref('_Fld17892RRef')} AS nom_ref, _Fld17894 AS quantity, _Fld17895 AS amount FROM {$r}_AccumRg17888 "
                    .'WHERE _Active = 0x01 AND '.$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.purchases_new (date, warehouse, supplier, sku, product_name, category, quantity, amount) "
                    ."SELECT x.d, {$store}, ifNull(sp.name, ''), {$goods}, x.quantity, x.amount FROM {$db}.xsrc_purchases AS x "
                    ."{$storeJoin} {$supplierJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku', 'warehouse', 'supplier'],
            ],

            // Движения по взаиморасчётам с поставщиками. Сверено с закупками: сумма «Расхода» за день по поставщику совпадает
            // с суммой закупок в 12 223 случаях, «Прихода» — только в 13: расход — начислено за поставленный товар,
            // приход — погашение долга (оплата, зачёт, возврат).
            'supplier_settlements' => [
                'columns' => 'date Date, warehouse String, supplier String, movement String, amount Float64, to_pay Float64, to_receive Float64',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, supplier)',
                'stage' => 'd Date, store_ref String, sup_ref String, kind UInt8, amount Float64, to_pay Float64, to_receive Float64',
                'stage_columns' => ['d', 'store_ref', 'sup_ref', 'kind', 'amount', 'to_pay', 'to_receive'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18070RRef')} AS store_ref, {$ref('_Fld18071RRef')} AS sup_ref, "
                    ."_RecordKind AS kind, _Fld18073 AS amount, _Fld18074 AS to_pay, _Fld18075 AS to_receive FROM {$r}_AccumRg18069 "
                    .'WHERE _Active = 0x01 AND '.$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.supplier_settlements_new (date, warehouse, supplier, movement, amount, to_pay, to_receive) "
                    ."SELECT x.d, {$store}, ifNull(sp.name, ''), if(x.kind = 0, 'Приход', 'Расход'), x.amount, x.to_pay, x.to_receive FROM {$db}.xsrc_supplier_settlements AS x "
                    ."{$storeJoin} {$supplierJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['сумма', 'sum(amount)', 'sum(amount)'], ['к оплате', 'sum(to_pay)', 'sum(to_pay)'], ['к поступлению', 'sum(to_receive)', 'sum(to_receive)']],
                'keys' => ['warehouse', 'supplier'],
            ],

            // Заказы товаров: что и в каком количестве заказано (приход — заказано, расход — выполнено).
            'supplier_orders' => [
                'columns' => "date Date, warehouse String, supplier String, {$goodsMart}, movement String, quantity Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, supplier)',
                'stage' => 'd Date, store_ref String, sup_ref String, nom_ref String, kind UInt8, quantity Float64',
                'stage_columns' => ['d', 'store_ref', 'sup_ref', 'nom_ref', 'kind', 'quantity'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld17881RRef')} AS store_ref, {$ref('_Fld17882_RRRef')} AS sup_ref, "
                    ."{$ref('_Fld17883RRef')} AS nom_ref, _RecordKind AS kind, _Fld17885 AS quantity FROM {$r}_AccumRg17879 "
                    .'WHERE _Active = 0x01 AND '.$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.supplier_orders_new (date, warehouse, supplier, sku, product_name, category, movement, quantity) "
                    ."SELECT x.d, {$store}, ifNull(sp.name, ''), {$goods}, if(x.kind = 0, 'Приход', 'Расход'), x.quantity FROM {$db}.xsrc_supplier_orders AS x "
                    ."{$storeJoin} {$supplierJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['количество', 'sum(quantity)', 'sum(quantity)']],
                'keys' => ['sku', 'warehouse', 'supplier'],
            ],

            // Стоимость поставки товара в магазин (в том числе перемещением из другого магазина).
            'delivery_cost' => [
                'columns' => "date Date, warehouse String, source_warehouse String, {$goodsMart}, quantity Float64, amount Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, from_ref String, nom_ref String, quantity Float64, amount Float64',
                'stage_columns' => ['d', 'store_ref', 'from_ref', 'nom_ref', 'quantity', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18082RRef')} AS store_ref, {$ref('_Fld18085RRef')} AS from_ref, "
                    ."{$ref('_Fld18083RRef')} AS nom_ref, _Fld18086 AS quantity, _Fld18087 AS amount FROM {$r}_AccumRg18081 "
                    .'WHERE _Active = 0x01 AND '.$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.delivery_cost_new (date, warehouse, source_warehouse, sku, product_name, category, quantity, amount) "
                    ."SELECT x.d, {$store}, ifNull(fs.name, ''), {$goods}, x.quantity, x.amount FROM {$db}.xsrc_delivery_cost AS x "
                    ."{$storeJoin} LEFT JOIN {$this->storeNames()} AS fs ON fs.ref_key = x.from_ref {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku', 'warehouse'],
            ],

            // Номенклатура поставщиков: чей это товар, по какой цене и когда поступал в последний раз.
            'supplier_items' => [
                'columns' => "last_receipt_date Date, warehouse String, supplier String, {$goodsMart}, supplier_article String, price Float64",
                'storage' => 'ENGINE = MergeTree ORDER BY (supplier, sku, warehouse)',
                'stage' => 'd Date, store_ref String, sup_ref String, nom_ref String, article String, price Float64',
                'stage_columns' => ['d', 'store_ref', 'sup_ref', 'nom_ref', 'article', 'price'],
                'chunk' => 'once',
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day("CASE WHEN _Fld14645 >= '2001-01-02' THEN _Fld14645 ELSE '2001-01-02' END")} AS d, "
                    ."{$ref('_Fld14639RRef')} AS store_ref, {$ref('_Fld14638_RRRef')} AS sup_ref, {$ref('_Fld14640RRef')} AS nom_ref, "
                    ."_Fld14646 AS article, _Fld14644 AS price FROM {$r}_InfoRg14637 WHERE ".$period('_Fld14645', $from, $to),
                'build' => "INSERT INTO {$db}.supplier_items_new (last_receipt_date, warehouse, supplier, sku, product_name, category, supplier_article, price) "
                    ."SELECT x.d, {$store}, ifNull(sp.name, ''), {$goods}, x.article, x.price FROM {$db}.xsrc_supplier_items AS x "
                    ."{$storeJoin} {$supplierJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['цена', 'sum(price)', 'sum(price)']],
                'keys' => ['sku', 'supplier'],
            ],

            // Поступления от поставщиков (бухгалтерская база): проведённые документы, строки товаров.
            'receipts' => $this->documentSupply(
                'receipts', $a, 'Document981', 'Document981_VT28831', $day, $ref, $period,
                header: ['wh' => '_Fld28756RRef', 'sup' => '_Fld28758RRef'],
                line: ['nom' => '_Fld28833RRef', 'quantity' => '_Fld28837', 'price' => '_Fld28838', 'amount' => '_Fld28839', 'retail_amount' => '_Fld28847'],
            ),

            // Возвраты поставщикам: тот же вид, что у поступлений.
            'supplier_returns' => $this->documentSupply(
                'supplier_returns', $a, 'Document778', 'Document778_VT19527', $day, $ref, $period,
                header: ['wh' => '_Fld19499RRef', 'sup' => '_Fld19501RRef'],
                line: ['nom' => '_Fld19529RRef', 'quantity' => '_Fld19530', 'price' => '_Fld19533', 'amount' => '_Fld19534', 'retail_amount' => '_Fld19543'],
            ),

            // Возвраты товара от покупателей (розничная база).
            'customer_returns' => [
                'columns' => "date Date, document_id String, warehouse String, {$goodsMart}, quantity Float64, price Float64, amount Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, store_ref String, wh_ref String, nom_ref String, quantity Float64, price Float64, amount Float64',
                'stage_columns' => ['d', 'doc', 'store_ref', 'wh_ref', 'nom_ref', 'quantity', 'price', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld5997RRef')} AS store_ref, {$ref('d._Fld6001RRef')} AS wh_ref, "
                    ."{$ref('t._Fld6029RRef')} AS nom_ref, t._Fld6031 AS quantity, t._Fld6034 AS price, t._Fld6035 AS amount FROM "
                    .$documentTable($r, 'Document328', 'Document328_VT6027')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.customer_returns_new (date, document_id, warehouse, sku, product_name, category, quantity, price, amount) "
                    ."SELECT x.d, x.doc, {$docWarehouse}, {$goods}, x.quantity, x.price, x.amount FROM {$db}.xsrc_customer_returns AS x "
                    ."{$storeJoin} {$whJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku', 'warehouse'],
            ],

            // Перемещения товаров между складами и магазинами.
            'transfers' => [
                'columns' => "date Date, document_id String, from_warehouse String, to_warehouse String, {$goodsMart}, quantity Float64, price Float64, amount Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, from_warehouse, to_warehouse)',
                'stage' => 'd Date, doc String, from_store String, to_store String, from_wh String, to_wh String, nom_ref String, quantity Float64, price Float64, amount Float64',
                'stage_columns' => ['d', 'doc', 'from_store', 'to_store', 'from_wh', 'to_wh', 'nom_ref', 'quantity', 'price', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld8321RRef')} AS from_store, {$ref('d._Fld8322RRef')} AS to_store, "
                    ."{$ref('d._Fld8327RRef')} AS from_wh, {$ref('d._Fld8328RRef')} AS to_wh, {$ref('t._Fld8338RRef')} AS nom_ref, "
                    .'t._Fld8340 AS quantity, t._Fld8341 AS price, t._Fld8342 AS amount FROM '
                    .$documentTable($r, 'Document384', 'Document384_VT8336')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.transfers_new (date, document_id, from_warehouse, to_warehouse, sku, product_name, category, quantity, price, amount) "
                    .'SELECT x.d, x.doc, '
                    ."coalesce(nullIf(fs.name, ''), nullIf(fws.name, ''), nullIf(fw.name, ''), ''), "
                    ."coalesce(nullIf(ts.name, ''), nullIf(tws.name, ''), nullIf(tw.name, ''), ''), {$goods}, x.quantity, x.price, x.amount "
                    ."FROM {$db}.xsrc_transfers AS x "
                    ."LEFT JOIN {$this->storeNames()} AS fs ON fs.ref_key = x.from_store LEFT JOIN {$db}.xsrc_warehouses AS fw ON fw.ref = x.from_wh "
                    ."LEFT JOIN {$this->storeNames()} AS fws ON fws.ref_key = fw.store_ref "
                    ."LEFT JOIN {$this->storeNames()} AS ts ON ts.ref_key = x.to_store LEFT JOIN {$db}.xsrc_warehouses AS tw ON tw.ref = x.to_wh "
                    ."LEFT JOIN {$this->storeNames()} AS tws ON tws.ref_key = tw.store_ref {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku'],
            ],

            // Пересчёт товаров: по учёту и по факту.
            'recounts' => [
                'columns' => "date Date, document_id String, warehouse String, {$goodsMart}, quantity_book Float64, quantity_fact Float64, amount_book Float64, amount_fact Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, store_ref String, wh_ref String, nom_ref String, quantity_book Float64, quantity_fact Float64, amount_book Float64, amount_fact Float64',
                'stage_columns' => ['d', 'doc', 'store_ref', 'wh_ref', 'nom_ref', 'quantity_book', 'quantity_fact', 'amount_book', 'amount_fact'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld8399RRef')} AS store_ref, {$ref('d._Fld8403RRef')} AS wh_ref, "
                    ."{$ref('t._Fld8409RRef')} AS nom_ref, t._Fld8411 AS quantity_book, t._Fld8417 AS quantity_fact, t._Fld8415 AS amount_book, t._Fld8416 AS amount_fact FROM "
                    .$documentTable($r, 'Document386', 'Document386_VT8407')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.recounts_new (date, document_id, warehouse, sku, product_name, category, quantity_book, quantity_fact, amount_book, amount_fact) "
                    ."SELECT x.d, x.doc, {$docWarehouse}, {$goods}, x.quantity_book, x.quantity_fact, x.amount_book, x.amount_fact FROM {$db}.xsrc_recounts AS x "
                    ."{$storeJoin} {$whJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['по учёту', 'sum(quantity_book)', 'sum(quantity_book)'], ['по факту', 'sum(quantity_fact)', 'sum(quantity_fact)'], ['сумма по факту', 'sum(amount_fact)', 'sum(amount_fact)']],
                'keys' => ['sku', 'warehouse'],
                'virtual' => ['quantity_book', 'quantity_fact', 'amount_book', 'amount_fact'],
            ],

            // Оприходование товаров (бухгалтерская база): излишки и ввод без поставщика.
            'stock_surpluses' => [
                'columns' => "date Date, document_id String, warehouse String, {$goodsMart}, quantity Float64, price Float64, amount Float64, retail_amount Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, wh_ref String, nom_ref String, quantity Float64, price Float64, amount Float64, retail_amount Float64',
                'stage_columns' => ['d', 'doc', 'wh_ref', 'nom_ref', 'quantity', 'price', 'amount', 'retail_amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld25096RRef')} AS wh_ref, {$ref('t._Fld25110RRef')} AS nom_ref, "
                    .'t._Fld25114 AS quantity, t._Fld25115 AS price, t._Fld25116 AS amount, t._Fld25118 AS retail_amount FROM '
                    .$documentTable($a, 'Document904', 'Document904_VT25108')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.stock_surpluses_new (date, document_id, warehouse, sku, product_name, category, quantity, price, amount, retail_amount) "
                    ."SELECT x.d, x.doc, ifNull(aw.name, ''), {$goods}, x.quantity, x.price, x.amount, x.retail_amount FROM {$db}.xsrc_stock_surpluses AS x "
                    ."{$accWhJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku', 'warehouse'],
                'virtual' => ['quantity', 'amount'],
            ],

            // Инвентаризации товаров на складе (бухгалтерская база): факт и учёт.
            'inventory_counts' => [
                'columns' => "date Date, document_id String, warehouse String, {$goodsMart}, quantity_fact Float64, quantity_book Float64, price Float64, amount_fact Float64, amount_book Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, wh_ref String, nom_ref String, quantity_fact Float64, quantity_book Float64, price Float64, amount_fact Float64, amount_book Float64',
                'stage_columns' => ['d', 'doc', 'wh_ref', 'nom_ref', 'quantity_fact', 'quantity_book', 'price', 'amount_fact', 'amount_book'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld23041RRef')} AS wh_ref, {$ref('t._Fld23054RRef')} AS nom_ref, "
                    .'t._Fld23056 AS quantity_fact, t._Fld23057 AS quantity_book, t._Fld23058 AS price, t._Fld23060 AS amount_fact, t._Fld23061 AS amount_book FROM '
                    .$documentTable($a, 'Document861', 'Document861_VT23052')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.inventory_counts_new (date, document_id, warehouse, sku, product_name, category, quantity_fact, quantity_book, price, amount_fact, amount_book) "
                    ."SELECT x.d, x.doc, ifNull(aw.name, ''), {$goods}, x.quantity_fact, x.quantity_book, x.price, x.amount_fact, x.amount_book FROM {$db}.xsrc_inventory_counts AS x "
                    ."{$accWhJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['по факту', 'sum(quantity_fact)', 'sum(quantity_fact)'], ['по учёту', 'sum(quantity_book)', 'sum(quantity_book)']],
                'keys' => ['sku', 'warehouse'],
                'virtual' => ['quantity_fact', 'quantity_book', 'amount_fact', 'amount_book'],
            ],

            // Расчёты с клиентами по магазинам и дням: без названий клиентов — только суммы.
            'customer_settlements' => [
                'columns' => 'date Date, warehouse String, movement String, amount Float64, records UInt32',
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, kind UInt8, amount Float64, records UInt32',
                'stage_columns' => ['d', 'store_ref', 'kind', 'amount', 'records'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18057RRef')} AS store_ref, _RecordKind AS kind, "
                    ."SUM(_Fld18062) AS amount, COUNT(*) AS records FROM {$r}_AccumRg18056 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to)
                    ." GROUP BY {$day('_Period')}, _Fld18057RRef, _RecordKind",
                'build' => "INSERT INTO {$db}.customer_settlements_new (date, warehouse, movement, amount, records) "
                    ."SELECT x.d, {$store}, if(x.kind = 0, 'Приход', 'Расход'), x.amount, x.records FROM {$db}.xsrc_customer_settlements AS x {$storeJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['сумма', 'sum(amount)', 'sum(amount)'], ['записей регистра', 'sum(records)', 'sum(records)']],
                'keys' => ['warehouse'],
            ],

            // Продажи по дисконтным картам: по дням и товарам; номера карт не выгружаются, только их число.
            'discount_card_sales' => [
                'columns' => "date Date, {$goodsMart}, quantity Float64, amount Float64, cards UInt32",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, sku)',
                'stage' => 'd Date, nom_ref String, quantity Float64, amount Float64, cards UInt32',
                'stage_columns' => ['d', 'nom_ref', 'quantity', 'amount', 'cards'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18003RRef')} AS nom_ref, SUM(_Fld18006) AS quantity, "
                    ."SUM(_Fld18005) AS amount, COUNT(DISTINCT _Fld18001RRef) AS cards FROM {$r}_AccumRg18000 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to)
                    ." GROUP BY {$day('_Period')}, _Fld18003RRef",
                'build' => "INSERT INTO {$db}.discount_card_sales_new (date, sku, product_name, category, quantity, amount, cards) "
                    ."SELECT x.d, {$goods}, x.quantity, x.amount, x.cards FROM {$db}.xsrc_discount_card_sales AS x {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku'],
            ],

            // Продажи и возвраты по платёжным картам: по магазинам и дням.
            'card_payments' => [
                'columns' => 'date Date, warehouse String, sales_amount Float64, returns_amount Float64, records UInt32',
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, sales_amount Float64, returns_amount Float64, records UInt32',
                'stage_columns' => ['d', 'store_ref', 'sales_amount', 'returns_amount', 'records'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18026RRef')} AS store_ref, SUM(_Fld18028) AS sales_amount, "
                    ."SUM(_Fld18029) AS returns_amount, COUNT(*) AS records FROM {$r}_AccumRg18022 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to)
                    ." GROUP BY {$day('_Period')}, _Fld18026RRef",
                'build' => "INSERT INTO {$db}.card_payments_new (date, warehouse, sales_amount, returns_amount, records) "
                    ."SELECT x.d, {$store}, x.sales_amount, x.returns_amount, x.records FROM {$db}.xsrc_card_payments AS x {$storeJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['продажи', 'sum(sales_amount)', 'sum(sales_amount)'], ['возвраты', 'sum(returns_amount)', 'sum(returns_amount)']],
                'keys' => ['warehouse'],
            ],

            // Товары, по которым ещё не оформлены акты излишков и недостач.
            'pending_surplus_shortage' => [
                'columns' => "date Date, warehouse String, {$goodsMart}, movement String, to_acts Float64, to_orders Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, wh_ref String, nom_ref String, kind UInt8, to_acts Float64, to_orders Float64',
                'stage_columns' => ['d', 'wh_ref', 'nom_ref', 'kind', 'to_acts', 'to_orders'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld18113RRef')} AS wh_ref, {$ref('_Fld18114RRef')} AS nom_ref, "
                    ."_RecordKind AS kind, _Fld18116 AS to_acts, _Fld18117 AS to_orders FROM {$r}_AccumRg18111 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.pending_surplus_shortage_new (date, warehouse, sku, product_name, category, movement, to_acts, to_orders) "
                    ."SELECT x.d, coalesce(nullIf(ws.name, ''), nullIf(w.name, ''), ''), {$goods}, if(x.kind = 0, 'Приход', 'Расход'), x.to_acts, x.to_orders "
                    ."FROM {$db}.xsrc_pending_surplus_shortage AS x {$whJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['к актам', 'sum(to_acts)', 'sum(to_acts)'], ['к ордерам', 'sum(to_orders)', 'sum(to_orders)']],
                'keys' => ['sku', 'warehouse'],
                'virtual' => ['to_acts', 'to_orders'],
            ],

            // ---- Остальные данные розничной и бухгалтерской баз 1С. Только чтение; окно — как у остальных наборов. ----

            // Кассовые смены: сколько чеков и фискальных документов прошло за смену, не осталось ли непереданных в ОФД.
            'cash_shifts' => [
                'columns' => 'date Date, warehouse String, cash_register String, shift_number Float64, opened_at Nullable(DateTime), closed_at Nullable(DateTime), receipts Float64, fiscal_documents Float64, unsent_documents Float64',
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, desk_ref String, shift_no Float64, opened String, closed String, receipts Float64, fiscal_docs Float64, unsent_docs Float64',
                'stage_columns' => ['d', 'store_ref', 'desk_ref', 'shift_no', 'opened', 'closed', 'receipts', 'fiscal_docs', 'unsent_docs'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, {$ref('d._Fld7028RRef')} AS store_ref, {$ref('d._Fld7011RRef')} AS desk_ref, "
                    ."d._Fld7018 AS shift_no, {$stamp('d._Fld7016')} AS opened, {$stamp('d._Fld7019')} AS closed, d._Fld7014 AS receipts, "
                    ."d._Fld7013 AS fiscal_docs, d._Fld7012 AS unsent_docs FROM {$r}_Document353 AS d "
                    .'WHERE d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.cash_shifts_new (date, warehouse, cash_register, shift_number, opened_at, closed_at, receipts, fiscal_documents, unsent_documents) "
                    ."SELECT x.d, {$store}, ifNull(k.name, ''), x.shift_no, toDateTimeOrNull(x.opened), toDateTimeOrNull(x.closed), x.receipts, x.fiscal_docs, x.unsent_docs "
                    ."FROM {$db}.xsrc_cash_shifts AS x {$storeJoin} {$nameJoin('k', 'desk_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['чеки', 'sum(receipts)', 'sum(receipts)'], ['фискальные документы', 'sum(fiscal_docs)', 'sum(fiscal_documents)'], ['непереданные', 'sum(unsent_docs)', 'sum(unsent_documents)']],
                'keys' => ['warehouse'],
            ],

            // Наличные по кассам магазинов: приход и расход с названием статьи движения денег.
            'cash_movements' => [
                'columns' => 'date Date, warehouse String, cash_desk String, movement String, cash_flow_item String, amount Float64',
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, desk_ref String, kind UInt8, item_ref String, amount Float64',
                'stage_columns' => ['d', 'store_ref', 'desk_ref', 'kind', 'item_ref', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld17862RRef')} AS store_ref, {$ref('_Fld17863RRef')} AS desk_ref, "
                    ."_RecordKind AS kind, {$ref('_Fld17866RRef')} AS item_ref, _Fld17865 AS amount FROM {$r}_AccumRg17860 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.cash_movements_new (date, warehouse, cash_desk, movement, cash_flow_item, amount) "
                    ."SELECT x.d, {$store}, ifNull(k.name, ''), if(x.kind = 0, 'Приход', 'Расход'), ifNull(i.name, ''), x.amount "
                    ."FROM {$db}.xsrc_cash_movements AS x {$storeJoin} {$nameJoin('k', 'desk_ref')} {$nameJoin('i', 'item_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['warehouse'],
            ],

            // Деньги в кассах ККМ (фискальных регистраторах): приход и расход по кассам.
            'cash_register_money' => [
                'columns' => 'date Date, cash_register String, movement String, amount Float64',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, cash_register)',
                'stage' => 'd Date, desk_ref String, kind UInt8, amount Float64',
                'stage_columns' => ['d', 'desk_ref', 'kind', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld17847RRef')} AS desk_ref, _RecordKind AS kind, _Fld17849 AS amount "
                    ."FROM {$r}_AccumRg17846 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.cash_register_money_new (date, cash_register, movement, amount) "
                    ."SELECT x.d, ifNull(k.name, ''), if(x.kind = 0, 'Приход', 'Расход'), x.amount FROM {$db}.xsrc_cash_register_money AS x {$nameJoin('k', 'desk_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => [],
            ],

            // Бонусные баллы по дням: сколько начислено и к списанию; номера карт не выгружаются, только их число.
            'bonus_points' => [
                'columns' => 'date Date, movement String, accrued Float64, to_deduct Float64, cards UInt32, records UInt32',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY date',
                'stage' => 'd Date, kind UInt8, accrued Float64, to_deduct Float64, cards UInt32, records UInt32',
                'stage_columns' => ['d', 'kind', 'accrued', 'to_deduct', 'cards', 'records'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, _RecordKind AS kind, SUM(_Fld17801) AS accrued, SUM(_Fld17802) AS to_deduct, "
                    ."COUNT(DISTINCT _Fld17799RRef) AS cards, COUNT(*) AS records FROM {$r}_AccumRg17798 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to)
                    ." GROUP BY {$day('_Period')}, _RecordKind",
                'build' => "INSERT INTO {$db}.bonus_points_new (date, movement, accrued, to_deduct, cards, records) "
                    ."SELECT x.d, if(x.kind = 0, 'Приход', 'Расход'), x.accrued, x.to_deduct, x.cards, x.records FROM {$db}.xsrc_bonus_points AS x",
                'checks' => [['строки', 'count()', 'count()'], ['начислено', 'sum(accrued)', 'sum(accrued)'], ['к списанию', 'sum(to_deduct)', 'sum(to_deduct)'], ['записей регистра', 'sum(records)', 'sum(records)']],
                'keys' => [],
            ],

            // Ассортимент: какой товар разрешён к закупке и продаже в каком магазине. Регистр периодический — в нём вся история решений;
            // в витрину попадает последнее решение по каждой паре «объект — товар» с датой его начала.
            'assortment' => [
                'columns' => "date Date, warehouse String, {$goodsMart}, purchases_allowed UInt8, sales_allowed UInt8, price_type String",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (warehouse, sku, date)',
                'stage' => 'd Date, object_ref String, nom_ref String, buy UInt8, sell UInt8, price_type_ref String',
                'stage_columns' => ['d', 'object_ref', 'nom_ref', 'buy', 'sell', 'price_type_ref'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld12516RRef')} AS object_ref, {$ref('_Fld12515RRef')} AS nom_ref, "
                    ."CASE WHEN _Fld12518 = 0x01 THEN 1 ELSE 0 END AS buy, CASE WHEN _Fld12519 = 0x01 THEN 1 ELSE 0 END AS sell, {$ref('_Fld12520RRef')} AS price_type_ref "
                    ."FROM {$r}_InfoRg12514 WHERE _Active = 0x01",
                'build' => "INSERT INTO {$db}.assortment_new (date, warehouse, sku, product_name, category, purchases_allowed, sales_allowed, price_type) "
                    ."SELECT max(x.d), coalesce(nullIf(any(st.name), ''), nullIf(any(o.name), ''), ''), ifNull(any(n.sku), ''), ifNull(any(n.name), ''), ifNull(any(n.category), ''), "
                    ."argMax(x.buy, x.d), argMax(x.sell, x.d), ifNull(argMax(p.name, x.d), '') FROM {$db}.xsrc_assortment AS x "
                    ."LEFT JOIN {$this->storeNames()} AS st ON st.ref_key = x.object_ref {$nameJoin('o', 'object_ref')} {$nameJoin('p', 'price_type_ref')} {$goodsJoin} "
                    .'GROUP BY x.object_ref, x.nom_ref',
                'checks' => [['пары объект — товар', 'uniqExact(object_ref, nom_ref)', 'count()']],
                'keys' => ['sku', 'warehouse'],
            ],

            // Квоты ассортимента: сколько позиций категории (и марки) положено магазину.
            'assortment_quotas' => [
                'columns' => 'date Date, warehouse String, category String, brand String, quota Float64, deviation_percent Float64',
                'storage' => 'ENGINE = MergeTree ORDER BY (warehouse, category, date)',
                'stage' => 'd Date, object_ref String, category_ref String, brand_ref String, quota Float64, deviation Float64',
                'stage_columns' => ['d', 'object_ref', 'category_ref', 'brand_ref', 'quota', 'deviation'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld13642RRef')} AS object_ref, {$ref('_Fld13641RRef')} AS category_ref, "
                    ."{$ref('_Fld13643RRef')} AS brand_ref, _Fld13644 AS quota, _Fld13645 AS deviation FROM {$r}_InfoRg13640 WHERE _Active = 0x01",
                'build' => "INSERT INTO {$db}.assortment_quotas_new (date, warehouse, category, brand, quota, deviation_percent) "
                    ."SELECT x.d, coalesce(nullIf(st.name, ''), nullIf(o.name, ''), ''), ifNull(c.name, ''), ifNull(b.name, ''), x.quota, x.deviation FROM {$db}.xsrc_assortment_quotas AS x "
                    ."LEFT JOIN {$this->storeNames()} AS st ON st.ref_key = x.object_ref {$nameJoin('o', 'object_ref')} {$nameJoin('c', 'category_ref')} {$nameJoin('b', 'brand_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['квота', 'sum(quota)', 'sum(quota)']],
                'keys' => ['warehouse'],
            ],

            // Сегменты номенклатуры: какой товар в какой подборке.
            'product_segments' => [
                'columns' => "segment String, {$goodsMart}",
                'storage' => 'ENGINE = MergeTree ORDER BY (segment, sku)',
                'stage' => 'seg_ref String, nom_ref String',
                'stage_columns' => ['seg_ref', 'nom_ref'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$ref('_Fld14653RRef')} AS seg_ref, {$ref('_Fld14654RRef')} AS nom_ref FROM {$r}_InfoRg14652",
                'build' => "INSERT INTO {$db}.product_segments_new (segment, sku, product_name, category) "
                    ."SELECT ifNull(sg.name, ''), {$goods} FROM {$db}.xsrc_product_segments AS x {$nameJoin('sg', 'seg_ref')} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()']],
                'keys' => ['sku'],
            ],

            // Действующие цены номенклатуры: цена, дата начала действия и объект ценообразования (магазин или вид цены).
            'current_prices' => [
                'columns' => "date Date, pricing_object String, {$goodsMart}, price Float64",
                'storage' => 'ENGINE = MergeTree ORDER BY (sku, pricing_object, date)',
                'stage' => 'd Date, object_ref String, nom_ref String, price Float64',
                'stage_columns' => ['d', 'object_ref', 'nom_ref', 'price'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld12908RRef')} AS object_ref, {$ref('_Fld12909RRef')} AS nom_ref, _Fld12911 AS price "
                    ."FROM {$r}_InfoRg12907 WHERE _Active = 0x01",
                'build' => "INSERT INTO {$db}.current_prices_new (date, pricing_object, sku, product_name, category, price) "
                    ."SELECT x.d, coalesce(nullIf(st.name, ''), nullIf(o.name, ''), ''), {$goods}, x.price FROM {$db}.xsrc_current_prices AS x "
                    ."LEFT JOIN {$this->storeNames()} AS st ON st.ref_key = x.object_ref {$nameJoin('o', 'object_ref')} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['цена', 'sum(price)', 'sum(price)']],
                'keys' => ['sku'],
            ],

            // Штрихкоды товаров.
            'barcodes' => [
                'columns' => "barcode String, {$goodsMart}",
                'storage' => 'ENGINE = MergeTree ORDER BY (barcode, sku)',
                'stage' => 'barcode String, nom_ref String',
                'stage_columns' => ['barcode', 'nom_ref'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT _Fld17734 AS barcode, {$ref('_Fld17735_RRRef')} AS nom_ref FROM {$r}_InfoRg17733",
                'build' => "INSERT INTO {$db}.barcodes_new (barcode, sku, product_name, category) SELECT x.barcode, {$goods} FROM {$db}.xsrc_barcodes AS x {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()']],
                'keys' => ['sku'],
            ],

            // Упаковки номенклатуры: вес, объём и сколько единиц в упаковке.
            'packaging' => [
                'columns' => "package String, {$goodsMart}, weight Float64, coefficient Float64, volume Float64",
                'storage' => 'ENGINE = MergeTree ORDER BY (sku, package)',
                'stage' => 'name String, nom_ref String, weight Float64, coefficient Float64, volume Float64',
                'stage_columns' => ['name', 'nom_ref', 'weight', 'coefficient', 'volume'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT _Description AS name, {$ref('_OwnerID_RRRef')} AS nom_ref, _Fld5126 AS weight, _Fld5128 AS coefficient, _Fld5129 AS volume "
                    ."FROM {$r}_Reference284 WHERE _Marked = 0x00",
                'build' => "INSERT INTO {$db}.packaging_new (package, sku, product_name, category, weight, coefficient, volume) "
                    ."SELECT x.name, {$goods}, x.weight, x.coefficient, x.volume FROM {$db}.xsrc_packaging AS x {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['вес', 'sum(weight)', 'sum(weight)']],
                'keys' => ['sku'],
            ],

            // Сборка товаров: что и в каком количестве собрано и из каких составляющих.
            'assembly' => [
                'columns' => 'date Date, document_id String, warehouse String, sku String, product_name String, produced_quantity Float64, component_sku String, component_name String, component_quantity Float64',
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, store_ref String, nom_ref String, produced Float64, comp_ref String, comp_quantity Float64',
                'stage_columns' => ['d', 'doc', 'store_ref', 'nom_ref', 'produced', 'comp_ref', 'comp_quantity'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld9145RRef')} AS store_ref, {$ref('d._Fld9147RRef')} AS nom_ref, "
                    ."d._Fld9149 AS produced, {$ref('t._Fld9158RRef')} AS comp_ref, t._Fld9160 AS comp_quantity FROM "
                    .$documentTable($r, 'Document407', 'Document407_VT9156')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.assembly_new (date, document_id, warehouse, sku, product_name, produced_quantity, component_sku, component_name, component_quantity) "
                    ."SELECT x.d, x.doc, {$store}, ifNull(n.sku, ''), ifNull(n.name, ''), x.produced, ifNull(c.sku, ''), ifNull(c.name, ''), x.comp_quantity FROM {$db}.xsrc_assembly AS x "
                    ."{$storeJoin} {$goodsJoin} LEFT JOIN {$this->goods()} AS c ON c.ref_key = x.comp_ref",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество составляющих', 'sum(comp_quantity)', 'sum(component_quantity)']],
                'keys' => ['sku', 'warehouse'],
            ],

            // Заказы на перемещение между магазинами: что и сколько заказано.
            'transfer_orders' => [
                'columns' => "date Date, document_id String, from_warehouse String, to_warehouse String, {$goodsMart}, quantity Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, from_warehouse, to_warehouse)',
                'stage' => 'd Date, doc String, from_store String, to_store String, nom_ref String, quantity Float64',
                'stage_columns' => ['d', 'doc', 'from_store', 'to_store', 'nom_ref', 'quantity'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld6328RRef')} AS from_store, {$ref('d._Fld6325RRef')} AS to_store, "
                    ."{$ref('t._Fld6334RRef')} AS nom_ref, t._Fld6336 AS quantity FROM "
                    .$documentTable($r, 'Document334', 'Document334_VT6332')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.transfer_orders_new (date, document_id, from_warehouse, to_warehouse, sku, product_name, category, quantity) "
                    ."SELECT x.d, x.doc, ifNull(fs.name, ''), ifNull(ts.name, ''), {$goods}, x.quantity FROM {$db}.xsrc_transfer_orders AS x "
                    ."LEFT JOIN {$this->storeNames()} AS fs ON fs.ref_key = x.from_store LEFT JOIN {$this->storeNames()} AS ts ON ts.ref_key = x.to_store {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)']],
                'keys' => ['sku'],
            ],

            // Ордера на перемещение товаров: по складам-отправителям и получателям, с ценой и суммой.
            'warehouse_orders' => [
                'columns' => "date Date, document_id String, warehouse String, from_warehouse String, to_warehouse String, {$goodsMart}, quantity Float64, price Float64, amount Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse)',
                'stage' => 'd Date, doc String, store_ref String, from_wh String, to_wh String, nom_ref String, quantity Float64, price Float64, amount Float64',
                'stage_columns' => ['d', 'doc', 'store_ref', 'from_wh', 'to_wh', 'nom_ref', 'quantity', 'price', 'amount'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld7497RRef')} AS store_ref, {$ref('d._Fld7500RRef')} AS from_wh, "
                    ."{$ref('d._Fld7501RRef')} AS to_wh, {$ref('t._Fld7511RRef')} AS nom_ref, t._Fld7509 AS quantity, t._Fld7516 AS price, t._Fld7517 AS amount FROM "
                    .$documentTable($r, 'Document367', 'Document367_VT7507')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.warehouse_orders_new (date, document_id, warehouse, from_warehouse, to_warehouse, sku, product_name, category, quantity, price, amount) "
                    ."SELECT x.d, x.doc, {$store}, ifNull(fw.name, ''), ifNull(tw.name, ''), {$goods}, x.quantity, x.price, x.amount FROM {$db}.xsrc_warehouse_orders AS x "
                    ."{$storeJoin} LEFT JOIN {$db}.xsrc_warehouses AS fw ON fw.ref = x.from_wh LEFT JOIN {$db}.xsrc_warehouses AS tw ON tw.ref = x.to_wh {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['sku', 'warehouse'],
            ],

            // Графики работы магазинов: рабочий ли день у магазина.
            'store_schedules' => [
                'columns' => 'date Date, warehouse String, working_day UInt8',
                'storage' => $byMonth,
                'stage' => 'd Date, store_ref String, working Float64',
                'stage_columns' => ['d', 'store_ref', 'working'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Fld12717')} AS d, {$ref('_Fld12715RRef')} AS store_ref, _Fld12722 AS working FROM {$r}_InfoRg12714 WHERE ".$period('_Fld12717', $from, $to),
                'build' => "INSERT INTO {$db}.store_schedules_new (date, warehouse, working_day) SELECT x.d, {$store}, if(x.working > 0, 1, 0) FROM {$db}.xsrc_store_schedules AS x {$storeJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['рабочие дни', 'sum(working > 0)', 'sum(working_day)']],
                'keys' => ['warehouse'],
            ],

            // Оплаты контрагентам с расчётного счёта (бухгалтерская база): платёжные документы со строками по договорам.
            'supplier_payments' => [
                'columns' => 'date Date, document_id String, supplier String, contract String, payment_amount Float64, settlement_amount Float64, vat Float64, purpose String',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, supplier)',
                'stage' => 'd Date, doc String, sup_ref String, contract_ref String, payment Float64, settlement Float64, vat Float64, purpose String',
                'stage_columns' => ['d', 'doc', 'sup_ref', 'contract_ref', 'payment', 'settlement', 'vat', 'purpose'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld32442_RRRef')} AS sup_ref, {$ref('t._Fld32487RRef')} AS contract_ref, "
                    .'t._Fld32490 AS payment, t._Fld32492 AS settlement, t._Fld32494 AS vat, d._Fld32452 AS purpose FROM '
                    .$documentTable($a, 'Document1046', 'Document1046_VT32485')
                    .' WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.supplier_payments_new (date, document_id, supplier, contract, payment_amount, settlement_amount, vat, purpose) "
                    ."SELECT x.d, x.doc, ifNull(sp.name, ''), ifNull(k.name, ''), x.payment, x.settlement, x.vat, x.purpose FROM {$db}.xsrc_supplier_payments AS x "
                    ."{$supplierJoin} {$nameJoin('k', 'contract_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['сумма платежей', 'sum(payment)', 'sum(payment_amount)'], ['сумма взаиморасчётов', 'sum(settlement)', 'sum(settlement_amount)'], ['НДС', 'sum(vat)', 'sum(vat)']],
                'keys' => ['supplier'],
            ],

            // Договоры с контрагентами: срок оплаты, срок действия, сумма, закрыт ли.
            'contracts' => [
                'columns' => 'ref_key String, supplier String, name String, number String, contract_date Nullable(Date), valid_until Nullable(Date), payment_term_set UInt8, payment_term_days Float64, closed UInt8, amount Float64',
                'storage' => 'ENGINE = MergeTree ORDER BY (supplier, ref_key)',
                'stage' => 'ref String, sup_ref String, name String, number String, contract_date String, valid_until String, term_set UInt8, term_days Float64, closed UInt8, amount Float64',
                'stage_columns' => ['ref', 'sup_ref', 'name', 'number', 'contract_date', 'valid_until', 'term_set', 'term_days', 'closed', 'amount'],
                'chunk' => 'once',
                'windowed' => false,
                'date_column' => null,
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$ref('_IDRRef')} AS ref, {$ref('_OwnerIDRRef')} AS sup_ref, _Description AS name, _Fld4336 AS number, "
                    ."{$dateOrEmpty('_Fld4335')} AS contract_date, {$dateOrEmpty('_Fld4337')} AS valid_until, CASE WHEN _Fld4338 = 0x01 THEN 1 ELSE 0 END AS term_set, "
                    ."_Fld4339 AS term_days, CASE WHEN _Fld4383 = 0x01 THEN 1 ELSE 0 END AS closed, _Fld4379 AS amount FROM {$a}_Reference159 WHERE _Marked = 0x00",
                'build' => "INSERT INTO {$db}.contracts_new (ref_key, supplier, name, number, contract_date, valid_until, payment_term_set, payment_term_days, closed, amount) "
                    ."SELECT x.ref, ifNull(sp.name, ''), x.name, x.number, toDateOrNull(x.contract_date), toDateOrNull(x.valid_until), x.term_set, x.term_days, x.closed, x.amount "
                    ."FROM {$db}.xsrc_contracts AS x {$supplierJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['срок оплаты', 'sum(term_days)', 'sum(payment_term_days)'], ['сумма', 'sum(amount)', 'sum(amount)']],
                'keys' => ['supplier'],
            ],

            // Списания товаров по бухгалтерской базе: документ, склад, товар, количество и сумма.
            'accounting_writeoffs' => [
                'columns' => "date Date, document_id String, warehouse String, reason String, {$goodsMart}, quantity Float64, price Float64, amount Float64, cost Float64",
                'storage' => $byMonth,
                'stage' => 'd Date, doc String, wh_ref String, reason String, nom_ref String, quantity Float64, price Float64, amount Float64, cost Float64',
                'stage_columns' => ['d', 'doc', 'wh_ref', 'reason', 'nom_ref', 'quantity', 'price', 'amount', 'cost'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d._Fld32549RRef')} AS wh_ref, d._Fld32552 AS reason, "
                    ."{$ref('t._Fld32565RRef')} AS nom_ref, t._Fld32569 AS quantity, t._Fld32570 AS price, t._Fld32571 AS amount, t._Fld32578 AS cost "
                    ."FROM {$a}_Document1047_VT32563X1 AS t JOIN {$a}_Document1047X1 AS d ON d._IDRRef = t._Document1047_IDRRef "
                    .'WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
                'build' => "INSERT INTO {$db}.accounting_writeoffs_new (date, document_id, warehouse, reason, sku, product_name, category, quantity, price, amount, cost) "
                    ."SELECT x.d, x.doc, ifNull(aw.name, ''), x.reason, {$goods}, x.quantity, x.price, x.amount, x.cost FROM {$db}.xsrc_accounting_writeoffs AS x "
                    ."{$accWhJoin} {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'], ['количество', 'sum(quantity)', 'sum(quantity)'], ['сумма', 'sum(amount)', 'sum(amount)'], ['себестоимость', 'sum(cost)', 'sum(cost)']],
                'keys' => ['sku', 'warehouse'],
                'virtual' => ['quantity', 'amount'],
            ],

            // Книга продаж НДС: покупатель, вид операции, сумма без НДС и налог.
            'vat_sales_book' => [
                'columns' => 'date Date, buyer String, operation_code String, amount_without_vat Float64, vat Float64',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, buyer)',
                'stage' => 'd Date, buyer_ref String, op_code String, amount Float64, vat Float64',
                'stage_columns' => ['d', 'buyer_ref', 'op_code', 'amount', 'vat'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_Fld54775RRef')} AS buyer_ref, _Fld54792 AS op_code, _Fld54788 AS amount, _Fld54789 AS vat "
                    ."FROM {$a}_AccumRg54773 WHERE ".$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.vat_sales_book_new (date, buyer, operation_code, amount_without_vat, vat) "
                    ."SELECT x.d, ifNull(b.name, ''), x.op_code, x.amount, x.vat FROM {$db}.xsrc_vat_sales_book AS x LEFT JOIN {$db}.xsrc_suppliers AS b ON b.ref = x.buyer_ref",
                'checks' => [['строки', 'count()', 'count()'], ['сумма без НДС', 'sum(amount)', 'sum(amount_without_vat)'], ['НДС', 'sum(vat)', 'sum(vat)']],
                'keys' => [],
            ],

            // Возвраты товаров по бухгалтерскому регистру: товар и количество по датам.
            'accounting_returns' => [
                'columns' => "date Date, movement String, {$goodsMart}, quantity Float64",
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, sku, movement)',
                'stage' => 'd Date, recorder_type UInt32, nom_ref String, quantity Float64',
                'stage_columns' => ['d', 'recorder_type', 'nom_ref', 'quantity'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, CONVERT(int, _RecorderTRef) AS recorder_type, {$ref('_Fld53966RRef')} AS nom_ref, _Fld53970 AS quantity "
                    ."FROM {$a}_AccumRg53964 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to),
                'build' => "INSERT INTO {$db}.accounting_returns_new (date, movement, sku, product_name, category, quantity) "
                    ."SELECT x.d, if(x.recorder_type = 777, 'Возврат от покупателя', 'Не определено'), {$goods}, x.quantity FROM {$db}.xsrc_accounting_returns AS x {$goodsJoin}",
                'checks' => [['строки', 'count()', 'count()'], ['количество', 'sum(quantity)', 'sum(quantity)']],
                'keys' => ['sku'],
            ],

            // Главная книга (хозрасчётный регистр бухгалтерской базы, физическая таблица _AccRg38156X1): обороты по парам счетов
            // за день, по организациям и подразделениям — сумма и число проводок. Строк в регистре за месяц около восьми миллионов,
            // поэтому суммируется на стороне 1С. Содержание проводок и субконто не выгружаются: в них встречаются имена людей и номера документов.
            'ledger' => [
                'columns' => 'date Date, debit_account String, debit_account_name String, credit_account String, credit_account_name String, organization String, department String, amount Float64, quantity_debit Float64, quantity_credit Float64, entries UInt32',
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, debit_account, credit_account)',
                'stage' => 'd Date, dt_ref String, ct_ref String, org_ref String, dept_ref String, amount Float64, qty_dt Float64, qty_ct Float64, entries UInt32',
                'stage_columns' => ['d', 'dt_ref', 'ct_ref', 'org_ref', 'dept_ref', 'amount', 'qty_dt', 'qty_ct', 'entries'],
                'chunk' => 'month',
                'date_column' => 'd',
                'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('_Period')} AS d, {$ref('_AccountDtRRef')} AS dt_ref, {$ref('_AccountCtRRef')} AS ct_ref, {$ref('_Fld38157RRef')} AS org_ref, "
                    ."{$ref('_Fld38159DtRRef')} AS dept_ref, SUM(_Fld38160) AS amount, SUM(_Fld38162Dt) AS qty_dt, SUM(_Fld38162Ct) AS qty_ct, COUNT(*) AS entries "
                    ."FROM {$a}_AccRg38156X1 WHERE _Active = 0x01 AND ".$period('_Period', $from, $to)
                    ." GROUP BY {$day('_Period')}, _AccountDtRRef, _AccountCtRRef, _Fld38157RRef, _Fld38159DtRRef",
                'build' => "INSERT INTO {$db}.ledger_new (date, debit_account, debit_account_name, credit_account, credit_account_name, organization, department, amount, quantity_debit, quantity_credit, entries) "
                    ."SELECT x.d, ifNull(da.code, ''), trim(concat(ifNull(da.code, ''), ' ', ifNull(da.name, ''))), ifNull(ca.code, ''), trim(concat(ifNull(ca.code, ''), ' ', ifNull(ca.name, ''))), ifNull(o.name, ''), ifNull(dp.name, ''), x.amount, x.qty_dt, x.qty_ct, x.entries "
                    ."FROM {$db}.xsrc_ledger AS x LEFT JOIN {$db}.xsrc_accounts AS da ON da.ref = x.dt_ref LEFT JOIN {$db}.xsrc_accounts AS ca ON ca.ref = x.ct_ref "
                    ."{$nameJoin('o', 'org_ref')} {$nameJoin('dp', 'dept_ref')}",
                'checks' => [['строки', 'count()', 'count()'], ['проводок', 'sum(entries)', 'sum(entries)'], ['сумма', 'sum(amount)', 'sum(amount)'], ['количество по дебету', 'sum(qty_dt)', 'sum(quantity_debit)'], ['количество по кредиту', 'sum(qty_ct)', 'sum(quantity_credit)']],
                'keys' => [],
            ],
            ...MartDetails::definitions($db, $r, $a, $this->goods(), $this->storeNames(), $period),
        ];
    }

    /**
     * Описание набора по документу бухгалтерской базы «шапка + строки товаров» с поставщиком и складом.
     *
     * @param  array{wh: string, sup: string}  $header
     * @param  array{nom: string, quantity: string, price: string, amount: string, retail_amount: string}  $line
     * @return array<string, mixed>
     */
    private function documentSupply(
        string $entity,
        string $prefix,
        string $headerTable,
        string $linesTable,
        callable $day,
        callable $ref,
        callable $period,
        array $header,
        array $line,
    ): array {
        $db = $this->database();
        $goods = "ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, '')";

        return [
            'columns' => 'date Date, document_id String, warehouse String, supplier String, sku String, product_name String, category String, '
                .'quantity Float64, price Float64, amount Float64, retail_amount Float64',
            'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, supplier, warehouse)',
            'stage' => 'd Date, doc String, wh_ref String, sup_ref String, nom_ref String, quantity Float64, price Float64, amount Float64, retail_amount Float64',
            'stage_columns' => ['d', 'doc', 'wh_ref', 'sup_ref', 'nom_ref', 'quantity', 'price', 'amount', 'retail_amount'],
            'chunk' => 'month',
            'date_column' => 'd',
            'query' => fn (DateTimeImmutable $from, DateTimeImmutable $to): string => "SELECT {$day('d._Date_Time')} AS d, d._Number AS doc, {$ref('d.'.$header['wh'])} AS wh_ref, "
                ."{$ref('d.'.$header['sup'])} AS sup_ref, {$ref('t.'.$line['nom'])} AS nom_ref, t.{$line['quantity']} AS quantity, t.{$line['price']} AS price, "
                ."t.{$line['amount']} AS amount, t.{$line['retail_amount']} AS retail_amount FROM {$prefix}_{$linesTable} AS t "
                ."JOIN {$prefix}_{$headerTable} AS d ON d._IDRRef = t._{$headerTable}_IDRRef "
                .'WHERE d._Posted = 0x01 AND d._Marked = 0x00 AND '.$period('d._Date_Time', $from, $to),
            'build' => "INSERT INTO {$db}.{$entity}_new (date, document_id, warehouse, supplier, sku, product_name, category, quantity, price, amount, retail_amount) "
                ."SELECT x.d, x.doc, ifNull(aw.name, ''), ifNull(sp.name, ''), {$goods}, x.quantity, x.price, x.amount, x.retail_amount FROM {$db}.xsrc_{$entity} AS x "
                ."LEFT JOIN {$db}.xsrc_acc_warehouses AS aw ON aw.ref = x.wh_ref LEFT JOIN {$db}.xsrc_suppliers AS sp ON sp.ref = x.sup_ref "
                ."LEFT JOIN {$this->goods()} AS n ON n.ref_key = x.nom_ref",
            'checks' => [
                ['строки', 'count()', 'count()'],
                ['документы', 'uniqExact(doc)', 'uniqExact(document_id)'],
                ['количество', 'sum(quantity)', 'sum(quantity)'],
                ['сумма', 'sum(amount)', 'sum(amount)'],
            ],
            'keys' => ['sku', 'warehouse', 'supplier'],
        ];
    }

    /**
     * Запрос справочника: контрагенты и склады бухгалтерской базы, склады розничной.
     */
    public function dictionaryQuery(string $table): string
    {
        $ref = static fn (string $column): string => "CONVERT(varchar(36), CONVERT(uniqueidentifier, {$column}))";

        return match ($table) {
            'xsrc_suppliers' => "SELECT {$ref('_IDRRef')} AS ref, _Code AS code, _Description AS name, "
                .'CASE WHEN _Folder = 0x01 THEN 1 ELSE 0 END AS is_group, CASE WHEN _Marked = 0x01 THEN 1 ELSE 0 END AS is_deleted '
                ."FROM {$this->accounting()}_Reference285",
            'xsrc_acc_warehouses' => "SELECT {$ref('_IDRRef')} AS ref, _Description AS name FROM {$this->accounting()}_Reference562X1",
            'xsrc_warehouses' => sprintf(
                'SELECT CONVERT(varchar(36), Ссылка) AS ref, Наименование AS name, CONVERT(varchar(36), Магазин_Ссылка) AS store_ref FROM %s.Справочник_Склады',
                $this->schema(),
            ),
            // Названия из справочников обеих баз одним списком: ссылки уникальны между справочниками.
            'xsrc_names' => $this->namesQuery(),
            'xsrc_accounts' => 'SELECT CONVERT(varchar(36), Ссылка) AS ref, Код AS code, Наименование AS name FROM raw_buh.ПланСчетов_Хозрасчетный',
            default => throw new InvalidArgumentException("Нет справочника «{$table}»."),
        };
    }

    /**
     * Названия кассовых столов, статей движения денег, сегментов, видов цен, категорий, марок, организаций и договоров.
     */
    private function namesQuery(): string
    {
        $ref = static fn (string $column): string => "CONVERT(varchar(36), CONVERT(uniqueidentifier, {$column}))";
        $parts = [];

        foreach ([[$this->retail(), [124, 259, 242, 88, 268, 267, 151, 302, 294]], [$this->accounting(), [378, 462, 159]]] as [$prefix, $tables]) {
            foreach ($tables as $number) {
                $parts[] = "SELECT {$ref('_IDRRef')} AS ref, _Description AS name FROM {$prefix}_Reference{$number}";
            }
        }

        return implode(' UNION ALL ', $parts);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{0: int, 1: list<string>}
     */
    private function loadEntity(OneCSetting $settings, string $entity, array $definition, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $db = $this->database();
        $stage = "xsrc_{$entity}";

        $chunks = match ($definition['chunk']) {
            'month' => $this->months($from, $to),
            'dictionary' => [],
            default => [[$from, $to]],
        };

        foreach ($chunks as [$start, $end]) {
            $discard = $definition['date_column'] === null
                ? null
                : sprintf("%s >= '%s' AND %s <= '%s'", $definition['date_column'], $start->format('Y-m-d'), $definition['date_column'], $end->format('Y-m-d'));

            $count = $this->stageChunk($settings, $stage, $definition['stage_columns'], ($definition['query'])($start, $end), $discard);
            $this->say(sprintf('  %s — %s: %s строк', $start->format('Y-m-d'), $end->format('Y-m-d'), number_format($count, 0, ',', ' ')));
        }

        // Условные остатки собственного производства в набор не берутся: они искажают любые суммы и количества.
        $virtual = $definition['virtual'] ?? [];
        $stageRows = "{$db}.{$stage}";
        $build = $definition['build'];
        $virtualLines = 0;

        if ($virtual !== []) {
            $virtualIn = static fn (string $prefix): string => implode(' OR ', array_map(
                static fn (string $column): string => str_starts_with($column, 'amount')
                    ? sprintf('abs(%s%s) >= %d', $prefix, $column, self::VIRTUAL_AMOUNT_FROM)
                    : sprintf('(abs(%1$s%2$s) >= %3$d OR abs(%1$s%2$s) BETWEEN %4$d AND %5$d)', $prefix, $column, self::VIRTUAL_QUANTITY_FROM, self::VIRTUAL_BAND_FROM, self::VIRTUAL_BAND_TO),
                $virtual,
            ));

            $virtualLines = (int) ($this->one("SELECT count() AS c FROM {$stageRows} WHERE ".$virtualIn(''))['c'] ?? 0);
            $build .= ' WHERE NOT ('.$virtualIn('x.').')';
            $stageRows = "(SELECT * FROM {$stageRows} WHERE NOT (".$virtualIn('').'))';
        }

        $this->clickHouse->command($build);

        $stageExpressions = [];
        $builtExpressions = [];

        foreach ($definition['checks'] as $index => [, $onStage, $onBuilt]) {
            $stageExpressions[] = "{$onStage} AS c{$index}";
            $builtExpressions[] = "{$onBuilt} AS c{$index}";
        }

        $keyCounts = [];

        foreach ($definition['keys'] as $key) {
            $keyCounts[] = match ($key) {
                'sku' => "countIf(sku = '') AS without_sku",
                'warehouse' => "countIf(warehouse = '') AS without_warehouse",
                'supplier' => "countIf(supplier = '') AS without_supplier",
            };
        }

        $staged = $this->one(sprintf('SELECT %s FROM %s', implode(', ', $stageExpressions), $stageRows));
        $built = $this->one(sprintf('SELECT %s FROM %s.%s_new', implode(', ', [...$builtExpressions, ...$keyCounts]), $db, $entity));

        foreach ($definition['checks'] as $index => [$label]) {
            $name = "{$entity}, {$label}";
            $isCount = in_array($label, ['строки', 'документы', 'записей регистра', 'без названия'], true);

            $isCount
                ? $this->assertSame($name, (int) $staged["c{$index}"], (int) $built["c{$index}"])
                : $this->assertClose($name, (float) $staged["c{$index}"], (float) $built["c{$index}"]);
        }

        $rows = (int) $built['c0'];
        $warnings = $this->unmatched($entity, $built, $rows);

        if ($virtualLines > 0) {
            $warnings[] = sprintf(
                '%s: %s строк не загружено — это условные остатки товаров собственного производства (количество от %s или %s–%s, сумма строки от %s), а не товар',
                $entity,
                number_format($virtualLines, 0, ',', ' '),
                number_format(self::VIRTUAL_QUANTITY_FROM, 0, ',', ' '),
                number_format(self::VIRTUAL_BAND_FROM, 0, ',', ' '),
                number_format(self::VIRTUAL_BAND_TO, 0, ',', ' '),
                number_format(self::VIRTUAL_AMOUNT_FROM, 0, ',', ' '),
            );
        }

        return [$rows, $warnings];
    }

    /**
     * Строки, для которых не нашёлся товар, склад или поставщик в справочниках.
     *
     * @param  array<string, mixed>  $built
     * @return list<string>
     */
    private function unmatched(string $entity, array $built, int $rows): array
    {
        $warnings = [];

        foreach (['without_sku' => 'товар не найден в номенклатуре', 'without_warehouse' => 'склад или магазин не найден', 'without_supplier' => 'поставщик не найден'] as $key => $reason) {
            $count = (int) ($built[$key] ?? 0);

            if ($count > 0) {
                $warnings[] = sprintf('%s: %s строк, где %s (%.1f%%)', $entity, number_format($count, 0, ',', ' '), $reason, 100 * $count / max(1, $rows));
            }
        }

        return $warnings;
    }

    /**
     * Названия магазинов — из действующей таблицы витрины: чат называет склады так же.
     */
    private function storeNames(): string
    {
        return sprintf('(SELECT ref_key, any(name) AS name FROM %s.stores GROUP BY ref_key)', $this->database());
    }

    /**
     * Товары — из действующей номенклатуры витрины, по одной записи на ссылку.
     */
    private function goods(): string
    {
        return sprintf('(SELECT ref_key, any(sku) AS sku, any(name) AS name, any(category) AS category, any(unit) AS unit FROM %s.nomenclature GROUP BY ref_key)', $this->database());
    }

    /**
     * Месяцы окна: границы каждого куска не выходят за окно.
     *
     * @return list<array{0: DateTimeImmutable, 1: DateTimeImmutable}>
     */
    private function months(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $chunks = [];

        for ($start = $from; $start <= $to;) {
            $end = min($start->modify('last day of this month'), $to);
            $chunks[] = [$start, $end];
            $start = $end->modify('+1 day');
        }

        return $chunks;
    }

    /**
     * Прочитать кусок потоком в промежуточную таблицу; при обрыве соединения — прочитать заново.
     *
     * @param  list<string>  $columns
     */
    private function stageChunk(OneCSetting $settings, string $table, array $columns, string $sql, ?string $discardWhere): int
    {
        $attempts = count($this->retryPauses) + 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                $count = 0;

                foreach ($this->source->stream($settings, $sql, 50000) as $batch) {
                    $count += $this->clickHouse->insertTsv($table, $columns, array_map($this->clean(...), $batch));
                }

                return $count;
            } catch (PDOException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }

                $db = $this->database();
                $this->clickHouse->command($discardWhere === null
                    ? "TRUNCATE TABLE {$db}.{$table}"
                    : "ALTER TABLE {$db}.{$table} DELETE WHERE {$discardWhere} SETTINGS mutations_sync = 1");

                $pause = $this->retryPauses[$attempt - 1];
                $this->say(sprintf('  соединение с источником оборвалось, повтор через %d с (%d из %d)', $pause, $attempt, $attempts - 1));
                sleep($pause);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function clean(array $row): array
    {
        return array_map(static fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $row);
    }

    private function prepareShadow(string $table): void
    {
        $db = $this->database();

        $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.{$table}_new");
        $this->clickHouse->command("CREATE TABLE {$db}.{$table}_new AS {$db}.{$table}");
    }

    private function swap(string $table): void
    {
        $db = $this->database();

        $this->clickHouse->command("EXCHANGE TABLES {$db}.{$table}_new AND {$db}.{$table}");
        $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.{$table}_new");
    }

    private function createDictionaryStage(): void
    {
        $db = $this->database();

        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_suppliers (ref String, code String, name String, is_group UInt8, is_deleted UInt8) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_acc_warehouses (ref String, name String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_warehouses (ref String, name String, store_ref String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_names (ref String, name String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_accounts (ref String, code String, name String) ENGINE = MergeTree ORDER BY ref");
    }

    private function createEntityStage(string $entity, string $columns): void
    {
        $db = $this->database();

        $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.xsrc_{$entity}");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_{$entity} ({$columns}) ENGINE = MergeTree ORDER BY tuple()");
    }

    private function dropStage(): void
    {
        $db = $this->database();

        foreach (array_keys(self::DICTIONARIES) as $table) {
            $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.{$table}");
        }

        foreach (self::ENTITIES as $entity) {
            $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.xsrc_{$entity}");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function one(string $sql): array
    {
        $row = $this->clickHouse->query($sql)[0] ?? [];

        // Пустой ответ — не «ноль», а сбой запроса: сверять нечем, и идти дальше нельзя.
        if ($row === []) {
            throw new RuntimeException('Сверка не выполнена: витрина не ответила на проверочный запрос. Прежняя таблица не тронута.');
        }

        return $row;
    }

    private function assertSame(string $what, int $staged, int $built): void
    {
        if ($staged !== $built) {
            throw new RuntimeException(sprintf('Сверка не сошлась (%s): прочитано %d, собрано %d. Прежняя таблица не тронута.', $what, $staged, $built));
        }
    }

    private function assertClose(string $what, float $staged, float $built): void
    {
        if (abs($staged - $built) > max(self::TOLERANCE, abs($staged) * 1e-9)) {
            throw new RuntimeException(sprintf('Сверка не сошлась (%s): прочитано %s, собрано %s. Прежняя таблица не тронута.', $what, $staged, $built));
        }
    }

    private function say(string $message): void
    {
        ($this->log)($message);
    }

    private function retail(): string
    {
        return $this->safePrefix((string) config('one-c-exchange.sqlserver_retail.supply.retail_prefix', ''));
    }

    private function accounting(): string
    {
        return $this->safePrefix((string) config('one-c-exchange.sqlserver_retail.supply.accounting_prefix', ''));
    }

    private function safePrefix(string $prefix): string
    {
        if (preg_match('/^[\[\]A-Za-z0-9_.\-]+\.$/', $prefix) !== 1) {
            throw new InvalidArgumentException("Недопустимый префикс таблиц «{$prefix}».");
        }

        return $prefix;
    }

    private function schema(): string
    {
        $schema = (string) config('one-c-exchange.sqlserver_retail.schema', 'raw_roz');

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя схемы «{$schema}».");
        }

        return $schema;
    }

    /**
     * Дата в том виде, в каком её хранит 1С: со сдвигом лет.
     */
    private function shifted(DateTimeImmutable $date): string
    {
        $offset = (int) config('one-c-exchange.sqlserver_retail.year_offset', 2000);

        return $date->modify(sprintf('+%d years', $offset))->format('Y-m-d');
    }

    private function database(): string
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $database) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя базы витрины «{$database}».");
        }

        return $database;
    }
}
