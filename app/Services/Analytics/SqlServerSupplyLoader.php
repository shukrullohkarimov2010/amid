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
    ): array {
        $this->log = $log ?? static function (string $message): void {};

        if ($days < 1 || $days > 400) {
            throw new InvalidArgumentException('Окно должно быть от 1 до 400 дней.');
        }

        $entities = array_values(array_unique($entities));

        if ($entities === [] || array_diff($entities, self::ENTITIES) !== []) {
            throw new InvalidArgumentException('Грузить можно: '.implode(', ', self::ENTITIES).'.');
        }

        $started = microtime(true);
        $to = $today->setTime(0, 0);
        $from = $to->modify(sprintf('-%d days', $days - 1));
        $definitions = $this->definitions();

        $this->dropStage();
        $this->createDictionaryStage();

        $rows = [];
        $warnings = [];

        try {
            foreach (self::DICTIONARIES as $table => $columns) {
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
                    [$entityRows, $entityWarnings] = $this->loadEntity($settings, $entity, $definition, $from, $to);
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
            $this->dropStage();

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
            default => throw new InvalidArgumentException("Нет справочника «{$table}»."),
        };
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
        return sprintf('(SELECT ref_key, any(sku) AS sku, any(name) AS name, any(category) AS category FROM %s.nomenclature GROUP BY ref_key)', $this->database());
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
