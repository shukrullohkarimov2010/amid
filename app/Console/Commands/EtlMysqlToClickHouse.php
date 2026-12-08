<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OneCSetting;
use App\Services\Analytics\MartLoader;
use App\Services\Analytics\MartSync;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ExchangeMapping;
use App\Services\Data\OneCMysqlProbe;
use Illuminate\Console\Command;
use Throwable;

/**
 * Выгрузка из обменной базы MySQL в витрину.
 *
 * Обменную базу наполняет 1С, и для витрины это такой же первоисточник,
 * как сама 1С. Отличие одно: читается она напрямую SQL-запросами, а не
 * через HTTP-сервис.
 *
 * Три правила, каждое из которых уже оплачено чужой ошибкой в этом проекте:
 *
 *  1. Соответствие сверяется ДО чтения. Выгрузка, читающая «что нашлось»,
 *     кладёт в витрину пустые поля, и ответы поверх них выглядят
 *     настоящими: число есть, происхождение честное, отношения к делу
 *     никакого.
 *  2. Источник записывается в витрину. Витрина обязана называть, откуда
 *     взяты числа, — иначе ответ из чужой базы неотличим от верного.
 *  3. Читается только чтение. Запросы идут через тот же сторож, что и
 *     запросы к витрине, а сеанс переведён в режим read only.
 */
final class EtlMysqlToClickHouse extends Command
{
    protected $signature = 'etl:mysql-to-clickhouse
        {--only= : Выгрузить только это: nomenclature, stock, sales (через запятую)}
        {--date-from= : Начальная дата продаж (Y-m-d)}
        {--date-to= : Конечная дата продаж (Y-m-d)}
        {--dry-run : Только сверить соответствие и посчитать строки, ничего не писать}
        {--replace : Очистить витрину перед выгрузкой: подключённая база становится единственным источником}';

    protected $description = 'ETL: выгрузка из обменной базы MySQL в ClickHouse';

    /**
     * Размер пакета вставки. Тот же, что и у выгрузки из 1С: одна вставка
     * на весь объём собирала бы запрос в сотни мегабайт.
     */
    private const INSERT_CHUNK = 20000;

    public function __construct(
        private readonly OneCMysqlProbe $probe,
        private readonly ExchangeMapping $mapping,
        private readonly ClickHouseService $clickHouse,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            $this->error('Подключение к обменной базе не настроено — заполните его на странице «1С».');

            return self::FAILURE;
        }

        $entities = $this->entities();

        $this->info(sprintf(
            'Источник: %s:%d/%s',
            $settings->mysql_host,
            $settings->mysql_port,
            $settings->mysql_database,
        ));

        // Рубеж: описанное соответствие обязано существовать в базе.
        // Отказ здесь честнее, чем витрина с пустыми полями.
        $checks = $this->mapping->verifyAll($settings, $entities);
        $blocked = [];

        foreach ($checks as $entity => $check) {
            if ($check['ok']) {
                continue;
            }

            $blocked[] = $check['missing_table']
                ? sprintf('%s: таблицы «%s» в базе нет', $entity, $check['table'])
                : sprintf('%s: в «%s» нет колонок %s', $entity, $check['table'], implode(', ', $check['missing_columns']));
        }

        if ($blocked !== []) {
            $this->error('Соответствие не сходится, выгрузка не начата:');

            foreach ($blocked as $line) {
                $this->line('  • '.$line);
            }

            $this->newLine();
            $this->line('Посмотрите настоящую схему: <options=bold>php artisan etl:mysql-inspect</options=bold>');

            return self::FAILURE;
        }

        $written = [];

        // Полная замена: заливка в теневые таблицы, сверка с источником по дням,
        // атомарная подмена. Боевая витрина не очищается и не остаётся «наполовину».
        //
        // Справочник и остатки в боевую таблицу дописывать нельзя: они лежат в
        // ReplacingMergeTree, и дописанное дублируется до слияния — запросы без
        // FINAL считают всё дважды (так витрина оказалась с 18 000 товарами вместо
        // 9 000). Поэтому любая выгрузка, затрагивающая их, идёт через замену.
        $touchesCatalogue = array_intersect($entities, ['nomenclature', 'stock']) !== [];

        if (($this->option('replace') || $touchesCatalogue) && ! $this->option('dry-run')) {
            return $this->replaceWithShadow($settings, $entities);
        }

        try {
            foreach ($entities as $entity) {
                $this->progress($entity);

                $written[$entity] = match ($entity) {
                    'nomenclature' => $this->syncNomenclature($settings),
                    'stock' => $this->syncStock($settings),
                    'sales' => $this->syncSales($settings),
                    default => 0,
                };
            }
        } catch (Throwable $exception) {
            $this->error('Выгрузка прервана: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();

        foreach ($written as $entity => $rows) {
            $this->line(sprintf('  %-14s %s строк', $entity, number_format($rows, 0, ',', ' ')));
        }

        if ($this->option('dry-run')) {
            $this->warn('Пробный запуск: в витрину ничего не записано.');

            return self::SUCCESS;
        }

        $this->recordOrigin($settings, (int) ($written['sales'] ?? 0));

        $this->info('Выгрузка завершена.');

        return self::SUCCESS;
    }

    /**
     * Заменить витрину: быстро, со сверкой и без «половинчатого» состояния.
     *
     * @param  list<string>  $entities
     */
    private function replaceWithShadow(OneCSetting $settings, array $entities): int
    {
        // Магазины — необязательная сущность: грузятся, когда выгружается вся база
        // и таблица есть в источнике; на сверку соответствия они не влияют.
        $load = (string) ($this->option('only') ?? '') === '' ? [...$entities, 'stores', 'department_list'] : $entities;

        try {
            $report = app(MartLoader::class)->replace($settings, $load, fn (string $line) => $this->line($line));
        } catch (Throwable $exception) {
            $this->error('Выгрузка остановлена: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();

        foreach ($report['entities'] as $entity => $stats) {
            $this->line(sprintf('  %-14s %s строк', $entity, number_format((int) ($stats['rows'] ?? 0), 0, ',', ' ')));
        }

        foreach ($report['warnings'] as $warning) {
            $this->warn('  ! '.$warning);
        }

        $this->recordOrigin($settings, (int) ($report['entities']['sales']['rows'] ?? 0));

        $this->info($report['summary']);

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function entities(): array
    {
        $only = (string) ($this->option('only') ?? '');

        if ($only === '') {
            return ['nomenclature', 'stock', 'sales'];
        }

        return array_values(array_filter(
            array_map(trim(...), explode(',', $only)),
            static fn (string $entity): bool => in_array($entity, ['nomenclature', 'stock', 'sales'], true),
        ));
    }

    private function syncNomenclature(OneCSetting $settings): int
    {
        $columns = $this->mapping->columnsOf('nomenclature');
        $table = $this->mapping->tableOf('nomenclature');
        $count = 0;

        foreach ($this->readPages($settings, $table, $columns) as $rows) {
            $count += count($rows);

            if ($this->option('dry-run')) {
                continue;
            }

            $this->insertChunked('nomenclature', array_map(static fn (array $row): array => [
                'sku' => (string) $row['sku'],
                'name' => (string) $row['name'],
                'category' => (string) $row['category'],
                'unit' => (string) $row['unit'],
                'price' => (float) $row['price'],
                'article' => (string) $row['sku'],
                'is_active' => 1,
            ], $rows));
        }

        return $count;
    }

    private function syncStock(OneCSetting $settings): int
    {
        $stock = $this->mapping->columnsOf('stock');
        $stockTable = $this->mapping->tableOf('stock');
        $catalog = $this->mapping->columnsOf('nomenclature');
        $catalogTable = $this->mapping->tableOf('nomenclature');
        $joinKey = (string) config('one-c-exchange.stock.nomenclature_key_column');

        // Регистр хранит ссылку на номенклатуру, а витрине нужен артикул
        // и наименование — поэтому соединение со справочником. Порядок задан
        // по всем выбираемым колонкам: страницы без порядка не обязаны
        // сходиться, и строки терялись бы или читались дважды.
        $sql = sprintf(
            'SELECT c.`%s` AS sku, c.`%s` AS product_name, c.`%s` AS category, '
                .'s.`%s` AS warehouse, s.`%s` AS quantity, c.`%s` AS price '
                .'FROM `%s` s JOIN `%s` c ON c.`%s` = s.`%s` '
                .'ORDER BY c.`%s`, s.`%s`, s.`%s`',
            $catalog['sku'],
            $catalog['name'],
            $catalog['category'],
            $stock['warehouse'],
            $stock['quantity'],
            $catalog['price'],
            $stockTable,
            $catalogTable,
            $joinKey,
            $stock['nomenclature_key'],
            $catalog['sku'],
            $stock['warehouse'],
            $stock['quantity'],
        );

        $count = 0;
        $stamp = now()->format('Y-m-d H:i:s');

        foreach ($this->pagedSelect($settings, $sql) as $rows) {
            $count += count($rows);

            if ($this->option('dry-run')) {
                continue;
            }

            $this->insertChunked('stock', array_map(static fn (array $row): array => [
                'sku' => (string) $row['sku'],
                'product_name' => (string) $row['product_name'],
                'category' => (string) $row['category'],
                'warehouse' => (string) $row['warehouse'],
                'quantity' => (float) $row['quantity'],
                'reserved' => 0.0,
                'price' => (float) $row['price'],
                'updated_at' => $stamp,
            ], $rows));
        }

        return $count;
    }

    /**
     * Перечитать продажи за окно дней.
     *
     * Окно заменяется атомарно: каждый день заливается в промежуточную таблицу,
     * сверяется с источником и только потом подменяет день в витрине одной
     * операцией. Прежний порядок — сбросить партицию и залить заново — при
     * обрыве процесса оставлял неполный день (30 000 строк из 30 687), и чат
     * отвечал по нему. Подробности — в MartLoader::refreshSales().
     */
    private function syncSales(OneCSetting $settings): int
    {
        $columns = $this->mapping->columnsOf('sales');
        $table = $this->mapping->tableOf('sales');

        [$from, $to] = $this->salesRange($settings, $table, $columns['date']);

        if ($from === null || $to === null) {
            return 0;
        }

        if ($this->option('dry-run')) {
            // Пробный запуск ничего не пишет: только считает, сколько строк было бы перечитано.
            $row = $this->probe->select($settings, sprintf(
                "SELECT COUNT(*) AS c FROM `%s` WHERE `%s` >= '%s' AND `%s` < '%s'",
                $table,
                $columns['date'],
                $from->format('Y-m-d'),
                $columns['date'],
                $to->modify('+1 day')->format('Y-m-d'),
            ))[0] ?? [];

            return (int) ($row['c'] ?? 0);
        }

        $result = app(MartLoader::class)->refreshSales($settings, $from, $to, fn (string $line) => $this->line($line));

        $this->progress(sprintf('продажи: %d дней', $result['days']));

        return $result['rows'];
    }

    /**
     * Границы периода продаж: заданные явно либо взятые из самой таблицы.
     *
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function salesRange(OneCSetting $settings, string $table, string $dateColumn): array
    {
        $from = $this->parsedDateOption('date-from');
        $to = $this->parsedDateOption('date-to');

        if ($from !== null && $to !== null) {
            return [$from, $to];
        }

        $row = $this->probe->select($settings, sprintf(
            'SELECT MIN(`%1$s`) AS first_day, MAX(`%1$s`) AS last_day FROM `%2$s`',
            $dateColumn,
            $table,
        ))[0] ?? null;

        if (! is_array($row) || ($row['first_day'] ?? null) === null) {
            return [null, null];
        }

        return [
            $from ?? new \DateTimeImmutable(substr((string) $row['first_day'], 0, 10)),
            $to ?? new \DateTimeImmutable(substr((string) $row['last_day'], 0, 10)),
        ];
    }

    /**
     * Отметить стадию в общем состоянии выгрузки, если она идёт как задание.
     */
    private function progress(string $stage): void
    {
        $sync = app(MartSync::class);

        if ($sync->isRunning()) {
            $sync->progress($stage);
        }
    }

    private function parsedDateOption(string $option): ?\DateTimeImmutable
    {
        $value = $this->option($option);

        if (! is_string($value) || $value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException(
                "Дата «{$value}» в --{$option} записана не как ГГГГ-ММ-ДД.",
            );
        }

        return new \DateTimeImmutable($value);
    }

    /**
     * Прочитать таблицу страницами, отдавая по странице за раз.
     *
     * Порядок строк задан по ВСЕМ выбираемым колонкам: страницы без порядка
     * не обязаны сходиться между запросами, и строки терялись бы или
     * читались дважды. Полностью совпадающие строки при этом
     * неотличимы, так что их порядок безразличен.
     *
     * @param  array<string, string>  $columns  колонка витрины => колонка базы
     * @return \Generator<int, list<array<string, mixed>>>
     */
    private function readPages(OneCSetting $settings, string $table, array $columns, string $where = ''): \Generator
    {
        $select = [];
        $order = [];

        foreach ($columns as $target => $source) {
            $select[] = sprintf('`%s` AS `%s`', $source, $target);
            $order[] = sprintf('`%s`', $source);
        }

        yield from $this->pagedSelect($settings, sprintf(
            'SELECT %s FROM `%s`%s ORDER BY %s',
            implode(', ', $select),
            $table,
            $where,
            implode(', ', $order),
        ));
    }

    /**
     * @return \Generator<int, list<array<string, mixed>>>
     */
    private function pagedSelect(OneCSetting $settings, string $sqlWithOrder): \Generator
    {
        $page = max(100, (int) config('one-c-exchange.page_size', 5000));
        $offset = 0;

        do {
            $rows = $this->probe->select($settings, sprintf('%s LIMIT %d OFFSET %d', $sqlWithOrder, $page, $offset));

            if ($rows !== []) {
                yield $rows;
            }

            $offset += $page;
        } while (count($rows) === $page);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertChunked(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        // Формат TabSeparated со сжатием: вдвое быстрее прежних INSERT ... VALUES
        // и без потери знаков в дробных числах.
        $columns = array_keys($rows[0]);

        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $this->retryingConnection(fn () => $this->clickHouse->insertTsv($table, $columns, $chunk));
        }
    }

    /**
     * Повторить действие, если витрина на миг не приняла соединение.
     *
     * Найдено живьём: посреди выгрузки 19 млн строк ClickHouse десять секунд
     * не отвечал, и вся многочасовая работа обрывалась на сотом дне. Повторяется
     * ТОЛЬКО отказ соединения — запрос при этом не дошёл до сервера и ничего
     * не записал. Таймаут уже после соединения не повторяется: вставка могла
     * пройти, и повтор удвоил бы пакет.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function retryingConnection(callable $action): mixed
    {
        $pauses = [5, 15, 30, 60];

        foreach ($pauses as $attempt => $pause) {
            try {
                return $action();
            } catch (Throwable $exception) {
                $refused = str_contains($exception->getMessage(), 'Failed to connect')
                    || str_contains($exception->getMessage(), 'Connection refused');

                if (! $refused) {
                    throw $exception;
                }

                $this->warn(sprintf('  витрина не приняла соединение, повтор через %d с (%d из %d)', $pause, $attempt + 1, count($pauses)));
                sleep($pause);
            }
        }

        return $action();
    }

    /**
     * Записать происхождение выгрузки.
     *
     * Адрес источника кладётся в то же поле, что и адрес 1С, — в виде
     * mysql://host:port/база. Витрина обязана называть свой первоисточник,
     * и разбор происхождения не должен знать, каким он бывает.
     */
    private function recordOrigin(OneCSetting $settings, int $salesRows): void
    {
        $this->clickHouse->insert('etl_runs', [[
            'finished_at' => now()->format('Y-m-d H:i:s'),
            'source_base_url' => sprintf(
                '%s://%s:%d/%s',
                $settings->sqlDriver(),
                $settings->mysql_host,
                $settings->mysql_port,
                $settings->mysql_database,
            ),
            'source_odata_url' => '',
            'sales_rows' => $salesRows,
            'full_reload' => 0,
        ]]);
    }
}
