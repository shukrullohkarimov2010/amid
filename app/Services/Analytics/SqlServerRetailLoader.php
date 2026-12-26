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
 * Выгрузка розничной базы 1С на MS SQL Server (база BI, схема raw_roz) в витрину.
 *
 * Устройство источника отличается от плоской обменной базы MySQL: товар, магазин
 * и документ указаны ссылками (GUID), а категория, название и себестоимость лежат
 * в других таблицах. Поэтому выгрузка делится на две части:
 *
 *  1. Сырьё переносится как есть в промежуточные таблицы ClickHouse (src_*).
 *     Из 1С читаются справочники целиком, строки чеков по неделям и текущие
 *     остатки из итоговой таблицы — с отбором на стороне 1С.
 *  2. Соединения считает ClickHouse: категория и название — по справочнику,
 *     себестоимость — на дату продажи (ASOF JOIN), цена — последняя цена
 *     продажи в окне, магазин остатка — по складу.
 *
 * Продажи — строки чеков ККМ, а не регистр «Продажи»: в строке чека document_id —
 * настоящий чек, и число чеков и средний чек у чата считаются верно. Оптовые
 * документы в чеки не входят и в витрину не попадают.
 *
 * Те же правила, что у остальных выгрузок: источник читается только читающими
 * запросами через общий сторож; витрина подменяется атомарно после сверки с
 * прочитанным; происхождение записывается в etl_runs.
 */
final class SqlServerRetailLoader
{
    use KeepsMartHistory;

    public const ENTITY_SALES = 'sales';

    public const ENTITY_STOCK = 'stock';

    /** Промежуточные таблицы: создаются заново при каждой выгрузке и удаляются после неё. */
    private const STAGE_TABLES = ['src_nomenclature', 'src_categories', 'src_stores', 'src_warehouses', 'src_cost', 'src_sales', 'src_stock', 'src_stock_cost'];

    /** Таблицы витрины, которые наполняет выгрузка продаж. */
    private const SALES_TABLES = ['nomenclature', 'sales', 'stores'];

    /** Таблицы витрины, источника для которых здесь нет: при загрузке продаж подменяются пустыми. */
    private const EMPTIED_TABLES = ['department_list', 'departments', 'orders'];

    /** Допустимое расхождение выручки между прочитанным и записанным: ошибка округления сумм. */
    private const REVENUE_TOLERANCE = 1.0;

    private const NOMENCLATURE_COLUMNS = ['ref', 'sku', 'name', 'article', 'is_weighed', 'is_marked', 'category_ref', 'group_ref'];

    private const CATEGORY_COLUMNS = ['ref', 'name'];

    private const STORE_COLUMNS = ['ref', 'code', 'name', 'area'];

    private const WAREHOUSE_COLUMNS = ['ref', 'name', 'store_ref'];

    private const COST_COLUMNS = ['cost_day', 'store_ref', 'nom_ref', 'price'];

    private const SALES_COLUMNS = ['sale_day', 'sale_hour', 'doc', 'store_ref', 'op_ref', 'status_ref', 'nom_ref', 'quantity', 'revenue'];

    private const STOCK_COLUMNS = ['wh_ref', 'nom_ref', 'quantity', 'reserved'];

    private const STOCK_COST_COLUMNS = ['nom_ref', 'store_ref', 'cost_from', 'unit_cost'];

    /**
     * Сколько товаров спрашивать у регистра себестоимости за один запрос.
     *
     * Предел — длина запроса, которую пропускает сторож (20 000 знаков): ссылка в списке занимает
     * около 90 знаков. Проверено на боевой базе: 200 товаров — около секунды.
     */
    private const STOCK_COST_BATCH = 150;

    /** @var callable(string): void */
    private $log;

    /**
     * Паузы между повторами чтения, секунд: сколько их, столько повторов.
     *
     * @var list<int>
     */
    private array $retryPauses = [10, 30, 60];

    public function __construct(
        private readonly StreamsExchangeRows $source,
        private readonly ClickHouseService $clickHouse,
        private readonly ?MartSync $sync = null,
    ) {
        $this->log = static function (string $message): void {};
    }

    /**
     * Пульс выгрузки: процесс жив.
     *
     * Выгрузка боевой базы идёт десятки минут, а процесс без пульса дольше MartSync::STALE_SECONDS считается погибшим:
     * чат объявил бы загрузку остановившейся, а следующая сняла бы замок и пошла писать в те же таблицы. Пульс ставится
     * на каждой пачке строк и между шагами сборки. Вне выгрузки, начатой MartSync::begin(), вызов ничего не делает.
     */
    private function pulse(): void
    {
        ($this->sync ?? app(MartSync::class))->heartbeat();
    }

    /**
     * @param  list<int>  $pauses  паузы между повторами, секунд (в проверках — нули)
     */
    public function retryingAfter(array $pauses): self
    {
        $this->retryPauses = $pauses;

        return $this;
    }

    /**
     * Сколько дней взять, чтобы окно начиналось с той же даты $months месяцев назад и включало её.
     *
     * Сегодня 04.12 и месяц: 04.11–04.12 (31 день), а не 05.11–04.12. Три месяца: 04.09–04.12.
     * Если в нужном месяце такого числа нет (31 марта минус месяц), берётся последний день того месяца.
     */
    public static function daysForMonths(DateTimeImmutable $today, int $months): int
    {
        $to = $today->setTime(0, 0);
        $firstOfTarget = $to->modify('first day of this month')->modify(sprintf('-%d months', $months));
        $day = min((int) $to->format('j'), (int) $firstOfTarget->format('t'));
        $from = $firstOfTarget->setDate((int) $firstOfTarget->format('Y'), (int) $firstOfTarget->format('n'), $day);

        return (int) $from->diff($to)->days + 1;
    }

    /**
     * Выгрузить справочники, продажи за окно дней и остатки и подменить ими витрину.
     *
     * @param  int  $days  сколько дней продаж брать, считая $today
     * @param  list<string>  $entities  что грузить: sales и/или stock
     * @param  callable(string): void|null  $log
     * @return array{
     *     from: string,
     *     to: string,
     *     entities: list<string>,
     *     rows: array<string, int>,
     *     stats: array<string, int|float|string>,
     *     warnings: list<string>,
     *     seconds: float
     * }
     *
     * @throws RuntimeException если прочитанное и записанное не сходится: витрина при этом остаётся прежней
     */
    public function load(
        OneCSetting $settings,
        int $days,
        DateTimeImmutable $today,
        ?callable $log = null,
        array $entities = [self::ENTITY_SALES, self::ENTITY_STOCK],
        bool $preserveHistory = false,
    ): array {
        $this->log = $log ?? static function (string $message): void {};

        if ($days < 1 || $days > 400) {
            throw new InvalidArgumentException('Окно продаж должно быть от 1 до 400 дней.');
        }

        $entities = array_values(array_unique($entities));

        if ($entities === [] || array_diff($entities, [self::ENTITY_SALES, self::ENTITY_STOCK]) !== []) {
            throw new InvalidArgumentException('Грузить можно sales и stock.');
        }

        $withSales = in_array(self::ENTITY_SALES, $entities, true);
        $withStock = in_array(self::ENTITY_STOCK, $entities, true);

        $started = microtime(true);
        $to = $today->setTime(0, 0);
        $from = $to->modify(sprintf('-%d days', $days - 1));

        $this->clickHouse->ensureTables();
        $this->createStage();
        $tables = [];
        $swapped = false;

        try {
            $rows = [];
            $rows['nomenclature'] = $this->stage($settings, 'src_nomenclature', $this->nomenclatureQuery(), self::NOMENCLATURE_COLUMNS);
            $rows['categories'] = $this->stage($settings, 'src_categories', $this->categoriesQuery(), self::CATEGORY_COLUMNS);
            $rows['stores'] = $this->stage($settings, 'src_stores', $this->storesQuery(), self::STORE_COLUMNS);

            if ($withSales) {
                $rows['cost'] = $this->stageCost($settings, $from, $to);
                $rows['sales'] = $this->stageSales($settings, $from, $to);
            }

            if ($withStock) {
                $rows['warehouses'] = $this->stage($settings, 'src_warehouses', $this->warehousesQuery(), self::WAREHOUSE_COLUMNS);
                $rows['stock'] = $this->stage($settings, 'src_stock', $this->stockQuery(), self::STOCK_COLUMNS);
                $rows['stock_cost'] = $this->stageStockCost($settings);
            }

            $stats = [];
            $warnings = [];

            if ($withSales) {
                $tables = $preserveHistory ? self::SALES_TABLES : [...self::SALES_TABLES, ...self::EMPTIED_TABLES];
                $this->prepareShadows($tables);
                [$salesStats, $salesWarnings] = $this->buildSales();
                if ($preserveHistory) {
                    $salesStats['preserved_rows'] = $this->preserveSales($settings, $from, $salesStats['rows']);
                }
                $tables[] = 'sales_unitemized';
                $this->refreshUnitemized($settings, $from, $to, $preserveHistory);
                $stats = [...$stats, ...$salesStats];
                $warnings = [...$warnings, ...$salesWarnings];
            }

            if ($withStock) {
                $tables[] = 'stock';
                $this->prepareShadows(['stock']);
                [$stockStats, $stockWarnings] = $this->buildStock($withSales);
                $stats = [...$stats, ...$stockStats];
                $warnings = [...$warnings, ...$stockWarnings];
            }

            $this->swap($tables);
            $swapped = true;

            if ($withSales) {
                $this->recordOrigin($settings, (int) $stats['rows'] + ($stats['preserved_rows'] ?? 0), ! $preserveHistory);
            }
        } finally {
            if (! $swapped) {
                $this->dropShadows($tables);
            }

            $this->dropStage();
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'entities' => $entities,
            'rows' => $rows,
            'stats' => $stats,
            'warnings' => $warnings,
            'seconds' => round(microtime(true) - $started, 1),
        ];
    }

    /**
     * Справочник товаров. Папки пропускаются: товаром они не являются.
     *
     * Внимание: в хранилище 1С признак папки инвертирован (`_Folder` = 1 у обычного
     * элемента), и представление отдаёт его как есть, несмотря на название «ЭтоГруппа».
     * Проверено по базе: единица — 69 399 товаров, ноль — 702 папки.
     */
    public function nomenclatureQuery(): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(36), Ссылка) AS ref, Код AS sku, Наименование AS name, Артикул AS article, '
            .'Весовой AS is_weighed, ПометкаУдаления AS is_marked, '
            .'CONVERT(varchar(36), ТоварнаяКатегория_Ссылка) AS category_ref, '
            .'CONVERT(varchar(36), ТоварнаяГруппа_Ссылка) AS group_ref '
            .'FROM %s.Справочник_Номенклатура WHERE ЭтоГруппа = 1',
            $this->schema(),
        );
    }

    /**
     * Названия категорий и групп одним списком: ссылки уникальны между справочниками.
     */
    public function categoriesQuery(): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(36), Ссылка) AS ref, Наименование AS name FROM %1$s.Справочник_ТоварныеКатегории '
            .'UNION ALL '
            .'SELECT CONVERT(varchar(36), Ссылка) AS ref, Наименование AS name FROM %1$s.Справочник_ТоварныеГруппы',
            $this->schema(),
        );
    }

    public function storesQuery(): string
    {
        return sprintf(
            'SELECT CONVERT(varchar(36), Ссылка) AS ref, Код AS code, Наименование AS name, '
            .'ПлощадьТорговогоЗала AS area FROM %s.Справочник_Магазины WHERE ПометкаУдаления = 0',
            $this->schema(),
        );
    }

    /**
     * Склады с магазином, которому они принадлежат: остаток подписывается магазином.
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
     * Себестоимость единицы по магазинам за один месяц, прямо из регистра с отбором по периоду.
     *
     * Запись о себестоимости появляется только при изменении, и действующая на дату продажи
     * может быть месячной давности, поэтому нужна история до начала окна. Читается по месяцу,
     * чтобы ни один запрос к боевой 1С не был долгим.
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
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %s)) AS nom_ref, %s AS price '
            ."FROM %s WHERE %s >= '%s' AND %s < '%s' AND %s = 0x01",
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
        );
    }

    /**
     * Строки проведённых чеков за период [$from, $to] включительно.
     *
     * Заголовок и табличная часть соединяются на стороне 1С (REMOTE JOIN): иначе сервер BI
     * тянул бы обе таблицы к себе. Статус и вид операции отдаются как есть и отбираются
     * уже в витрине: их значения — ссылки на перечисления, и сравнивать их в запросе к 1С
     * значило бы переводить GUID обратно в двоичный вид.
     */
    public function salesChunkQuery(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $checks = (array) config('one-c-exchange.sqlserver_retail.checks');
        $header = $this->safeTable((string) ($checks['header_table'] ?? ''));
        $lines = $this->safeTable((string) ($checks['lines_table'] ?? ''));
        $h = array_map($this->safeColumn(...), (array) ($checks['header_columns'] ?? []));
        $l = array_map($this->safeColumn(...), (array) ($checks['lines_columns'] ?? []));
        $offset = $this->offset();

        $start = $from->setTime(0, 0)->modify(sprintf('+%d years', $offset));
        $end = $to->setTime(0, 0)->modify('+1 day')->modify(sprintf('+%d years', $offset));

        return sprintf(
            'SELECT CONVERT(varchar(10), DATEADD(year, -%d, h.%s), 23) AS sale_day, DATEPART(hour, h.%s) AS sale_hour, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, h.%s)) AS doc, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, h.%s)) AS store_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, h.%s)) AS op_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, h.%s)) AS status_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, l.%s)) AS nom_ref, '
            .'l.%s AS quantity, l.%s AS revenue '
            .'FROM %s AS h INNER REMOTE JOIN %s AS l ON h.%s = l.%s '
            ."WHERE h.%s >= '%s' AND h.%s < '%s' AND h.%s = 0x01 AND h.%s = 0x00",
            $offset,
            $h['date'],
            $h['date'],
            $h['id'],
            $h['store'],
            $h['operation'],
            $h['status'],
            $l['nomenclature'],
            $l['quantity'],
            $l['amount'],
            $header,
            $lines,
            $h['id'],
            $l['header'],
            $h['date'],
            $start->format('Y-m-d\TH:i:s'),
            $h['date'],
            $end->format('Y-m-d\TH:i:s'),
            $h['posted'],
            $h['marked'],
        );
    }

    /**
     * Текущие остатки из итоговой таблицы регистра: склад × номенклатура, характеристики сложены.
     */
    public function stockQuery(): string
    {
        $stock = (array) config('one-c-exchange.sqlserver_retail.stock_totals');
        $table = $this->safeTable((string) ($stock['table'] ?? ''));
        $c = array_map($this->safeColumn(...), (array) ($stock['columns'] ?? []));
        $period = (string) ($stock['current_period'] ?? '');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period) !== 1) {
            throw new InvalidArgumentException("Недопустимая дата итогов остатков «{$period}».");
        }

        return sprintf(
            'SELECT CONVERT(varchar(36), CONVERT(uniqueidentifier, %1$s)) AS wh_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, %2$s)) AS nom_ref, '
            .'SUM(%3$s) AS quantity, SUM(%4$s) AS reserved '
            ."FROM %5\$s WHERE %6\$s = '%7\$sT00:00:00' "
            .'GROUP BY %1$s, %2$s HAVING SUM(%3$s) <> 0 OR SUM(%4$s) <> 0',
            $c['warehouse'],
            $c['nomenclature'],
            $c['quantity'],
            $c['reserved'],
            $table,
            $c['period'],
            $period,
        );
    }

    /**
     * Последняя известная себестоимость единицы для заданных товаров: по одной записи на пару «товар — магазин».
     *
     * Регистр периодический: запись появляется при изменении, действует последняя активная запись
     * с положительной себестоимостью. Отбор идёт по товару (по этому полю 1С ищет по индексу, а полный
     * просмотр регистра обрывается по времени), поэтому запрос берёт список ссылок, а не весь регистр.
     * Последняя запись по паре выбирается на стороне 1С, чтобы по сети шла одна строка, а не вся история.
     *
     * @param  list<string>  $nomenclatureRefs  ссылки товаров (GUID)
     *
     * @throws InvalidArgumentException если ссылка не GUID или список пуст
     */
    public function stockCostQuery(array $nomenclatureRefs): string
    {
        if ($nomenclatureRefs === []) {
            throw new InvalidArgumentException('Для чтения себестоимости нужен хотя бы один товар.');
        }

        $register = (array) config('one-c-exchange.sqlserver_retail.cost_register');
        $table = $this->safeTable((string) ($register['table'] ?? ''));
        $c = array_map($this->safeColumn(...), (array) ($register['columns'] ?? []));

        $list = implode(', ', array_map(
            fn (string $ref): string => sprintf('CONVERT(binary(16), CONVERT(uniqueidentifier, %s))', $this->guid($ref)),
            $nomenclatureRefs,
        ));

        return sprintf(
            'SELECT CONVERT(varchar(36), CONVERT(uniqueidentifier, x.nom)) AS nom_ref, '
            .'CONVERT(varchar(36), CONVERT(uniqueidentifier, x.store)) AS store_ref, '
            .'CONVERT(varchar(10), DATEADD(year, -%d, x.period), 23) AS cost_from, x.cost AS unit_cost '
            .'FROM (SELECT %s AS nom, %s AS store, %s AS period, %s AS cost, '
            .'ROW_NUMBER() OVER (PARTITION BY %s, %s ORDER BY %s DESC) AS rn '
            .'FROM %s WHERE %s = 0x01 AND %s > 0 AND %s IN (%s)) AS x WHERE x.rn = 1',
            $this->offset(),
            $c['nomenclature'],
            $c['store'],
            $c['period'],
            $c['price'],
            $c['nomenclature'],
            $c['store'],
            $c['period'],
            $table,
            $c['active'],
            $c['price'],
            $c['nomenclature'],
            $list,
        );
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

    private function safeTable(string $table): string
    {
        if (preg_match('/^[\[\]A-Za-z0-9_.\-]+$/', $table) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя таблицы «{$table}».");
        }

        return $table;
    }

    private function safeColumn(string $column): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
            throw new InvalidArgumentException("Недопустимое имя колонки «{$column}».");
        }

        return $column;
    }

    /**
     * Ссылка на значение перечисления для подстановки в запрос к витрине.
     */
    private function guid(string $value): string
    {
        $value = strtoupper(trim($value));

        if (preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $value) !== 1) {
            throw new InvalidArgumentException("Недопустимое значение перечисления «{$value}».");
        }

        return "'{$value}'";
    }

    /**
     * @return array{sale: string, return: string, valid: string}
     */
    private function checkLiterals(): array
    {
        $checks = (array) config('one-c-exchange.sqlserver_retail.checks');

        return [
            'sale' => $this->guid((string) ($checks['operation_sale'] ?? '')),
            'return' => $this->guid((string) ($checks['operation_return'] ?? '')),
            'valid' => implode(', ', array_map($this->guid(...), (array) ($checks['valid_statuses'] ?? []))),
        ];
    }

    /**
     * Перенести справочник целиком в промежуточную таблицу.
     *
     * @param  list<string>  $columns
     */
    private function stage(OneCSetting $settings, string $table, string $sql, array $columns): int
    {
        $this->say(sprintf('  читаю %s…', $table));
        $total = $this->stageChunk($settings, $table, $columns, $sql, null);
        $this->say(sprintf('  %s: %s строк', $table, number_format($total, 0, ',', ' ')));

        return $total;
    }

    /**
     * Себестоимость за несколько месяцев до начала окна продаж и до его конца.
     *
     * Глубина истории ограничена намеренно: регистр периодический, и 1С при выборке по периоду
     * просматривает его целиком — каждый месяц читается минуты. Продажа, для которой в этом
     * окне записи о себестоимости нет, остаётся без неё, и выгрузка прямо называет их долю.
     */
    private function stageCost(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $months = max(0, (int) config('one-c-exchange.sqlserver_retail.cost_register.history_months', 3));
        $total = 0;

        for ($month = $from->modify('first day of this month')->modify(sprintf('-%d months', $months)); $month <= $to; $month = $month->modify('+1 month')) {
            $next = $month->modify('first day of next month');
            $count = $this->stageChunk(
                $settings,
                'src_cost',
                self::COST_COLUMNS,
                $this->costMonthQuery($month),
                sprintf("cost_day >= '%s' AND cost_day < '%s'", $month->format('Y-m-d'), $next->format('Y-m-d')),
            );
            $total += $count;
            $this->say(sprintf('  себестоимость %s: %s строк', $month->format('Y-m'), number_format($count, 0, ',', ' ')));
        }

        return $total;
    }

    /**
     * Себестоимость единицы для каждого товара с положительным остатком, партиями по ссылкам.
     *
     * Читается не окно продаж, а именно товары остатка: товар, который не продавался вовсе,
     * тоже получает себестоимость, если она есть в регистре. Товары с условным остатком
     * (количество от предела) пропускаются так же, как и в самих остатках.
     */
    private function stageStockCost(OneCSetting $settings): int
    {
        $db = $this->database();
        $limit = $this->virtualQuantityLimit();

        $refs = array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['nom_ref'] ?? ''),
            $this->clickHouse->query("SELECT DISTINCT nom_ref FROM {$db}.src_stock WHERE quantity > 0 AND quantity < {$limit} AND nom_ref != '' ORDER BY nom_ref"),
        ), static fn (string $ref): bool => $ref !== ''));

        $total = 0;
        $batches = array_chunk($refs, self::STOCK_COST_BATCH);

        foreach ($batches as $number => $batch) {
            $quoted = implode(', ', array_map(fn (string $ref): string => $this->guid($ref), $batch));

            $total += $this->stageChunk($settings, 'src_stock_cost', self::STOCK_COST_COLUMNS, $this->stockCostQuery($batch), "nom_ref IN ({$quoted})");

            if (($number + 1) % 25 === 0 || $number + 1 === count($batches)) {
                $this->say(sprintf('  себестоимость остатков: %d из %d товаров, %s строк', min(($number + 1) * self::STOCK_COST_BATCH, count($refs)), count($refs), number_format($total, 0, ',', ' ')));
            }
        }

        return $total;
    }

    /**
     * Строки чеков за окно, неделями.
     */
    private function stageSales(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to): int
    {
        $span = max(1, (int) config('one-c-exchange.sqlserver_retail.checks.chunk_days', 7));
        $total = 0;

        for ($start = $from; $start <= $to; $start = $start->modify(sprintf('+%d days', $span))) {
            $end = min($start->modify(sprintf('+%d days', $span - 1)), $to);

            $count = $this->stageChunk(
                $settings,
                'src_sales',
                self::SALES_COLUMNS,
                $this->salesChunkQuery($start, $end),
                sprintf("sale_day >= '%s' AND sale_day <= '%s'", $start->format('Y-m-d'), $end->format('Y-m-d')),
            );
            $total += $count;
            $this->say(sprintf('  чеки %s — %s: %s строк', $start->format('Y-m-d'), $end->format('Y-m-d'), number_format($count, 0, ',', ' ')));
        }

        return $total;
    }

    /**
     * Прочитать кусок потоком в промежуточную таблицу.
     *
     * Боевая 1С обрывает долгие сеансы, поэтому при обрыве кусок читается заново. Строки
     * успевшие записаться до обрыва сначала удаляются ($discardWhere; без него — вся
     * таблица): иначе повтор удвоил бы их.
     *
     * @param  list<string>  $columns
     */
    private function stageChunk(OneCSetting $settings, string $table, array $columns, string $sql, ?string $discardWhere): int
    {
        $attempts = count($this->retryPauses) + 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                $count = 0;
                $this->pulse();

                foreach ($this->source->stream($settings, $sql, 50000) as $batch) {
                    $count += $this->clickHouse->insertTsv($table, $columns, array_map($this->clean(...), $batch));
                    $this->pulse();
                }

                return $count;
            } catch (PDOException $exception) {
                if ($attempt >= $attempts) {
                    throw $exception;
                }

                $this->discard($table, $discardWhere);

                $pause = $this->retryPauses[$attempt - 1];
                $this->say(sprintf('  соединение с источником оборвалось, повтор через %d с (%d из %d)', $pause, $attempt, $attempts - 1));
                sleep($pause);
            }
        }
    }

    private function discard(string $table, ?string $where): void
    {
        $db = $this->database();

        $this->clickHouse->command($where === null
            ? "TRUNCATE TABLE {$db}.{$table}"
            : "ALTER TABLE {$db}.{$table} DELETE WHERE {$where} SETTINGS mutations_sync = 1");
    }

    /**
     * Строки из nchar-колонок 1С приходят с хвостовыми пробелами.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function clean(array $row): array
    {
        return array_map(static fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $row);
    }

    /**
     * @param  list<string>  $tables
     */
    private function prepareShadows(array $tables): void
    {
        $db = $this->database();

        foreach ($tables as $table) {
            $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.{$table}_new");
            $this->clickHouse->command("CREATE TABLE {$db}.{$table}_new AS {$db}.{$table}");
        }
    }

    /**
     * Условие «строка чека идёт в продажи»: проведён нужный статус, операция — продажа или возврат.
     */
    private function validCheck(string $alias = ''): string
    {
        $lit = $this->checkLiterals();
        $p = $alias === '' ? '' : $alias.'.';

        return sprintf('%sstatus_ref IN (%s) AND %sop_ref IN (%s, %s)', $p, $lit['valid'], $p, $lit['sale'], $lit['return']);
    }

    /**
     * Собрать продажи, номенклатуру и магазины рядом с действующими таблицами и сверить с прочитанным.
     *
     * @return array{0: array<string, int|float|string>, 1: list<string>}
     */
    private function buildSales(): array
    {
        $db = $this->database();
        $lit = $this->checkLiterals();
        $categoryRef = config('one-c-exchange.sqlserver_retail.category_source') === 'group' ? 'group_ref' : 'category_ref';

        $staged = $this->clickHouse->query(
            "SELECT count() AS total, countIf({$this->validCheck()}) AS used, "
            ."round(sumIf(if(op_ref = {$lit['return']}, -revenue, revenue), {$this->validCheck()}), 2) AS revenue "
            ."FROM {$db}.src_sales",
        )[0] ?? [];

        $this->say('  собираю таблицы витрины…');

        $this->clickHouse->command("
            INSERT INTO {$db}.stores_new (code, name, city, format, area_m2, opened, is_distribution_center, updated_at, ref_key)
            SELECT code, name, '', '', area, NULL, 0, now(), ref FROM {$db}.src_stores
        ");

        $this->pulse();

        $this->clickHouse->command("
            INSERT INTO {$db}.nomenclature_new (sku, name, category, unit, price, article, is_active, updated_at, ref_key, is_folder)
            SELECT n.sku, n.name, ifNull(c.name, ''), if(n.is_weighed = 1, 'кг', 'шт'), ifNull(p.price, 0),
                   n.article, if(n.is_marked = 0, 1, 0), now(), n.ref, 0
            FROM {$db}.src_nomenclature AS n
            LEFT JOIN {$db}.src_categories AS c ON c.ref = n.{$categoryRef}
            LEFT JOIN ({$this->lastPriceSubquery()}) AS p ON p.nom_ref = n.ref
        ");

        $this->pulse();

        // Возврат идёт со знаком «минус»: строки чека возврата хранят положительные количество и сумму.
        // Себестоимость берётся последней записью на дату продажи или раньше (ASOF JOIN);
        // продажа без записи получает ноль, и такие строки считаются ниже отдельно.
        $this->clickHouse->command("
            INSERT INTO {$db}.sales_new (date, sku, product_name, category, warehouse, quantity, revenue, cost, margin, document_id, line_id, hour)
            SETTINGS max_partitions_per_insert_block = 0
            SELECT s.sale_day, n.sku, n.name, ifNull(cat.name, ''), st.name, s.qty, s.rev,
                   s.unit_cost * s.qty, s.rev - s.unit_cost * s.qty,
                   lower(s.doc), cityHash64(concat(s.doc, '#', n.sku, '#', toString(s.qty), '#', toString(s.rev))), s.sale_hour
            FROM (
                SELECT a.sale_day AS sale_day, a.sale_hour AS sale_hour, a.doc AS doc, a.store_ref AS store_ref, a.nom_ref AS nom_ref,
                       a.qty AS qty, a.rev AS rev, c.price AS unit_cost
                FROM (
                    SELECT sale_day, sale_hour, doc, store_ref, nom_ref,
                           if(op_ref = {$lit['return']}, -quantity, quantity) AS qty,
                           if(op_ref = {$lit['return']}, -revenue, revenue) AS rev
                    FROM {$db}.src_sales
                    WHERE {$this->validCheck()}
                ) AS a
                ASOF LEFT JOIN {$db}.src_cost AS c
                    ON a.store_ref = c.store_ref AND a.nom_ref = c.nom_ref AND a.sale_day >= c.cost_day
            ) AS s
            LEFT JOIN {$db}.src_nomenclature AS n ON n.ref = s.nom_ref
            LEFT JOIN {$db}.src_stores AS st ON st.ref = s.store_ref
            LEFT JOIN {$db}.src_categories AS cat ON cat.ref = n.{$categoryRef}
        ");

        $this->pulse();

        $built = $this->clickHouse->query(
            'SELECT count() AS rows, sum(revenue) AS revenue, uniqExact(document_id) AS documents, '
            ."uniqExact(sku) AS skus, countIf(sku = '') AS without_sku, countIf(warehouse = '') AS without_store, "
            ."countIf(category = '') AS without_category, countIf(cost = 0) AS without_cost, "
            ."min(date) AS first_day, max(date) AS last_day FROM {$db}.sales_new",
        )[0] ?? [];

        if ($staged === [] || $built === []) {
            throw new RuntimeException('Сверка продаж не выполнена: витрина не ответила на проверочный запрос. Витрина не тронута.');
        }

        $this->assertSame('строк продаж', (int) ($staged['used'] ?? 0), (int) ($built['rows'] ?? 0));
        $this->assertClose('выручка', (float) ($staged['revenue'] ?? 0), (float) ($built['revenue'] ?? 0));

        $rows = (int) ($built['rows'] ?? 0);
        $warnings = [];

        $skipped = (int) ($staged['total'] ?? 0) - (int) ($staged['used'] ?? 0);

        if ($skipped > 0) {
            $warnings[] = sprintf('%s строк чеков не учтены: чек отложен или аннулирован', number_format($skipped, 0, ',', ' '));
        }

        foreach ([
            'without_sku' => 'строк продаж, товар которых не найден в справочнике',
            'without_store' => 'строк продаж, магазин которых не найден в справочнике',
            'without_category' => 'строк продаж без категории',
            'without_cost' => 'строк продаж без себестоимости (маржа по ним равна выручке)',
        ] as $key => $text) {
            $count = (int) ($built[$key] ?? 0);

            if ($count > 0) {
                $warnings[] = sprintf('%s %s из %s: %.1f%%', number_format($count, 0, ',', ' '), $text, number_format($rows, 0, ',', ' '), 100 * $count / max(1, $rows));
            }
        }

        return [[
            'rows' => $rows,
            'revenue' => round((float) ($built['revenue'] ?? 0), 2),
            'documents' => (int) ($built['documents'] ?? 0),
            'skus' => (int) ($built['skus'] ?? 0),
            'first_day' => (string) ($built['first_day'] ?? ''),
            'last_day' => (string) ($built['last_day'] ?? ''),
        ], $warnings];
    }

    /**
     * Остатки: подписываются магазином склада и складываются по паре «артикул — подпись».
     *
     * Складывать нужно, потому что у магазина может быть несколько складов, а в таблице остатков
     * пара «артикул — склад» уникальна: без сложения одна из строк пропадала бы при слиянии.
     *
     * Себестоимость единицы (unit_cost) берётся из регистра себестоимости 1С для всех товаров остатка,
     * в том числе не продававшихся: сначала запись того же магазина, что и склад строки, иначе последняя
     * запись по товару среди всех магазинов; нет записи вовсе — 0. Цена продажи (price) от неё не зависит.
     *
     * @return array{0: array<string, int|float|string>, 1: list<string>}
     */
    private function buildStock(bool $salesLoaded): array
    {
        $db = $this->database();

        // Цена остатка — последняя цена продажи. Когда продажи в этой выгрузке не грузились,
        // она берётся из действующей номенклатуры витрины.
        $price = $salesLoaded
            ? $this->lastPriceSubquery()
            : "SELECT ref_key AS nom_ref, price FROM {$db}.nomenclature";

        // Условный остаток: для товаров собственного производства без учёта 1С держит «бесконечный»
        // остаток порядка миллиона и больше. Это не товар на полке, и в суммы он попасть не должен.
        $limit = $this->virtualQuantityLimit();

        $staged = $this->clickHouse->query(
            "SELECT countIf(quantity < {$limit}) AS total, sumIf(quantity, quantity < {$limit}) AS total_quantity, "
            ."sumIf(reserved, quantity < {$limit}) AS total_reserved, countIf(quantity >= {$limit}) AS virtual_rows FROM {$db}.src_stock",
        )[0] ?? [];

        $this->clickHouse->command("
            INSERT INTO {$db}.stock_new (sku, product_name, category, warehouse, quantity, reserved, price, updated_at, line_id, period, unit_cost)
            SELECT n.sku, n.name, ifNull(c.name, ''), ifNull(nullIf(st.name, ''), w.name),
                   sum(s.quantity), sum(s.reserved), any(ifNull(p.price, 0)), now(),
                   cityHash64(concat(n.sku, '#', ifNull(nullIf(st.name, ''), w.name))), today(),
                   any(if(ifNull(uc.unit_cost, 0) > 0, uc.unit_cost, ifNull(un.latest_cost, 0)))
            FROM {$db}.src_stock AS s
            LEFT JOIN {$db}.src_nomenclature AS n ON n.ref = s.nom_ref
            LEFT JOIN {$db}.src_categories AS c ON c.ref = n.{$this->categoryColumn()}
            LEFT JOIN {$db}.src_warehouses AS w ON w.ref = s.wh_ref
            LEFT JOIN {$db}.src_stores AS st ON st.ref = w.store_ref
            LEFT JOIN ({$price}) AS p ON p.nom_ref = s.nom_ref
            LEFT JOIN {$db}.src_stock_cost AS uc ON uc.nom_ref = s.nom_ref AND uc.store_ref = w.store_ref
            LEFT JOIN (
                SELECT nom_ref, argMax(unit_cost, cost_from) AS latest_cost FROM {$db}.src_stock_cost GROUP BY nom_ref
            ) AS un ON un.nom_ref = s.nom_ref
            WHERE s.quantity < {$limit}
            GROUP BY n.sku, n.name, ifNull(c.name, ''), ifNull(nullIf(st.name, ''), w.name)
        ");

        $this->pulse();

        $built = $this->clickHouse->query(
            'SELECT count() AS rows, sum(quantity) AS total_quantity, sum(reserved) AS total_reserved, uniqExact(sku) AS skus, '
            ."uniqExact(warehouse) AS warehouses, countIf(sku = '') AS without_sku, countIf(warehouse = '') AS without_warehouse, "
            ."countIf(quantity < 0) AS negative, countIf(quantity > 0 AND unit_cost = 0) AS without_cost, countIf(quantity > 0) AS positive FROM {$db}.stock_new",
        )[0] ?? [];

        // Пустой ответ витрины — это не «ноль», а сбой запроса: сверять нечем, и молча идти дальше нельзя.
        if ($staged === [] || $built === []) {
            throw new RuntimeException('Сверка остатков не выполнена: витрина не ответила на проверочный запрос. Витрина не тронута.');
        }

        $this->assertClose('остаток, количество', (float) ($staged['total_quantity'] ?? 0), (float) ($built['total_quantity'] ?? 0), 0.01);
        $this->assertClose('остаток, резерв', (float) ($staged['total_reserved'] ?? 0), (float) ($built['total_reserved'] ?? 0), 0.01);

        $rows = (int) ($built['rows'] ?? 0);
        $warnings = [];

        $virtual = (int) ($staged['virtual_rows'] ?? 0);

        if ($virtual > 0) {
            $warnings[] = sprintf(
                '%s строк остатков не загружено: количество от %s — условный остаток товаров собственного производства, не реальный товар',
                number_format($virtual, 0, ',', ' '),
                number_format($limit, 0, ',', ' '),
            );
        }

        $positive = (int) ($built['positive'] ?? 0);
        $withoutCost = (int) ($built['without_cost'] ?? 0);

        if ($withoutCost > 0) {
            $warnings[] = sprintf(
                '%s строк остатков с положительным количеством без себестоимости (нет записи в регистре) из %s: %.1f%%',
                number_format($withoutCost, 0, ',', ' '),
                number_format($positive, 0, ',', ' '),
                100 * $withoutCost / max(1, $positive),
            );
        }

        foreach ([
            'without_sku' => 'строк остатков, товар которых не найден в справочнике',
            'without_warehouse' => 'строк остатков, склад которых не найден в справочнике',
            'negative' => 'строк остатков с отрицательным количеством (так в учёте 1С)',
        ] as $key => $text) {
            $count = (int) ($built[$key] ?? 0);

            if ($count > 0) {
                $warnings[] = sprintf('%s %s из %s: %.1f%%', number_format($count, 0, ',', ' '), $text, number_format($rows, 0, ',', ' '), 100 * $count / max(1, $rows));
            }
        }

        return [[
            'stock_rows' => $rows,
            'stock_skus' => (int) ($built['skus'] ?? 0),
            'stock_warehouses' => (int) ($built['warehouses'] ?? 0),
            'stock_without_cost' => $withoutCost,
        ], $warnings];
    }

    /**
     * Количество, начиная с которого остаток считается условным, а не реальным.
     */
    private function virtualQuantityLimit(): int
    {
        return max(1, (int) config('one-c-exchange.sqlserver_retail.stock_totals.virtual_quantity_from', 90000));
    }

    private function categoryColumn(): string
    {
        return config('one-c-exchange.sqlserver_retail.category_source') === 'group' ? 'group_ref' : 'category_ref';
    }

    /**
     * Последняя цена продажи единицы товара за окно: цена справочника и остатка в этой выгрузке.
     */
    private function lastPriceSubquery(): string
    {
        $db = $this->database();
        $lit = $this->checkLiterals();

        return "SELECT nom_ref, argMax(revenue / quantity, sale_day) AS price FROM {$db}.src_sales "
            ."WHERE {$this->validCheck()} AND op_ref = {$lit['sale']} AND quantity > 0 AND revenue > 0 GROUP BY nom_ref";
    }

    /**
     * Подменить действующие таблицы собранными: одна операция на таблицу, без «половинчатого» состояния.
     *
     * @param  list<string>  $tables
     */
    private function swap(array $tables): void
    {
        $db = $this->database();

        foreach ($tables as $table) {
            $this->clickHouse->command("EXCHANGE TABLES {$db}.{$table}_new AND {$db}.{$table}");
            $this->clickHouse->command("DROP TABLE IF EXISTS {$db}.{$table}_new");
            $this->pulse();
        }

        $this->say('  витрина подменена');
    }

    public function unitemizedQuery(DateTimeImmutable $from, DateTimeImmutable $to): string
    {
        $checks = config('one-c-exchange.sqlserver_retail.checks');
        $headers = $this->safeTable($checks['header_table']);
        $lines = $this->safeTable($checks['lines_table']);
        $h = array_map($this->safeColumn(...), $checks['header_columns']);
        $parent = $this->safeColumn($checks['lines_columns']['header']);
        $op = "CONVERT(uniqueidentifier,h.{$h['operation']})";
        $lit = $this->checkLiterals();
        $offset = $this->offset();
        $start = $from->modify("+{$offset} years")->format('Ymd');
        $end = $to->modify('+1 day')->modify("+{$offset} years")->format('Ymd');

        return "SELECT CONVERT(char(10),DATEADD(year,-{$offset},h.{$h['date']}),23) AS sale_day, DATEPART(hour,h.{$h['date']}) AS sale_hour, "
            ."LOWER(CONVERT(varchar(36),CONVERT(uniqueidentifier,h.{$h['id']}))) AS doc, "
            ."LOWER(CONVERT(varchar(36),CONVERT(uniqueidentifier,h.{$h['store']}))) AS store_ref, "
            ."CASE WHEN {$op}={$lit['return']} THEN -h.{$h['amount']} ELSE h.{$h['amount']} END AS revenue "
            ."FROM {$headers} h WHERE h.{$h['date']} >= '{$start}' AND h.{$h['date']} < '{$end}' "
            ."AND h.{$h['posted']}=0x01 AND h.{$h['marked']}=0x00 AND {$op} IN ({$lit['sale']},{$lit['return']}) "
            ."AND CONVERT(uniqueidentifier,h.{$h['status']}) IN ({$lit['valid']}) "
            ."AND NOT EXISTS (SELECT 1 FROM {$lines} l WHERE h.{$h['id']}=l.{$parent})";
    }

    /**
     * Чеки, у которых в 1С нет товарных строк. При замене витрины прежние строки не переносятся: они могли прийти из другой
     * базы. Чек, дату которого в 1С перенесли в перечитанные дни, остаётся один раз — со свежей датой.
     */
    private function refreshUnitemized(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to, bool $preserveHistory): void
    {
        $db = $this->database();
        $table = "{$db}.sales_unitemized";
        $day = $from->format('Y-m-d');
        $this->clickHouse->command("CREATE TABLE IF NOT EXISTS {$table} (sale_day Date,sale_hour UInt8,doc String,store_ref String,revenue Float64) ENGINE=MergeTree ORDER BY (sale_day,doc)");
        $this->prepareShadows(['sales_unitemized']);
        $expected = $this->stageChunk($settings, 'sales_unitemized_new', ['sale_day', 'sale_hour', 'doc', 'store_ref', 'revenue'], $this->unitemizedQuery($from, $to), null);
        if ($preserveHistory) {
            $this->clickHouse->command("INSERT INTO {$table}_new SELECT * FROM {$table} WHERE sale_day < '{$day}' AND doc NOT IN (SELECT doc FROM {$table}_new)");
        }
        $row = $this->clickHouse->query("SELECT countIf(sale_day >= '{$day}') AS unitemized_rows, count()-uniqExact(doc) AS duplicates FROM {$table}_new")[0] ?? [];
        $this->assertSame('чеки без товарных строк', $expected, (int) ($row['unitemized_rows'] ?? -1));
        $this->assertSame('повторные чеки без товарных строк', 0, (int) ($row['duplicates'] ?? -1));
    }

    /**
     * Витрина уже держит продажи этой базы: их историю надо сохранить, а не заменить окном загрузки.
     *
     * @throws RuntimeException витрина не ответила: решать «сохранить или заменить» вслепую нельзя
     */
    public function holdsSalesOf(OneCSetting $settings): bool
    {
        $state = $this->clickHouse->query("SELECT maxOrNull(date) AS latest_sale FROM {$this->database()}.sales")[0] ?? [];

        if (! array_key_exists('latest_sale', $state)) {
            throw new RuntimeException('Не удалось установить дату последней продажи.');
        }

        return $state['latest_sale'] !== null && $this->recordedSource() === self::sourceUrl($settings);
    }

    /**
     * Сколько дней перечитать: пропущенные с последней продажи и ещё дни, за которые чеки приходят задним числом.
     */
    public function refreshDays(OneCSetting $settings, DateTimeImmutable $today, int $initialDays): int
    {
        $db = $this->database();
        $state = $this->clickHouse->query("SELECT maxOrNull(date) AS latest_sale FROM {$db}.sales")[0] ?? [];
        if (! array_key_exists('latest_sale', $state)) {
            throw new RuntimeException('Не удалось установить дату последней продажи.');
        }
        if ($state['latest_sale'] === null) {
            return $initialDays;
        }
        $this->assertSameSource($settings);
        $latest = new DateTimeImmutable($state['latest_sale'], $today->getTimezone());
        if ($latest > $today) {
            throw new RuntimeException('В витрине есть продажи из будущего. Обновление остановлено.');
        }

        return min(400, (int) $latest->diff($today)->days + max(1, (int) config('one-c.sqlserver.reread_days', 31)));
    }

    private function preserveSales(OneCSetting $settings, DateTimeImmutable $from, int $freshRows): int
    {
        $db = $this->database();
        $day = $from->format('Y-m-d');
        if ($freshRows < 1) {
            throw new RuntimeException('Свежая выгрузка чеков пуста. Предыдущие продажи сохранены.');
        }
        $current = $this->clickHouse->query('SELECT count() AS existing_rows, '
            ."uniqExactIf(date,date >= '{$day}' AND date NOT IN (SELECT DISTINCT date FROM {$db}.sales_new)) AS missing_days FROM {$db}.sales")[0] ?? [];
        $this->assertSame('пропущенные дни продаж', 0, (int) ($current['missing_days'] ?? -1));
        if ((int) $current['existing_rows'] > 0) {
            $this->assertSameSource($settings);
        }

        return $this->keepHistory('sales', $from, $freshRows);
    }

    private function recordOrigin(OneCSetting $settings, int $salesRows, bool $full): void
    {
        $this->clickHouse->insert('etl_runs', [[
            'finished_at' => now()->format('Y-m-d H:i:s'),
            'source_base_url' => self::sourceUrl($settings),
            'source_odata_url' => '',
            'sales_rows' => $salesRows,
            'full_reload' => (int) $full,
        ]]);
    }

    private function createStage(): void
    {
        $this->dropStage();
        $db = $this->database();

        $this->clickHouse->command("CREATE TABLE {$db}.src_nomenclature (ref String, sku String, name String, article String, is_weighed UInt8, is_marked UInt8, category_ref String, group_ref String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.src_categories (ref String, name String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.src_stores (ref String, code String, name String, area Float64) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.src_warehouses (ref String, name String, store_ref String) ENGINE = MergeTree ORDER BY ref");
        $this->clickHouse->command("CREATE TABLE {$db}.src_cost (cost_day Date, store_ref String, nom_ref String, price Float64) ENGINE = MergeTree ORDER BY (store_ref, nom_ref, cost_day)");
        $this->clickHouse->command("CREATE TABLE {$db}.src_sales (sale_day Date, sale_hour UInt8, doc String, store_ref String, op_ref String, status_ref String, nom_ref String, quantity Float64, revenue Float64) ENGINE = MergeTree ORDER BY (sale_day, doc)");
        $this->clickHouse->command("CREATE TABLE {$db}.src_stock (wh_ref String, nom_ref String, quantity Float64, reserved Float64) ENGINE = MergeTree ORDER BY (wh_ref, nom_ref)");
        $this->clickHouse->command("CREATE TABLE {$db}.src_stock_cost (nom_ref String, store_ref String, cost_from Date, unit_cost Float64) ENGINE = MergeTree ORDER BY (nom_ref, store_ref)");
    }

    /**
     * Недособранные копии таблиц после отказа: действующим таблицам они не мешают, но занимают место, как сами продажи.
     *
     * @param  list<string>  $tables
     */
    private function dropShadows(array $tables): void
    {
        foreach ($tables as $table) {
            $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s_new', $this->database(), $table));
        }
    }

    private function dropStage(): void
    {
        foreach (self::STAGE_TABLES as $table) {
            $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s', $this->database(), $table));
        }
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
            throw new RuntimeException(sprintf('Сверка не сошлась: %s — прочитано %d, собрано %d. Витрина не тронута.', $what, $expected, $got));
        }
    }

    private function assertClose(string $what, float $expected, float $got, float $tolerance = self::REVENUE_TOLERANCE): void
    {
        // Суммы дробных чисел зависят от порядка сложения: при 10^13 расхождение в сотые — шум округления,
        // поэтому к абсолютному допуску добавлен относительный (одна миллиардная).
        $limit = max($tolerance, 1e-9 * max(abs($expected), abs($got)));

        if (abs($expected - $got) > $limit) {
            throw new RuntimeException(sprintf('Сверка не сошлась: %s — прочитано %.2f, собрано %.2f. Витрина не тронута.', $what, $expected, $got));
        }
    }

    private function say(string $message): void
    {
        $this->pulse();
        ($this->log)($message);
    }
}
