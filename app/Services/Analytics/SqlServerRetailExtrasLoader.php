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
 * Выгрузка «остального» из розничной базы 1С на MS SQL Server за окно в месяцах.
 *
 * Чеки и текущие остатки грузит SqlServerRetailLoader. Здесь — то, что в витрине
 * прежде отсутствовало, и поэтому чат на такие вопросы отказывал:
 *
 *  - writeoffs        — списания: брак, просрочка, порча, внутренние нужды;
 *  - cost_history     — себестоимость единицы по магазинам и месяцам;
 *  - price_history    — записи регистра цен (виды цен без названий — см. AnalyticsSchema);
 *  - stock_movements  — приход и расход товара по дням: из них собирается история остатков.
 *
 * Каждая таблица собирается рядом с действующей, сверяется с прочитанным и подменяется
 * одной операцией. Ошибка одной таблицы остальные и прежнюю витрину не портит. Источник
 * читается только читающими запросами через общий сторож. Действующие таблицы продаж,
 * остатков, номенклатуры и магазинов здесь не изменяются — они лишь читаются для названий.
 */
final class SqlServerRetailExtrasLoader
{
    use KeepsMartHistory;

    public const ENTITY_WRITEOFFS = 'writeoffs';

    public const ENTITY_COST_HISTORY = 'cost_history';

    public const ENTITY_PRICE_HISTORY = 'price_history';

    public const ENTITY_STOCK_MOVEMENTS = 'stock_movements';

    public const ENTITIES = [
        self::ENTITY_WRITEOFFS,
        self::ENTITY_COST_HISTORY,
        self::ENTITY_PRICE_HISTORY,
        self::ENTITY_STOCK_MOVEMENTS,
    ];

    /** Тип документа-регистратора движений, который сверкой по числу документов признан списанием. */
    public const WRITEOFF_DOCUMENT_TYPE = '000001A0';

    /** Движение от такого количества — условный остаток собственного производства, а не товар. */
    private const VIRTUAL_QUANTITY_FROM = 90000;

    /** Допуск сверки сумм: ошибка округления при сложении дробных чисел. */
    private const TOLERANCE = 0.01;

    private const STAGE_TABLES = ['xsrc_warehouses', 'xsrc_operations', 'xsrc_writeoffs', 'xsrc_cost', 'xsrc_prices', 'xsrc_movements'];

    private const WAREHOUSE_COLUMNS = ['ref', 'name', 'store_ref'];

    private const OPERATION_COLUMNS = ['ref', 'name'];

    private const WRITEOFF_COLUMNS = ['wo_day', 'doc', 'store_ref', 'wh_ref', 'op_ref', 'nom_ref', 'reason', 'quantity', 'amount'];

    private const COST_COLUMNS = ['cost_day', 'store_ref', 'nom_ref', 'cost'];

    private const PRICE_COLUMNS = ['price_day', 'price_ts', 'type_ref', 'nom_ref', 'price'];

    private const MOVEMENT_COLUMNS = ['mv_day', 'wh_ref', 'nom_ref', 'doc_type', 'received', 'issued', 'lines', 'is_virtual'];

    /**
     * Описание таблиц витрины: столбцы и устройство хранения. Создаются, если их ещё нет.
     *
     * @var array<string, array{columns: string, storage: string}>
     */
    private const TABLES = [
        self::ENTITY_WRITEOFFS => [
            'columns' => 'date Date, document_id String, warehouse String, sku String, product_name String, category String, '
                .'operation String, reason String, quantity Float64, amount Float64',
            'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, sku)',
        ],
        self::ENTITY_COST_HISTORY => [
            'columns' => 'date Date, warehouse String, sku String, product_name String, category String, unit_cost Float64',
            'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, sku)',
        ],
        self::ENTITY_PRICE_HISTORY => [
            'columns' => 'date Date, changed_at DateTime, price_type String, sku String, product_name String, category String, price Float64',
            'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, sku, price_type)',
        ],
        self::ENTITY_STOCK_MOVEMENTS => [
            'columns' => 'date Date, warehouse String, sku String, product_name String, category String, document_type String, '
                .'received Float64, issued Float64, lines UInt32',
            'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY (date, warehouse, sku)',
        ],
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
     * @return array{
     *     from: string,
     *     to: string,
     *     rows: array<string, int>,
     *     stats: array<string, int|float|string>,
     *     warnings: list<string>,
     *     seconds: float
     * }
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

        $this->createStage();

        $rows = [];
        $stats = [];
        $warnings = [];

        try {
            $this->stageDictionaries($settings, $entities);

            foreach ($entities as $entity) {
                $this->say(sprintf('== %s', $entity));
                $this->clickHouse->command(sprintf('CREATE TABLE IF NOT EXISTS %s.%s (%s) %s', $this->database(), $entity, self::TABLES[$entity]['columns'], self::TABLES[$entity]['storage']));
                $this->prepareShadow($entity);

                $start = $preserveHistory ? $this->historyStart($entity, $from, $to) : $from;

                [$entityRows, $entityStats, $entityWarnings] = match ($entity) {
                    self::ENTITY_WRITEOFFS => $this->loadWriteoffs($settings, $start, $to),
                    self::ENTITY_COST_HISTORY => $this->loadCostHistory($settings, $start, $to),
                    self::ENTITY_PRICE_HISTORY => $this->loadPriceHistory($settings, $start, $to),
                    self::ENTITY_STOCK_MOVEMENTS => $this->loadStockMovements($settings, $start, $to),
                };

                if ($preserveHistory) {
                    // Себестоимость читается с первого числа месяца начала окна: с того же дня она и заменяется.
                    $replacedFrom = $entity === self::ENTITY_COST_HISTORY ? $start->modify('first day of this month') : $start;
                    $kept = $this->keepHistory($entity, $replacedFrom, $entityRows);
                    $this->say(sprintf('  сохранено прежних строк: %s', number_format($kept, 0, ',', ' ')));
                }

                $this->swap($entity);
                $this->say(sprintf('  %s подменена: %s строк', $entity, number_format($entityRows, 0, ',', ' ')));

                $rows[$entity] = $entityRows;
                $stats = [...$stats, ...$entityStats];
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
            'stats' => $stats,
            'warnings' => $warnings,
            'seconds' => round(microtime(true) - $started, 1),
        ];
    }

    /**
     * Склады с магазином, которому они принадлежат (название остатка и движения — магазин).
     */
    public function warehousesQuery(): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(36), Ссылка) AS ref, Наименование AS name, '
            .'CONVERT(varchar(36), Магазин_Ссылка) AS store_ref FROM %s.Справочник_Склады',
            $this->schema(),
        );
    }

    /**
     * Виды хозяйственных операций: по ним у списания читается его вид.
     */
    public function operationsQuery(): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(36), Ссылка) AS ref, Наименование AS name FROM %s.Справочник_АналитикаХозяйственныхОпераций',
            $this->schema(),
        );
    }

    /**
     * Строки проведённых списаний за период: шапка документа и табличная часть.
     */
    public function writeoffsQuery(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(10), d.Дата, 23) AS wo_day, CONVERT(varchar(36), d.Ссылка) AS doc, '
            .'CONVERT(varchar(36), d.Магазин_Ссылка) AS store_ref, CONVERT(varchar(36), d.Склад_Ссылка) AS wh_ref, '
            .'CONVERT(varchar(36), d.АналитикаХозяйственнойОперации_Ссылка) AS op_ref, '
            .'CONVERT(varchar(36), t.Номенклатура_Ссылка) AS nom_ref, d.ОснованиеСписания AS reason, '
            .'t.Количество AS quantity, t.Сумма AS amount '
            .'FROM %1$s.Документ_СписаниеТоваров_ТЧ_Товары AS t '
            .'JOIN %1$s.Документ_СписаниеТоваров AS d ON d.Ссылка = t.Ссылка '
            ."WHERE d.Проведен = 1 AND d.ПометкаУдаления = 0 AND d.Дата >= '%2\$s' AND d.Дата < '%3\$s'",
            $this->schema(),
            $from->format('Y-m-d'),
            $to->modify('+1 day')->format('Y-m-d'),
        );
    }

    /**
     * Себестоимость единицы по магазинам за один месяц, прямо из регистра (как и в выгрузке продаж).
     *
     * Представление регистра отбирает только по периоду, а остальные условия выполняет после того,
     * как 1С отдала регистр целиком, — такой запрос обрывается. Прямое чтение с отбором по периоду
     * 1С выполняет у себя.
     */
    public function costMonthQuery(DateTimeImmutable $month): string
    {
        $register = (array) config('one-c-exchange.sqlserver_retail.cost_register');
        $table = $this->safeTable((string) ($register['table'] ?? ''));
        $c = array_map($this->safeColumn(...), (array) ($register['columns'] ?? []));
        $offset = $this->offset();

        $start = $month->modify('first day of this month')->setTime(0, 0)->modify(sprintf('+%d years', $offset));
        $end = $start->modify('+1 month');

        return sprintf(
            'SELECT CONVERT(varchar(10), DATEADD(year, -%d, %s), 23) AS cost_day, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %s)) AS store_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %s)) AS nom_ref, %s AS cost '
            ."FROM %s WHERE %s >= '%s' AND %s < '%s' AND %s = 0x01 AND %s > 0",
            $offset,
            $c['period'],
            $c['store'],
            $c['nomenclature'],
            $c['price'],
            $table,
            $c['period'],
            $start->format('Y-m-d\TH:i:s'),
            $c['period'],
            $end->format('Y-m-d\TH:i:s'),
            $c['active'],
            $c['price'],
        );
    }

    /**
     * Записи регистра цен: цена товара данного вида с момента записи.
     */
    public function pricesQuery(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(10), Период, 23) AS price_day, CONVERT(varchar(19), Период, 120) AS price_ts, '
            .'CONVERT(varchar(36), ВидЦены_Ссылка) AS type_ref, CONVERT(varchar(36), Номенклатура_Ссылка) AS nom_ref, Цена AS price '
            .'FROM %s.РегистрСведений_ЦеныНоменклатуры '
            ."WHERE Активность = 1 AND Период >= '%s' AND Период < '%s'",
            $this->schema(),
            $from->format('Y-m-d'),
            $to->modify('+1 day')->format('Y-m-d'),
        );
    }

    /**
     * Движения товара по складам за период, свёрнутые до «день × склад × товар × вид документа».
     *
     * Читается основная таблица регистра, не его итоги: итогов по датам в базе нет (хранится только
     * текущий срез). Отбор по периоду идёт на стороне 1С — по этому полю у таблицы есть индекс,
     * день читается около десяти секунд. Условные движения собственного производства (миллион и
     * больше за раз) помечены, а не потеряны: решает загрузчик ClickHouse.
     */
    public function movementsQuery(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $register = (array) config('one-c-exchange.sqlserver_retail.stock_movements');
        $table = $this->safeTable((string) ($register['table'] ?? ''));
        $c = array_map($this->safeColumn(...), (array) ($register['columns'] ?? []));
        $offset = $this->offset();

        foreach (['period', 'kind', 'warehouse', 'nomenclature', 'quantity', 'recorder_type'] as $key) {
            if (! isset($c[$key])) {
                throw new InvalidArgumentException("В настройке регистра движений нет столбца «{$key}».");
            }
        }

        $limit = self::VIRTUAL_QUANTITY_FROM;

        return sprintf(
            'SELECT CONVERT(varchar(10), DATEADD(year, -%1$d, %2$s), 23) AS mv_day, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %3$s)) AS wh_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %4$s)) AS nom_ref, '
            .'CONVERT(varchar(8), %5$s, 2) AS doc_type, '
            .'SUM(CASE WHEN %6$s = 0 THEN %7$s ELSE 0 END) AS received, '
            .'SUM(CASE WHEN %6$s = 1 THEN %7$s ELSE 0 END) AS issued, '
            .'COUNT(*) AS lines, CASE WHEN ABS(%7$s) >= %8$d THEN 1 ELSE 0 END AS is_virtual '
            .'FROM %9$s '
            ."WHERE %2\$s >= '%10\$sT00:00:00' AND %2\$s < '%11\$sT00:00:00' "
            .'GROUP BY CONVERT(varchar(10), DATEADD(year, -%1$d, %2$s), 23), %3$s, %4$s, %5$s, '
            .'CASE WHEN ABS(%7$s) >= %8$d THEN 1 ELSE 0 END',
            $offset,
            $c['period'],
            $c['warehouse'],
            $c['nomenclature'],
            $c['recorder_type'],
            $c['kind'],
            $c['quantity'],
            $limit,
            $table,
            $this->shifted($from),
            $this->shifted($to->modify('+1 day')),
        );
    }

    private function stageDictionaries(OneCSetting $settings, array $entities): void
    {
        $this->stageChunk($settings, 'xsrc_warehouses', self::WAREHOUSE_COLUMNS, $this->warehousesQuery(), null);

        if (in_array(self::ENTITY_WRITEOFFS, $entities, true)) {
            $this->stageChunk($settings, 'xsrc_operations', self::OPERATION_COLUMNS, $this->operationsQuery(), null);
        }
    }

    /**
     * @return array{0: int, 1: array<string, int|float|string>, 2: list<string>}
     */
    private function loadWriteoffs(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $db = $this->database();

        foreach ($this->months($from, $to) as [$start, $end]) {
            $count = $this->stageChunk(
                $settings,
                'xsrc_writeoffs',
                self::WRITEOFF_COLUMNS,
                $this->writeoffsQuery($start, $end),
                sprintf("wo_day >= '%s' AND wo_day <= '%s'", $start->format('Y-m-d'), $end->format('Y-m-d')),
            );
            $this->say(sprintf('  списания %s — %s: %s строк', $start->format('Y-m-d'), $end->format('Y-m-d'), number_format($count, 0, ',', ' ')));
        }

        $staged = $this->one("SELECT count() AS rows, sum(quantity) AS quantity, sum(amount) AS amount, uniqExact(doc) AS docs FROM {$db}.xsrc_writeoffs");

        $this->clickHouse->command("
            INSERT INTO {$db}.writeoffs_new (date, document_id, warehouse, sku, product_name, category, operation, reason, quantity, amount)
            SELECT w.wo_day, w.doc,
                   coalesce(nullIf(s1.name, ''), nullIf(s2.name, ''), nullIf(wh.name, ''), ''),
                   ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, ''),
                   trim(ifNull(op.name, '')), trim(w.reason), w.quantity, w.amount
            FROM {$db}.xsrc_writeoffs AS w
            LEFT JOIN {$this->storeNames()} AS s1 ON s1.ref_key = w.store_ref
            LEFT JOIN {$db}.xsrc_warehouses AS wh ON wh.ref = w.wh_ref
            LEFT JOIN {$this->storeNames()} AS s2 ON s2.ref_key = wh.store_ref
            LEFT JOIN {$this->goods()} AS n ON n.ref_key = w.nom_ref
            LEFT JOIN {$db}.xsrc_operations AS op ON op.ref = w.op_ref
        ");

        $built = $this->one('SELECT count() AS rows, sum(quantity) AS quantity, sum(amount) AS amount, uniqExact(document_id) AS docs, '
            ."countIf(sku = '') AS without_sku, countIf(warehouse = '') AS without_warehouse FROM {$db}.writeoffs_new");

        $this->assertSame('списания, строки', (int) $staged['rows'], (int) $built['rows']);
        $this->assertSame('списания, документы', (int) $staged['docs'], (int) $built['docs']);
        $this->assertClose('списания, количество', (float) $staged['quantity'], (float) $built['quantity']);
        $this->assertClose('списания, сумма', (float) $staged['amount'], (float) $built['amount']);

        $rows = (int) $built['rows'];

        return [$rows, [
            'writeoff_rows' => $rows,
            'writeoff_documents' => (int) $built['docs'],
            'writeoff_amount' => round((float) $built['amount'], 2),
        ], $this->unmatched('списаний', $built, $rows)];
    }

    /**
     * @return array{0: int, 1: array<string, int|float|string>, 2: list<string>}
     */
    private function loadCostHistory(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $db = $this->database();

        // Запись о себестоимости действует с начала месяца, поэтому читается с первого числа месяца начала окна:
        // иначе продажи первых дней окна остались бы без записи, которой они подчиняются.
        for ($month = $from->modify('first day of this month'); $month <= $to; $month = $month->modify('first day of next month')) {
            $next = $month->modify('first day of next month');
            $count = $this->stageChunk(
                $settings,
                'xsrc_cost',
                self::COST_COLUMNS,
                $this->costMonthQuery($month),
                sprintf("cost_day >= '%s' AND cost_day < '%s'", $month->format('Y-m-d'), $next->format('Y-m-d')),
            );
            $this->say(sprintf('  себестоимость %s: %s строк', $month->format('Y-m'), number_format($count, 0, ',', ' ')));
        }

        $staged = $this->one("SELECT count() AS rows, sum(cost) AS cost FROM {$db}.xsrc_cost");

        $this->clickHouse->command("
            INSERT INTO {$db}.cost_history_new (date, warehouse, sku, product_name, category, unit_cost)
            SELECT c.cost_day, ifNull(nullIf(s.name, ''), ''), ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, ''), c.cost
            FROM {$db}.xsrc_cost AS c
            LEFT JOIN {$this->storeNames()} AS s ON s.ref_key = c.store_ref
            LEFT JOIN {$this->goods()} AS n ON n.ref_key = c.nom_ref
        ");

        $built = $this->one("SELECT count() AS rows, sum(unit_cost) AS cost, countIf(sku = '') AS without_sku, countIf(warehouse = '') AS without_warehouse FROM {$db}.cost_history_new");

        $this->assertSame('себестоимость, строки', (int) $staged['rows'], (int) $built['rows']);
        $this->assertClose('себестоимость, сумма', (float) $staged['cost'], (float) $built['cost']);

        $rows = (int) $built['rows'];

        return [$rows, ['cost_history_rows' => $rows], $this->unmatched('записей себестоимости', $built, $rows)];
    }

    /**
     * @return array{0: int, 1: array<string, int|float|string>, 2: list<string>}
     */
    private function loadPriceHistory(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $db = $this->database();

        foreach ($this->months($from, $to) as [$start, $end]) {
            $count = $this->stageChunk(
                $settings,
                'xsrc_prices',
                self::PRICE_COLUMNS,
                $this->pricesQuery($start, $end),
                sprintf("price_day >= '%s' AND price_day <= '%s'", $start->format('Y-m-d'), $end->format('Y-m-d')),
            );
            $this->say(sprintf('  цены %s — %s: %s строк', $start->format('Y-m-d'), $end->format('Y-m-d'), number_format($count, 0, ',', ' ')));
        }

        $staged = $this->one("SELECT count() AS rows, sum(price) AS price FROM {$db}.xsrc_prices");

        $this->clickHouse->command("
            INSERT INTO {$db}.price_history_new (date, changed_at, price_type, sku, product_name, category, price)
            SELECT p.price_day, p.price_ts, p.type_ref, ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, ''), p.price
            FROM {$db}.xsrc_prices AS p
            LEFT JOIN {$this->goods()} AS n ON n.ref_key = p.nom_ref
        ");

        $built = $this->one("SELECT count() AS rows, sum(price) AS price, countIf(sku = '') AS without_sku, uniqExact(price_type) AS price_types FROM {$db}.price_history_new");

        $this->assertSame('цены, строки', (int) $staged['rows'], (int) $built['rows']);
        $this->assertClose('цены, сумма', (float) $staged['price'], (float) $built['price']);

        $rows = (int) $built['rows'];

        return [$rows, [
            'price_history_rows' => $rows,
            'price_types' => (int) $built['price_types'],
        ], $this->unmatched('записей цен', $built, $rows)];
    }

    /**
     * @return array{0: int, 1: array<string, int|float|string>, 2: list<string>}
     */
    private function loadStockMovements(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $db = $this->database();
        $span = max(1, (int) config('one-c-exchange.sqlserver_retail.stock_movements.chunk_days', 7));

        for ($start = $from; $start <= $to; $start = $start->modify(sprintf('+%d days', $span))) {
            $end = min($start->modify(sprintf('+%d days', $span - 1)), $to);

            $count = $this->stageChunk(
                $settings,
                'xsrc_movements',
                self::MOVEMENT_COLUMNS,
                $this->movementsQuery($start, $end),
                sprintf("mv_day >= '%s' AND mv_day <= '%s'", $start->format('Y-m-d'), $end->format('Y-m-d')),
            );
            $this->say(sprintf('  движения %s — %s: %s строк', $start->format('Y-m-d'), $end->format('Y-m-d'), number_format($count, 0, ',', ' ')));
        }

        $staged = $this->one(
            'SELECT countIf(is_virtual = 0) AS rows, sumIf(received, is_virtual = 0) AS real_received, sumIf(issued, is_virtual = 0) AS real_issued, '
            ."sumIf(lines, is_virtual = 0) AS real_lines, sumIf(lines, is_virtual = 1) AS virtual_lines FROM {$db}.xsrc_movements",
        );

        $writeoff = self::WRITEOFF_DOCUMENT_TYPE;

        $this->clickHouse->command("
            INSERT INTO {$db}.stock_movements_new (date, warehouse, sku, product_name, category, document_type, received, issued, lines)
            SELECT m.mv_day,
                   coalesce(nullIf(st.name, ''), nullIf(wh.name, ''), ''),
                   ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, ''),
                   if(m.doc_type = '{$writeoff}', 'Списание товаров', concat('Документ вида ', m.doc_type)),
                   sum(m.received), sum(m.issued), toUInt32(sum(m.lines))
            FROM {$db}.xsrc_movements AS m
            LEFT JOIN {$db}.xsrc_warehouses AS wh ON wh.ref = m.wh_ref
            LEFT JOIN {$this->storeNames()} AS st ON st.ref_key = wh.store_ref
            LEFT JOIN {$this->goods()} AS n ON n.ref_key = m.nom_ref
            WHERE m.is_virtual = 0
            GROUP BY m.mv_day, coalesce(nullIf(st.name, ''), nullIf(wh.name, ''), ''), ifNull(n.sku, ''), ifNull(n.name, ''), ifNull(n.category, ''),
                     if(m.doc_type = '{$writeoff}', 'Списание товаров', concat('Документ вида ', m.doc_type))
        ");

        $built = $this->one("SELECT count() AS rows, sum(received) AS received, sum(issued) AS issued, sum(lines) AS lines, countIf(sku = '') AS without_sku, countIf(warehouse = '') AS without_warehouse FROM {$db}.stock_movements_new");

        $this->assertClose('движения, приход', (float) $staged['real_received'], (float) $built['received']);
        $this->assertClose('движения, расход', (float) $staged['real_issued'], (float) $built['issued']);
        $this->assertSame('движения, строки регистра', (int) $staged['real_lines'], (int) $built['lines']);

        $rows = (int) $built['rows'];
        $warnings = $this->unmatched('строк движений', $built, $rows);

        $virtual = (int) ($staged['virtual_lines'] ?? 0);

        if ($virtual > 0) {
            $warnings[] = sprintf(
                '%s движений не загружено: количество от %s за раз — условный остаток товаров собственного производства, не реальный товар',
                number_format($virtual, 0, ',', ' '),
                number_format(self::VIRTUAL_QUANTITY_FROM, 0, ',', ' '),
            );
        }

        return [$rows, ['stock_movement_rows' => $rows, 'stock_movement_register_lines' => (int) $built['lines']], $warnings];
    }

    /**
     * Строки, для которых не нашёлся товар или склад в справочниках.
     *
     * @param  array<string, mixed>  $built
     * @return list<string>
     */
    private function unmatched(string $what, array $built, int $rows): array
    {
        $warnings = [];

        foreach (['without_sku' => 'товар которых не найден в справочнике', 'without_warehouse' => 'склад или магазин которых не найден'] as $key => $reason) {
            $count = (int) ($built[$key] ?? 0);

            if ($count > 0) {
                $warnings[] = sprintf('%s %s, %s: %.1f%%', number_format($count, 0, ',', ' '), $what, $reason, 100 * $count / max(1, $rows));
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

    private function createStage(): void
    {
        $this->dropStage();
        $db = $this->database();

        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_warehouses (ref String, name String, store_ref String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_operations (ref String, name String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_writeoffs (wo_day Date, doc String, store_ref String, wh_ref String, op_ref String, nom_ref String, reason String, quantity Float64, amount Float64) ENGINE = MergeTree ORDER BY (wo_day, doc)");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_cost (cost_day Date, store_ref String, nom_ref String, cost Float64) ENGINE = MergeTree ORDER BY (store_ref, nom_ref, cost_day)");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_prices (price_day Date, price_ts DateTime, type_ref String, nom_ref String, price Float64) ENGINE = MergeTree ORDER BY (price_day, nom_ref)");
        $this->clickHouse->command("CREATE TABLE {$db}.xsrc_movements (mv_day Date, wh_ref String, nom_ref String, doc_type String, received Float64, issued Float64, lines UInt32, is_virtual UInt8) ENGINE = MergeTree ORDER BY (mv_day, wh_ref, nom_ref)");
    }

    private function dropStage(): void
    {
        foreach (self::STAGE_TABLES as $table) {
            $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s', $this->database(), $table));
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

    private function schema(): string
    {
        $schema = (string) config('one-c-exchange.sqlserver_retail.schema', 'raw_roz');

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя схемы «{$schema}».");
        }

        return $schema;
    }

    private function offset(): int
    {
        return (int) config('one-c-exchange.sqlserver_retail.year_offset', 2000);
    }

    /**
     * Дата в том виде, в каком её хранит регистр: со сдвигом лет.
     */
    private function shifted(DateTimeImmutable $date): string
    {
        return $date->modify(sprintf('+%d years', $this->offset()))->format('Y-m-d');
    }

    private function safeTable(string $table): string
    {
        if (preg_match('/^[\[\]A-Za-z0-9_.\-]+$/', $table) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя таблицы «{$table}».");
        }

        return $table;
    }

    private function safeColumn(string $column): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $column) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя столбца «{$column}».");
        }

        return $column;
    }

    private function database(): string
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $database) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя базы витрины «{$database}».");
        }

        return $database;
    }

    private function assertSame(string $what, int $expected, int $got): void
    {
        if ($expected !== $got) {
            throw new RuntimeException(sprintf('Сверка не сошлась: %s — прочитано %d, собрано %d. Прежняя таблица не тронута.', $what, $expected, $got));
        }
    }

    private function assertClose(string $what, float $expected, float $got): void
    {
        $limit = max(self::TOLERANCE, 1e-9 * max(abs($expected), abs($got)));

        if (abs($expected - $got) > $limit) {
            throw new RuntimeException(sprintf('Сверка не сошлась: %s — прочитано %.2f, собрано %.2f. Прежняя таблица не тронута.', $what, $expected, $got));
        }
    }

    private function say(string $message): void
    {
        ($this->log)($message);
    }
}
