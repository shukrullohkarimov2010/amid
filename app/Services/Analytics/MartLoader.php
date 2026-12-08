<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\ReadsExchangeSchema;
use App\Contracts\StreamsExchangeRows;
use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ExchangeMapping;
use App\Support\TabSeparated;
use DateTimeImmutable;
use Throwable;

/**
 * Полная замена витрины данными подключённой базы — быстро, безопасно и со сверкой.
 *
 * Прежняя выгрузка очищала витрину и заливала поверх: часы работы чат отвечал
 * по половине данных, а обрыв на день семьсот двадцатый означал начало заново.
 * Здесь иначе.
 *
 *  1. Всё заливается в теневые таблицы (`sales_new` и так далее). Боевая витрина
 *     не трогается, и чат отвечает по прежним полным данным.
 *  2. Каждый день продаж сверяется с источником сразу после заливки: число
 *     строк и суммы выручки, количества и себестоимости. Не сошлось — день
 *     перезаливается один раз, потом выгрузка останавливается и называет день.
 *  3. После каждого сверенного дня сохраняется контрольная точка: оборвавшуюся
 *     выгрузку продолжают с последнего дня, а не с первого.
 *  4. Подмена — атомарная (EXCHANGE TABLES), и только после того, как всё сошлось.
 *     Прежние данные остаются в `*_prev` до следующей выгрузки.
 *
 * Требование одно: в витрине оказывается всё, что было в источнике, и это
 * проверено, а не предположено.
 */
final class MartLoader
{
    /** Пауза между попытками, если витрина на миг не приняла соединение. */
    private const RETRY_PAUSES = [5, 15, 30, 60];

    /** Допуск суммы за день: Float64 против DECIMAL, копейки не должны теряться. */
    private const DAY_TOLERANCE = 0.05;

    /** Как часто обновляется строка стадии в состоянии выгрузки (в днях). */
    private const PROGRESS_EVERY_DAYS = 5;

    /** Сколько дней уходит в витрину одним запросом и до скольких строк пачка растёт. */
    private const BATCH_DAYS = 7;

    private const BATCH_MAX_ROWS = 200000;

    /** @var callable(string): void */
    private $log;

    /** @var list<string> */
    private array $warnings = [];

    private int $batchDays = self::BATCH_DAYS;

    /**
     * Справочники без расчётов: сущность => [род. падеж, им. падеж множ. числа].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const CATALOGS = [
        'stores' => ['магазинов', 'магазины'],
        'department_list' => ['отделов', 'отделы'],
    ];

    /** Все сущности выгрузки: порядок — порядок загрузки. */
    public const ENTITIES = ['nomenclature', 'stock', 'sales', 'stores', 'department_list'];

    public function __construct(
        private readonly StreamsExchangeRows $source,
        private readonly ReadsExchangeSchema $schema,
        private readonly ExchangeMapping $mapping,
        private readonly ClickHouseService $clickHouse,
        private readonly MartSync $sync,
    ) {
        $this->log = static function (string $message): void {};
    }

    /**
     * Заменить витрину данными источника.
     *
     * @param  list<string>  $entities  nomenclature, stock, sales, stores
     * @param  (callable(string): void)|null  $log
     * @return array<string, mixed> отчёт: что загружено и сошлось ли
     *
     * @throws MartMismatchException если загруженное не совпало с источником
     */
    public function replace(OneCSetting $settings, array $entities, ?callable $log = null): array
    {
        $this->log = $log ?? static function (string $message): void {};
        $this->warnings = [];
        $started = microtime(true);
        $database = $this->database();

        // Столбец line_id и таблица stores создаются, если их ещё нет.
        $this->clickHouse->ensureTables();

        $fingerprint = $settings->dataSourceFingerprint();
        $checkpoint = $this->sync->checkpoint();

        $resume = $checkpoint !== null
            && ($checkpoint['fingerprint'] ?? null) === $fingerprint
            && ($checkpoint['entities'] ?? null) === $entities;

        if (! $resume) {
            foreach (self::ENTITIES as $entity) {
                $this->dropTable($entity.'_new');
            }

            $checkpoint = ['fingerprint' => $fingerprint, 'entities' => $entities, 'done' => [], 'sales_day' => null, 'sales_rows' => 0, 'sales_revenue' => 0.0];
            $this->sync->saveCheckpoint($checkpoint);
        } else {
            $this->say('Продолжаю оборвавшуюся выгрузку: уже сверено '.implode(', ', $checkpoint['done'] ?: ['ничего целиком']).($checkpoint['sales_day'] ? ', продажи по '.$checkpoint['sales_day'] : '').'.');
        }

        // Прежнюю «предыдущую» копию убираем: она нужна только до следующей выгрузки.
        foreach ($entities as $entity) {
            $this->dropTable($entity.'_prev');
        }

        $stats = [];

        foreach ($entities as $entity) {
            if (in_array($entity, $checkpoint['done'], true)) {
                $stats[$entity] = $checkpoint['stats'][$entity] ?? [];

                continue;
            }

            $this->sync->progress(match ($entity) {
                'nomenclature' => 'справочник товаров',
                'stock' => 'остатки',
                'sales' => 'продажи',
                'stores' => 'магазины',
                'department_list' => 'отделы',
                default => $entity,
            });
            $keep = $resume && $entity === 'sales' && ! empty($checkpoint['sales_day']) && $this->exists($entity.'_new');
            $this->prepareShadow($entity, $keep);

            $stats[$entity] = match ($entity) {
                'nomenclature' => $this->loadNomenclature($settings),
                'stock' => $this->loadStock($settings),
                'sales' => $this->loadSales($settings, $checkpoint),
                'stores', 'department_list' => $this->loadCatalog($settings, $entity),
                default => [],
            };

            $checkpoint = $this->sync->checkpoint() ?? $checkpoint;
            $checkpoint['done'][] = $entity;
            $checkpoint['stats'][$entity] = $stats[$entity];
            $this->sync->saveCheckpoint($checkpoint);
        }

        // Всё сошлось — подмена. Раньше этого места витрина не менялась.
        $this->say('Всё сверено с источником, подменяю таблицы витрины.');

        foreach ($entities as $entity) {
            if (($stats[$entity]['skipped'] ?? false) === true) {
                continue;
            }

            $this->clickHouse->command(sprintf('EXCHANGE TABLES %s.%s AND %s.%s_new', $database, $entity, $database, $entity));
            $this->clickHouse->command(sprintf('RENAME TABLE %s.%s_new TO %s.%s_prev', $database, $entity, $database, $entity));
        }

        // Дошли до конца: докачивать больше нечего.
        $this->sync->clearCheckpoint();

        $seconds = round(microtime(true) - $started, 1);
        $report = $this->report($stats, $seconds, $this->coverage($settings));
        $this->sync->saveReport($report);

        return $report;
    }

    /** Сколько дней собирать в одну отправку (для проверки докачки между пачками). */
    public function batchingDays(int $days): self
    {
        $this->batchDays = max(1, $days);

        return $this;
    }

    public function say(string $message): void
    {
        ($this->log)($message);
    }

    /* ------------------------------------------------------------------ */
    /* Справочник и остатки */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    private function loadNomenclature(OneCSetting $settings): array
    {
        $columns = $this->mapping->columnsOf('nomenclature');
        $table = $this->mapping->tableOf('nomenclature');

        $select = [];

        foreach ($columns as $target => $source) {
            $select[] = sprintf('`%s` AS `%s`', $source, $target);
        }

        $optional = $this->presentOptional($settings, 'nomenclature');

        foreach ($optional as $target => $source) {
            $select[] = sprintf('`%s` AS `%s`', $source, $target);
        }

        $sql = sprintf('SELECT %s FROM `%s`', implode(', ', $select), $table);
        $names = ['sku', 'name', 'category', 'unit', 'price', 'article', 'is_active', ...array_keys($optional)];
        $rows = 0;

        foreach ($this->source->stream($settings, $sql) as $batch) {
            $lines = [];

            foreach ($batch as $row) {
                $line = [
                    (string) $row['sku'], (string) $row['name'], (string) $row['category'], (string) $row['unit'],
                    (float) $row['price'], (string) $row['sku'], 1,
                ];

                foreach (array_keys($optional) as $target) {
                    $line[] = $this->cast($target, $row[$target] ?? null);
                }

                $lines[] = $line;
            }

            $rows += $this->insert('nomenclature_new', $names, $lines);
            $this->sync->heartbeat();
        }

        // Сверка с источником: справочник совпадает по числу позиций и сумме цен.
        $priceColumn = $columns['price'];
        $expected = $this->source->select($settings, sprintf('SELECT COUNT(*) AS c, COALESCE(SUM(`%s`), 0) AS s FROM `%s`', $priceColumn, $table))[0] ?? [];
        $got = $this->clickHouse->command(sprintf('SELECT count() AS c, sum(`price`) AS s FROM %s.nomenclature_new FINAL', $this->database()))[0] ?? [];

        $this->assertSame('справочник товаров', (int) ($expected['c'] ?? -1), (int) ($got['c'] ?? -2), 'позиций');
        $this->assertClose('справочник товаров', (float) ($expected['s'] ?? 0), (float) ($got['s'] ?? 0), 'сумме цен', 0.5);

        $this->say(sprintf('  справочник: %s позиций — сверено', number_format($rows, 0, ',', ' ')));

        return ['rows' => $rows];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadStock(OneCSetting $settings): array
    {
        $stock = $this->mapping->columnsOf('stock');
        $stockTable = $this->mapping->tableOf('stock');
        $catalog = $this->mapping->columnsOf('nomenclature');
        $catalogTable = $this->mapping->tableOf('nomenclature');
        $joinKey = (string) config('one-c-exchange.stock.nomenclature_key_column');

        // Регистр хранит ссылку на номенклатуру, а витрине нужен артикул
        // и наименование — поэтому соединение со справочником.
        $optional = $this->presentOptional($settings, 'stock');
        $extra = '';

        foreach ($optional as $target => $source) {
            $extra .= sprintf(', s.`%s` AS %s', $source, $target);
        }

        $sql = sprintf(
            'SELECT c.`%s` AS sku, c.`%s` AS product_name, c.`%s` AS category, '
                .'s.`%s` AS warehouse, s.`%s` AS quantity, c.`%s` AS price, s.`%s` AS period%s '
                .'FROM `%s` s JOIN `%s` c ON c.`%s` = s.`%s`',
            $catalog['sku'], $catalog['name'], $catalog['category'],
            $stock['warehouse'], $stock['quantity'], $catalog['price'], $stock['period'], $extra,
            $stockTable, $catalogTable, $joinKey, $stock['nomenclature_key'],
        );

        $stamp = now()->format('Y-m-d H:i:s');
        $names = ['sku', 'product_name', 'category', 'warehouse', 'quantity', 'reserved', 'price', 'updated_at', 'period', ...array_keys($optional)];
        $rows = 0;
        $quantity = 0.0;

        foreach ($this->source->stream($settings, $sql) as $batch) {
            $lines = [];

            foreach ($batch as $row) {
                $quantity += (float) $row['quantity'];
                $line = [
                    (string) $row['sku'], (string) $row['product_name'], (string) $row['category'], (string) $row['warehouse'],
                    (float) $row['quantity'], 0.0, (float) $row['price'], $stamp, $this->cast('period', $row['period'] ?? null),
                ];

                foreach (array_keys($optional) as $target) {
                    $line[] = $this->cast($target, $row[$target] ?? null);
                }

                $lines[] = $line;
            }

            $rows += $this->insert('stock_new', $names, $lines);
            $this->sync->heartbeat();
        }

        // Источник считается по самому регистру, а не по результату соединения:
        // строка остатка, у которой нет товара в справочнике, при соединении
        // пропадает молча, и сверка обязана это заметить.
        $expected = $this->source->select($settings, sprintf('SELECT COUNT(*) AS c, COALESCE(SUM(`%s`), 0) AS s FROM `%s`', $stock['quantity'], $stockTable))[0] ?? [];
        $got = $this->clickHouse->command(sprintf('SELECT count() AS c, sum(`quantity`) AS s FROM %s.stock_new FINAL', $this->database()))[0] ?? [];

        $this->assertSame('остатки', (int) ($expected['c'] ?? -1), (int) ($got['c'] ?? -2), 'строк (остатки без товара в справочнике или с повторяющимся ключом не загружаются)');
        $this->assertClose('остатки', (float) ($expected['s'] ?? 0), (float) ($got['s'] ?? 0), 'сумме количества', 0.5);

        if (isset($optional['line_id'])) {
            // Номера строк источника: их сумма не сойдётся, если хоть одна строка
            // пришла с чужим номером или потерялась.
            $ids = $this->source->select($settings, sprintf('SELECT COUNT(*) AS c, COALESCE(SUM(`%s`), 0) AS s FROM `%s`', $optional['line_id'], $stockTable))[0] ?? [];
            $gotIds = $this->clickHouse->command(sprintf('SELECT count() AS c, sum(`line_id`) AS s FROM %s.stock_new FINAL', $this->database()))[0] ?? [];
            $this->assertClose('остатки', (float) ($ids['s'] ?? 0), (float) ($gotIds['s'] ?? 0), 'сумме номеров строк', 0.5);
        }

        $this->say(sprintf('  остатки: %s строк — сверено', number_format($rows, 0, ',', ' ')));

        return ['rows' => $rows, 'quantity' => round($quantity, 3)];
    }

    /**
     * Справочник без расчётов (магазины, отделы) — необязательная сущность:
     * нет таблицы, нет и загрузки.
     *
     * @return array<string, mixed>
     */
    private function loadCatalog(OneCSetting $settings, string $entity): array
    {
        [$genitive, $nominative] = self::CATALOGS[$entity];
        $table = $this->mapping->tableOf($entity);
        $columns = $this->mapping->columnsOf($entity);
        $present = $table === '' ? [] : array_map('mb_strtolower', $this->schema->columns($settings, $table));

        $missing = array_filter($columns, static fn (string $column): bool => ! in_array(mb_strtolower($column), $present, true));

        if ($present === [] || $missing !== []) {
            $this->warnings[] = $present === []
                ? sprintf('Таблицы %s «%s» в источнике нет — %s не загружены.', $genitive, $table, $nominative)
                : sprintf('В таблице %s «%s» нет колонок %s — %s не загружены.', $genitive, $table, implode(', ', $missing), $nominative);
            $this->say(sprintf('  %s: пропущены (нет в источнике)', $nominative));
            $this->dropTable($entity.'_new');

            return ['rows' => 0, 'skipped' => true];
        }

        $columns = [...$columns, ...$this->presentOptional($settings, $entity)];
        $select = [];

        foreach ($columns as $target => $source) {
            $select[] = sprintf('`%s` AS `%s`', $source, $target);
        }

        $names = array_keys($columns);
        $rows = 0;

        foreach ($this->source->stream($settings, sprintf('SELECT %s FROM `%s`', implode(', ', $select), $table)) as $batch) {
            $lines = [];

            foreach ($batch as $row) {
                $lines[] = array_map(fn (string $target): mixed => $this->cast($target, $row[$target] ?? null), $names);
            }

            $rows += $this->insert($entity.'_new', $names, $lines);
        }

        $expected = (int) ($this->source->select($settings, sprintf('SELECT COUNT(*) AS c FROM `%s`', $table))[0]['c'] ?? -1);
        $got = (int) ($this->clickHouse->command(sprintf('SELECT count() AS c FROM %s.%s_new', $this->database(), $entity))[0]['c'] ?? -2);
        $this->assertSame($nominative, $expected, $got, 'строк');

        $this->say(sprintf('  %s: %d — сверено', $nominative, $rows));

        return ['rows' => $rows];
    }

    /**
     * Необязательные колонки сущности, которые в источнике есть на самом деле.
     *
     * @return array<string, string> колонка витрины => колонка источника
     */
    private function presentOptional(OneCSetting $settings, string $entity): array
    {
        $table = $this->mapping->tableOf($entity);
        $present = $table === '' ? [] : array_map('mb_strtolower', $this->schema->columns($settings, $table));

        return array_filter(
            $this->mapping->optionalColumnsOf($entity),
            static fn (string $column): bool => in_array(mb_strtolower($column), $present, true),
        );
    }

    /**
     * Значение источника в тип столбца витрины.
     */
    private function cast(string $target, mixed $value): mixed
    {
        if (in_array($target, ['price', 'quantity', 'area_m2'], true)) {
            return (float) $value;
        }

        if (in_array($target, ['line_id', 'is_distribution_center', 'is_folder'], true)) {
            $text = mb_strtolower(trim((string) $value));

            // Признак в источнике бывает и числом, и словом.
            return match ($text) {
                'true', 'да', 'yes' => 1,
                'false', 'нет', 'no' => 0,
                default => (int) $value,
            };
        }

        if (in_array($target, ['opened', 'period'], true)) {
            $date = trim((string) $value);

            return $date === '' || str_starts_with($date, '0000') ? null : substr($date, 0, 10);
        }

        return (string) $value;
    }

    /* ------------------------------------------------------------------ */
    /* Продажи */
    /* ------------------------------------------------------------------ */

    /**
     * Что читать из таблицы продаж источника и в каком порядке складывать.
     *
     * @return array{table: string, columns: array<string, string>, select: list<string>, names: list<string>, line_id: bool}
     */
    private function salesContext(OneCSetting $settings): array
    {
        $columns = $this->mapping->columnsOf('sales');
        $table = $this->mapping->tableOf('sales');
        $optional = $this->mapping->optionalColumnsOf('sales');
        $present = array_map('mb_strtolower', $this->schema->columns($settings, $table));
        $lineId = isset($optional['line_id']) && in_array(mb_strtolower($optional['line_id']), $present, true) ? $optional['line_id'] : null;

        $names = ['date', 'sku', 'product_name', 'category', 'warehouse', 'document_id', 'quantity', 'revenue', 'cost', 'margin'];
        $select = [];

        foreach ($columns as $target => $source) {
            $select[] = sprintf('`%s` AS `%s`', $source, $target);
        }

        if ($lineId !== null) {
            $select[] = sprintf('`%s` AS `line_id`', $lineId);
            $names[] = 'line_id';
        }

        return ['table' => $table, 'columns' => $columns, 'select' => $select, 'names' => $names, 'line_id' => $lineId !== null];
    }

    /**
     * Перечитать окно дней из источника, не открывая витрину наполовину.
     *
     * Прежнее автообновление сбрасывало партицию дня и заливало её заново: если
     * процесс обрывали между сбросом и концом заливки (а планировщик Windows
     * так и делал), день оставался неполным — 30 000 строк из 30 687 — и чат
     * отвечал по нему, пока следующий запуск не доходил до конца. Здесь иначе:
     *
     *  1. день заливается в отдельную таблицу `sales_stage`;
     *  2. сверяется с источником: число строк и суммы выручки, количества, себестоимости;
     *  3. и только после этого одной операцией REPLACE PARTITION заменяет день
     *     в боевой таблице. Операция атомарна: читатель видит либо старый день,
     *     либо новый, но не половину.
     *
     * Оборванный процесс оставляет после себя лишь таблицу `sales_stage`, которую
     * следующий запуск удаляет. Боевая витрина при этом не затронута.
     *
     * @param  (callable(string): void)|null  $log
     * @return array{rows: int, revenue: float, days: int, replaced: int}
     *
     * @throws MartMismatchException если день не сошёлся с источником после повторной заливки
     */
    public function refreshSales(OneCSetting $settings, DateTimeImmutable $from, DateTimeImmutable $to, ?callable $log = null): array
    {
        $this->log = $log ?? static function (string $message): void {};
        $database = $this->database();
        $context = $this->salesContext($settings);
        $rows = 0;
        $revenue = 0.0;
        $days = 0;
        $replaced = 0;

        $this->clickHouse->ensureTables();
        $this->dropTable('sales_stage');
        $this->clickHouse->command(sprintf('CREATE TABLE %s.sales_stage AS %s.sales', $database, $database));

        try {
            for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
                [$expected, $lines] = $this->readDay($settings, $context, $day);
                $partition = $day->format('Ymd');

                if ($expected['c'] === 0) {
                    // День, опустевший в источнике, обязан опустеть и в витрине:
                    // но только после того, как источник сам сказал «ноль строк».
                    $this->clickHouse->command(sprintf('ALTER TABLE %s.sales DROP PARTITION %s', $database, $partition));
                    $days++;

                    continue;
                }

                $mismatch = $this->stageDay($context, $day, $expected, $lines);

                if ($mismatch !== '') {
                    $this->say(sprintf('  день %s не сошёлся (%s) — перезаливаю', $day->format('Y-m-d'), $mismatch));
                    $this->clickHouse->command(sprintf('ALTER TABLE %s.sales_stage DROP PARTITION %s', $database, $partition));
                    [$expected, $lines] = $this->readDay($settings, $context, $day);
                    $mismatch = $this->stageDay($context, $day, $expected, $lines);
                }

                if ($mismatch !== '') {
                    throw new MartMismatchException(sprintf(
                        'Продажи за %s не сошлись с источником после повторной заливки: %s. Боевая витрина не тронута.',
                        $day->format('Y-m-d'),
                        $mismatch,
                    ));
                }

                $this->clickHouse->command(sprintf('ALTER TABLE %s.sales REPLACE PARTITION %s FROM %s.sales_stage', $database, $partition, $database));
                $this->clickHouse->command(sprintf('ALTER TABLE %s.sales_stage DROP PARTITION %s', $database, $partition));

                $rows += $expected['c'];
                $revenue += $expected['r'];
                $days++;
                $replaced++;
                $this->sync->heartbeat();
            }
        } finally {
            $this->dropTable('sales_stage');
        }

        $this->say(sprintf('  перечитано дней: %d, строк: %s — сверено', $days, number_format($rows, 0, ',', ' ')));

        return ['rows' => $rows, 'revenue' => round($revenue, 2), 'days' => $days, 'replaced' => $replaced];
    }

    /**
     * Залить день в промежуточную таблицу и сверить с источником.
     *
     * @param  array{table: string, columns: array<string, string>, select: list<string>, names: list<string>, line_id: bool}  $context
     * @param  array{c: int, r: float, q: float, k: float}  $expected
     * @param  list<string>  $lines
     */
    private function stageDay(array $context, DateTimeImmutable $day, array $expected, array $lines): string
    {
        $this->retrying(fn (): int => $this->clickHouse->insertTsvLines('sales_stage', $context['names'], $lines));

        $got = $this->clickHouse->command(sprintf(
            "SELECT count() AS c, sum(`revenue`) AS r, sum(`quantity`) AS q, sum(`cost`) AS k FROM %s.sales_stage WHERE date = '%s'",
            $this->database(),
            $day->format('Y-m-d'),
        ))[0] ?? [];

        return $this->dayMismatch($expected, $got);
    }

    /**
     * Продажи идут окнами по несколько дней; каждый день сверяется с источником.
     *
     * @param  array<string, mixed>  $checkpoint
     * @return array<string, mixed>
     */
    private function loadSales(OneCSetting $settings, array $checkpoint): array
    {
        $context = $this->salesContext($settings);
        $columns = $context['columns'];
        $table = $context['table'];

        $range = $this->source->select($settings, sprintf('SELECT MIN(`%1$s`) AS a, MAX(`%1$s`) AS b FROM `%2$s`', $columns['date'], $table))[0] ?? [];

        if (($range['a'] ?? null) === null) {
            $this->say('  продажи: в источнике строк нет');

            return ['rows' => 0, 'revenue' => 0.0, 'days' => 0];
        }

        $from = new DateTimeImmutable(substr((string) $range['a'], 0, 10));
        $to = new DateTimeImmutable(substr((string) $range['b'], 0, 10));
        $days = (int) $from->diff($to)->days + 1;

        $resumeDay = $checkpoint['sales_day'] ?? null;
        $day = $resumeDay ? (new DateTimeImmutable((string) $resumeDay))->modify('+1 day') : $from;
        $expectedRows = (int) ($checkpoint['sales_rows'] ?? 0);
        $expectedRevenue = (float) ($checkpoint['sales_revenue'] ?? 0.0);
        $number = (int) $from->diff($day)->days;

        // Дни копятся пачкой и уходят одним запросом: обращение к витрине
        // стоит около двухсот миллисекунд, и по три на каждый день продаж
        // это была большая часть времени выгрузки.
        $pending = [];
        $pendingRows = 0;
        $dropFirst = $resumeDay !== null;

        for (; $day <= $to; $day = $day->modify('+1 day')) {
            [$expected, $lines] = $this->readDay($settings, $context, $day);
            $pending[] = ['day' => $day, 'expected' => $expected, 'lines' => $lines];
            $pendingRows += count($lines);
            $this->sync->heartbeat();

            if (count($pending) < $this->batchDays && $pendingRows < self::BATCH_MAX_ROWS && $day < $to) {
                continue;
            }

            $this->flushBatch($settings, $context, $pending, $dropFirst);
            $dropFirst = false;

            foreach ($pending as $entry) {
                $expectedRows += (int) $entry['expected']['c'];
                $expectedRevenue += (float) $entry['expected']['r'];
            }

            $number += count($pending);
            $this->sync->saveCheckpoint([...($this->sync->checkpoint() ?? []), 'sales_day' => $day->format('Y-m-d'), 'sales_rows' => $expectedRows, 'sales_revenue' => $expectedRevenue]);
            $this->sync->progress(sprintf('продажи: %d из %d дней', $number, $days), $number, $days);

            if ($number % 30 < count($pending) || $number === $days) {
                $this->say(sprintf('  продажи: %d из %d дней (%s), %s строк — сверено', $number, $days, $day->format('Y-m-d'), number_format($expectedRows, 0, ',', ' ')));
            }

            $pending = [];
            $pendingRows = 0;
        }

        // Итог: во всей теневой таблице ровно столько строк, сколько насчитали по дням в источнике.
        $total = $this->clickHouse->command(sprintf('SELECT count() AS c, sum(`revenue`) AS r FROM %s.sales_new', $this->database()))[0] ?? [];
        $this->assertSame('продажи', $expectedRows, (int) ($total['c'] ?? -1), 'строк за весь период');
        $this->assertClose('продажи', $expectedRevenue, (float) ($total['r'] ?? 0), 'выручке за весь период', 1.0);

        return ['rows' => $expectedRows, 'revenue' => round($expectedRevenue, 2), 'days' => $days, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'line_id' => $context['line_id']];
    }

    /**
     * Один день из источника: эталонные итоги и строки, уже собранные в формат вставки.
     *
     * Эталон считается отдельным запросом, а не по тому, что прочитал загрузчик:
     * иначе сверка проверяла бы сама себя.
     *
     * @param  array{table: string, columns: array<string, string>, select: list<string>, names: list<string>, line_id: bool}  $context
     * @return array{0: array{c: int, r: float, q: float, k: float}, 1: list<string>}
     */
    private function readDay(OneCSetting $settings, array $context, DateTimeImmutable $day): array
    {
        $columns = $context['columns'];
        $where = sprintf(" WHERE `%s` >= '%s' AND `%s` < '%s'", $columns['date'], $day->format('Y-m-d'), $columns['date'], $day->modify('+1 day')->format('Y-m-d'));

        $expected = $this->source->select($settings, sprintf(
            'SELECT COUNT(*) AS c, COALESCE(SUM(`%s`), 0) AS r, COALESCE(SUM(`%s`), 0) AS q, COALESCE(SUM(`%s`), 0) AS k FROM `%s`%s',
            $columns['revenue'], $columns['quantity'], $columns['cost'], $context['table'], $where,
        ))[0] ?? [];

        $lines = [];

        foreach ($this->source->stream($settings, sprintf('SELECT %s FROM `%s`%s', implode(', ', $context['select']), $context['table'], $where)) as $batch) {
            foreach ($batch as $row) {
                $lines[] = $this->saleLine($row, $context['line_id']);
            }
        }

        return [
            ['c' => (int) ($expected['c'] ?? 0), 'r' => (float) ($expected['r'] ?? 0), 'q' => (float) ($expected['q'] ?? 0), 'k' => (float) ($expected['k'] ?? 0)],
            $lines,
        ];
    }

    /**
     * Строка продаж в формате вставки.
     *
     * @param  array<string, mixed>  $row
     */
    private function saleLine(array $row, bool $withLineId): string
    {
        $revenue = (float) $row['revenue'];
        $cost = (float) $row['cost'];

        return TabSeparated::row([
            substr((string) $row['date'], 0, 10), (string) $row['sku'], (string) $row['product_name'], (string) $row['category'],
            (string) $row['warehouse'], (string) $row['document_id'], (float) $row['quantity'], $revenue, $cost,
            // Маржа считается здесь: разность двух известных чисел ошибиться не может.
            $revenue - $cost,
            ...($withLineId ? [(int) ($row['line_id'] ?? 0)] : []),
        ]);
    }

    /**
     * Отправить накопленные дни одним запросом и сверить каждый с источником.
     *
     * Сверка идёт одним запросом на всю пачку, с разбивкой по дням: день, который
     * не сошёлся, перезаливается отдельно, остальные остаются как есть.
     *
     * @param  array{table: string, columns: array<string, string>, select: list<string>, names: list<string>, line_id: bool}  $context
     * @param  list<array{day: DateTimeImmutable, expected: array<string, mixed>, lines: list<string>}>  $pending
     */
    private function flushBatch(OneCSetting $settings, array $context, array $pending, bool $dropFirst): void
    {
        // Докачка: дни пачки могли быть залиты до обрыва частично — сначала они
        // очищаются. Обычная заливка в свежую теневую таблицу этого не требует.
        if ($dropFirst) {
            foreach ($pending as $entry) {
                $this->dropDay($entry['day']);
            }
        }

        $this->retrying(fn (): int => $this->clickHouse->insertTsvLines('sales_new', $context['names'], $this->linesOf($pending), self::BATCH_MAX_ROWS * 2));

        $first = $pending[0]['day'];
        $last = $pending[count($pending) - 1]['day'];

        $got = [];

        foreach ($this->clickHouse->command(sprintf(
            "SELECT date, count() AS c, sum(`revenue`) AS r, sum(`quantity`) AS q, sum(`cost`) AS k FROM %s.sales_new WHERE date >= '%s' AND date <= '%s' GROUP BY date",
            $this->database(),
            $first->format('Y-m-d'),
            $last->format('Y-m-d'),
        )) as $row) {
            $got[(string) $row['date']] = $row;
        }

        foreach ($pending as $entry) {
            $mismatch = $this->dayMismatch($entry['expected'], $got[$entry['day']->format('Y-m-d')] ?? []);

            if ($mismatch !== '') {
                $this->say(sprintf('  день %s не сошёлся (%s) — перезаливаю', $entry['day']->format('Y-m-d'), $mismatch));
                $this->reloadDay($settings, $context, $entry['day'], $entry['expected']);
            }
        }
    }

    /**
     * @param  list<array{day: DateTimeImmutable, expected: array<string, mixed>, lines: list<string>}>  $pending
     * @return \Generator<int, string>
     */
    private function linesOf(array $pending): \Generator
    {
        foreach ($pending as $entry) {
            yield from $entry['lines'];
        }
    }

    /**
     * Один день заново: сбросить партицию, залить и сверить. Второй промах — остановка.
     *
     * @param  array{table: string, columns: array<string, string>, select: list<string>, names: list<string>, line_id: bool}  $context
     * @param  array<string, mixed>  $expected
     */
    private function reloadDay(OneCSetting $settings, array $context, DateTimeImmutable $day, array $expected): void
    {
        $this->dropDay($day);

        [, $lines] = $this->readDay($settings, $context, $day);
        $this->retrying(fn (): int => $this->clickHouse->insertTsvLines('sales_new', $context['names'], $lines));

        $got = $this->clickHouse->command(sprintf(
            "SELECT count() AS c, sum(`revenue`) AS r, sum(`quantity`) AS q, sum(`cost`) AS k FROM %s.sales_new WHERE date = '%s'",
            $this->database(),
            $day->format('Y-m-d'),
        ))[0] ?? [];

        $mismatch = $this->dayMismatch($expected, $got);

        if ($mismatch !== '') {
            throw new MartMismatchException(sprintf(
                'Продажи за %s не сошлись с источником после повторной заливки: %s. Витрина не подменена — чат отвечает прежними данными. Выгрузка продолжится с этого дня.',
                $day->format('Y-m-d'),
                $mismatch,
            ));
        }
    }

    /** Партиция дня в теневой таблице: без неё повторная заливка удвоила бы день. */
    private function dropDay(DateTimeImmutable $day): void
    {
        $this->clickHouse->command(sprintf('ALTER TABLE %s.sales_new DROP PARTITION %s', $this->database(), $day->format('Ymd')));
    }

    /**
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $got
     */
    private function dayMismatch(array $expected, array $got): string
    {
        $problems = [];

        if ((int) ($expected['c'] ?? -1) !== (int) ($got['c'] ?? -2)) {
            $problems[] = sprintf('строк в источнике %d, в витрине %d', (int) ($expected['c'] ?? -1), (int) ($got['c'] ?? -2));
        }

        foreach (['r' => 'выручка', 'q' => 'количество', 'k' => 'себестоимость'] as $key => $label) {
            $want = (float) ($expected[$key] ?? 0);
            $have = (float) ($got[$key] ?? 0);

            if (abs($want - $have) > self::DAY_TOLERANCE + 1e-9 * abs($want)) {
                $problems[] = sprintf('%s: источник %s, витрина %s', $label, (string) round($want, 2), (string) round($have, 2));
            }
        }

        return implode('; ', $problems);
    }

    /* ------------------------------------------------------------------ */
    /* Служебное */
    /* ------------------------------------------------------------------ */

    /**
     * @param  list<string>  $names
     * @param  list<list<mixed>>  $rows
     */
    private function insert(string $table, array $names, array $rows): int
    {
        return $this->retrying(fn (): int => $this->clickHouse->insertTsv($table, $names, $rows));
    }

    /**
     * Повторить действие, если витрина на миг не приняла соединение.
     *
     * Повторяется ТОЛЬКО отказ соединения — запрос при этом не дошёл до
     * сервера и ничего не записал. Таймаут уже после соединения не
     * повторяется: вставка могла пройти, и повтор удвоил бы пакет.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function retrying(callable $action): mixed
    {
        foreach (self::RETRY_PAUSES as $attempt => $pause) {
            try {
                return $action();
            } catch (Throwable $exception) {
                $refused = str_contains($exception->getMessage(), 'Failed to connect')
                    || str_contains($exception->getMessage(), 'Connection refused');

                if (! $refused) {
                    throw $exception;
                }

                $this->say(sprintf('  витрина не приняла соединение, повтор через %d с (%d из %d)', $pause, $attempt + 1, count(self::RETRY_PAUSES)));
                sleep($pause);
            }
        }

        return $action();
    }

    private function prepareShadow(string $entity, bool $keep): void
    {
        if ($keep && $this->exists($entity.'_new')) {
            return;
        }

        $this->dropTable($entity.'_new');
        $this->clickHouse->command(sprintf('CREATE TABLE %s.%s_new AS %s.%s', $this->database(), $entity, $this->database(), $entity));
    }

    private function exists(string $table): bool
    {
        return (int) ($this->clickHouse->command(sprintf('EXISTS TABLE %s.%s', $this->database(), $table))[0]['result'] ?? 0) === 1;
    }

    private function dropTable(string $table): void
    {
        $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s', $this->database(), $table));
    }

    private function database(): string
    {
        return (string) config('services.clickhouse.database', 'analytics');
    }

    private function assertSame(string $what, int $expected, int $got, string $unit): void
    {
        if ($expected !== $got) {
            throw new MartMismatchException(sprintf(
                'Не сошлось: %s — по %s в источнике %s, в витрине %s. Витрина не подменена — чат отвечает прежними данными.',
                $what,
                $unit,
                number_format($expected, 0, ',', ' '),
                number_format($got, 0, ',', ' '),
            ));
        }
    }

    private function assertClose(string $what, float $expected, float $got, string $unit, float $tolerance): void
    {
        if (abs($expected - $got) > $tolerance + 1e-9 * abs($expected)) {
            throw new MartMismatchException(sprintf(
                'Не сошлось: %s — по %s в источнике %s, в витрине %s. Витрина не подменена — чат отвечает прежними данными.',
                $what,
                $unit,
                (string) round($expected, 2),
                (string) round($got, 2),
            ));
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $stats
     * @return array<string, mixed>
     */
    private function report(array $stats, float $seconds, ?array $coverage): array
    {
        $parts = [];

        foreach (['sales' => 'продаж', 'stock' => 'остатков', 'nomenclature' => 'товаров', 'stores' => 'магазинов', 'department_list' => 'отделов'] as $entity => $label) {
            if (isset($stats[$entity]) && ! ($stats[$entity]['skipped'] ?? false)) {
                $parts[] = sprintf('%s %s', number_format((int) ($stats[$entity]['rows'] ?? 0), 0, ',', ' '), $label);
            }
        }

        $summary = 'Загружено и сверено с источником: '.implode(', ', $parts).sprintf(' (%s мин).', number_format($seconds / 60, 1, ',', ''));

        return [
            'verified' => true,
            'seconds' => $seconds,
            'entities' => $stats,
            'warnings' => $this->warnings,
            'coverage' => $coverage,
            'summary' => $coverage === null ? $summary : $summary.' '.$coverage['text'],
        ];
    }

    /**
     * Чего из источника в витрину не попало: таблицы и колонки.
     *
     * Сверка строк отвечает на вопрос «всё ли из загруженной таблицы дошло», но
     * не на вопрос «все ли таблицы и колонки загружены». Второй вопрос здесь:
     * источник сравнивается с описанием загрузки, и всё, чего в описании нет,
     * называется в отчёте — молчание об этом выглядело бы как полнота.
     *
     * Сбой чтения схемы выгрузку не останавливает (данные уже сверены); отчёт
     * честно говорит, что полноту проверить не удалось.
     *
     * @return array{complete: bool, tables_not_loaded: list<string>, columns_not_loaded: array<string, list<string>>, text: string}|null
     */
    private function coverage(OneCSetting $settings): ?array
    {
        try {
            $schema = $this->schema->schema($settings);
        } catch (Throwable) {
            return null;
        }

        $used = [];

        foreach (self::ENTITIES as $entity) {
            $table = mb_strtolower($this->mapping->tableOf($entity));

            if ($table === '') {
                continue;
            }

            $present = array_map('mb_strtolower', $this->schema->columns($settings, $this->mapping->tableOf($entity)));
            $optional = array_filter($this->mapping->optionalColumnsOf($entity), static fn (string $column): bool => in_array(mb_strtolower($column), $present, true));

            $used[$table] = array_map('mb_strtolower', [...array_values($this->mapping->columnsOf($entity)), ...array_values($optional)]);
        }

        $tablesNotLoaded = [];
        $columnsNotLoaded = [];

        foreach ($schema as $table => $columns) {
            $key = mb_strtolower($table);

            if (! isset($used[$key])) {
                $tablesNotLoaded[] = $table;

                continue;
            }

            $left = array_values(array_filter($columns, static fn (string $column): bool => ! in_array(mb_strtolower($column), $used[$key], true)));

            if ($left !== []) {
                $columnsNotLoaded[$table] = $left;
            }
        }

        $parts = [];

        if ($tablesNotLoaded !== []) {
            $parts[] = 'таблицы '.implode(', ', $tablesNotLoaded);
        }

        foreach ($columnsNotLoaded as $table => $columns) {
            $parts[] = sprintf('колонки %s: %s', $table, implode(', ', $columns));
        }

        return [
            'complete' => $parts === [],
            'tables_not_loaded' => $tablesNotLoaded,
            'columns_not_loaded' => $columnsNotLoaded,
            'text' => $parts === [] ? 'Все таблицы и колонки источника загружены.' : 'Не загружено: '.implode('; ', $parts).'.',
        ];
    }
}
