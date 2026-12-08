<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Analytics\MartOrigin;
use App\Services\Data\ClickHouseService;
use App\Services\TestData\ClickHouseBulkWriter;
use App\Services\TestData\StoreDataGenerator;
use App\Services\TestData\TestDataConfig;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Прямая загрузка тестового набора в витрину ClickHouse.
 *
 * Быстрый путь в дополнение к штатному ETL: те же данные, но без обращения
 * к 1С. Нужен, чтобы перезаливать витрину за минуты, когда проверяется
 * не интеграция, а отчёты, инструменты агента и графики.
 *
 * Полную цепочку 1С → ETL → ClickHouse проверяет команда etl:1c-to-clickhouse.
 */
final class LoadStoreTestData extends Command
{
    protected $signature = 'testdata:load
        {--fresh : Очистить таблицы перед загрузкой}
        {--append : Дописать к существующим данным без очистки}
        {--tables=nomenclature,stock,sales,orders : Какие таблицы загружать}
        {--date-from= : Начало периода продаж (Y-m-d)}
        {--date-to= : Конец периода продаж (Y-m-d)}
        {--skus= : Количество артикулов}
        {--target-rows= : Целевое количество строк продаж}
        {--seed= : Seed генератора}
        {--batch=50000 : Размер пакета вставки}
        {--dry-run : Только показать параметры и оценку объёма}';

    protected $description = 'Загрузить тестовые данные гипермаркета в ClickHouse';

    public function handle(ClickHouseService $clickHouse): int
    {
        // Тестовые данные — выдуманные. В продакшене с `--fresh` команда очистила бы витрину и заполнила её
        // выдуманными продажами под видом настоящих: ответы чата остались бы правдоподобными и неверными.
        // Поэтому там она не работает вовсе — даже пробный прогон, чтобы привычка не появилась.
        if (app()->isProduction()) {
            $this->error('Тестовые данные в продакшене не загружаются: витрина должна наполняться только из подключённой базы.');

            return self::FAILURE;
        }

        // Витрина, наполненная из подключённой базы, не место для выдуманных данных в любой среде: запись об этой выгрузке
        // стоит в журнале, и команда, затирающая такую витрину, оставила бы чат отвечать выдуманными числами.
        // Пробный прогон ничего не пишет и разрешён.
        if (! $this->option('dry-run') && app(MartOrigin::class)->recorded() !== null) {
            $this->error('Витрина наполнена из подключённой базы: тестовые данные её затёрли бы. Для проверок задайте отдельную базу ClickHouse (CLICKHOUSE_DATABASE).');

            return self::FAILURE;
        }

        $generator = TestDataConfig::generator(base_path(), [
            'MOCK_1C_DATE_FROM' => $this->option('date-from'),
            'MOCK_1C_DATE_TO' => $this->option('date-to'),
            'MOCK_1C_SKUS' => $this->option('skus'),
            'MOCK_1C_TARGET_ROWS' => $this->option('target-rows'),
            'MOCK_1C_SEED' => $this->option('seed'),
        ]);

        $tables = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('tables')))));

        $this->describe($generator, $tables);

        if ($this->option('dry-run')) {
            $this->printAnomalies($generator);
            $this->newLine();
            $this->line('Это пробный прогон: ничего не записано.');

            return self::SUCCESS;
        }

        $status = $clickHouse->checkConnection();

        if (! ($status['connected'] ?? false)) {
            $this->error('ClickHouse недоступен: '.($status['message'] ?? 'нет ответа'));
            $this->line('Проверьте CLICKHOUSE_HOST/PORT в .env и что сервер запущен.');

            return self::FAILURE;
        }

        $this->info('ClickHouse: '.$status['message']);

        try {
            $clickHouse->ensureTables();

            if (! $this->prepareTables($tables)) {
                return self::FAILURE;
            }

            $started = microtime(true);

            foreach ($tables as $table) {
                match ($table) {
                    'nomenclature' => $this->loadNomenclature($generator),
                    'stock' => $this->loadStock($generator),
                    'sales' => $this->loadSales($generator),
                    'orders' => $this->loadOrders($generator),
                    default => $this->warn("Неизвестная таблица «{$table}» пропущена."),
                };
            }

            $this->newLine();
            $this->info(sprintf('Готово за %s.', $this->duration(microtime(true) - $started)));
            $this->summary($tables);
            $this->printAnomalies($generator);
        } catch (Throwable $exception) {
            $this->newLine();
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $tables
     */
    private function describe(StoreDataGenerator $generator, array $tables): void
    {
        $this->info('Тестовые данные: сеть продуктовых гипермаркетов');
        $this->table(['Параметр', 'Значение'], [
            ['Период', $generator->dateFrom().' — '.$generator->dateTo().' ('.$generator->dayCount().' дн.)'],
            ['Артикулов', number_format(count($generator->products()), 0, ',', ' ')],
            ['Торговых объектов', (string) count($generator->warehouses()).' (из них продают '.count($generator->sellingWarehouses()).')'],
            ['Таблицы', implode(', ', $tables)],
        ]);
    }

    /**
     * Очистить таблицы или убедиться, что они пусты.
     *
     * Дозапись в непустую витрину молча удвоила бы выручку, и расхождение
     * всплыло бы только на цифрах в отчёте, где его труднее всего связать
     * с повторным запуском загрузки.
     *
     * @param  list<string>  $tables
     */
    private function prepareTables(array $tables): bool
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        foreach ($tables as $table) {
            if ($this->option('fresh')) {
                ClickHouseBulkWriter::execute("TRUNCATE TABLE IF EXISTS {$database}.{$table}");
                $this->line("  Очищена таблица {$table}");

                continue;
            }

            if ($this->option('append')) {
                continue;
            }

            $rows = ClickHouseBulkWriter::execute("SELECT count() AS c FROM {$database}.{$table}");
            $count = (int) ($rows[0]['c'] ?? 0);

            if ($count > 0) {
                $this->error("Таблица {$table} уже содержит {$count} строк.");
                $this->line('Запустите с --fresh, чтобы перезалить, или с --append, чтобы дописать.');

                return false;
            }
        }

        return true;
    }

    private function loadNomenclature(StoreDataGenerator $generator): void
    {
        $writer = new ClickHouseBulkWriter('nomenclature', (int) $this->option('batch'));
        $updatedAt = $generator->dateTo().' 04:30:00';

        $bar = $this->output->createProgressBar(count($generator->products()));
        $bar->setFormat(' Номенклатура  %current%/%max% [%bar%] %elapsed%');

        foreach ($generator->products() as $product) {
            $writer->add([
                'sku' => $product['sku'],
                'name' => $product['name'],
                'category' => $product['category'],
                'unit' => $product['unit'],
                'price' => $product['price'],
                'article' => $product['article'],
                'is_active' => $product['is_active'],
                'updated_at' => $updatedAt,
            ]);
            $bar->advance();
        }

        $writer->flush();
        $bar->finish();
        $this->newLine();
    }

    private function loadStock(StoreDataGenerator $generator): void
    {
        $writer = new ClickHouseBulkWriter('stock', (int) $this->option('batch'));
        $count = 0;

        foreach ($generator->stockRows() as $row) {
            $writer->add([
                'sku' => $row['sku'],
                'product_name' => $row['product_name'],
                'category' => $row['category'],
                'warehouse' => $row['warehouse'],
                'quantity' => $row['quantity'],
                'reserved' => $row['reserved'],
                'price' => $row['price'],
                'updated_at' => $row['updated_at'],
            ]);

            if (++$count % 20000 === 0) {
                $this->output->write(sprintf("\r Остатки       %s строк", number_format($count, 0, ',', ' ')));
            }
        }

        $writer->flush();
        $this->output->write(sprintf("\r Остатки       %s строк\n", number_format($count, 0, ',', ' ')));
    }

    private function loadSales(StoreDataGenerator $generator): void
    {
        $writer = new ClickHouseBulkWriter('sales', (int) $this->option('batch'));

        $cursor = new DateTimeImmutable($generator->dateFrom());
        $end = new DateTimeImmutable($generator->dateTo());
        $days = $generator->dayCount();

        $count = 0;
        $day = 0;
        $started = microtime(true);

        while ($cursor <= $end) {
            foreach ($generator->salesRowsForDate($cursor->format('Y-m-d')) as $row) {
                $writer->add([
                    'date' => $row['date'],
                    'sku' => $row['sku'],
                    'product_name' => $row['product_name'],
                    'category' => $row['category'],
                    'warehouse' => $row['warehouse'],
                    'quantity' => $row['quantity'],
                    'revenue' => $row['revenue'],
                    'cost' => $row['cost'],
                    'margin' => $row['margin'],
                    'document_id' => $row['document_id'],
                ]);
                $count++;
            }

            $day++;

            if ($day % 10 === 0 || $cursor >= $end) {
                $elapsed = microtime(true) - $started;
                $eta = $day > 0 ? $elapsed / $day * ($days - $day) : 0.0;

                $this->output->write(sprintf(
                    "\r Продажи       %s / %s дн., %s строк, осталось ~%s   ",
                    $day,
                    $days,
                    number_format($count, 0, ',', ' '),
                    $this->duration($eta),
                ));
            }

            $cursor = $cursor->modify('+1 day');
        }

        $writer->flush();
        $this->output->write("\n");
    }

    private function loadOrders(StoreDataGenerator $generator): void
    {
        $writer = new ClickHouseBulkWriter('orders', (int) $this->option('batch'));
        $count = 0;

        foreach ($generator->orderRowsBetween($generator->dateFrom(), $generator->dateTo()) as $order) {
            $writer->add([
                'order_id' => $order['order_id'],
                'customer_name' => $order['customer_name'],
                'status' => $order['status'],
                'total_amount' => $order['total_amount'],
                'items_count' => $order['items_count'],
                'warehouse' => $order['warehouse'],
                'created_at' => $order['created_at'],
                'updated_at' => $order['updated_at'],
            ]);

            if (++$count % 20000 === 0) {
                $this->output->write(sprintf("\r Заказы        %s строк", number_format($count, 0, ',', ' ')));
            }
        }

        $writer->flush();
        $this->output->write(sprintf("\r Заказы        %s строк\n", number_format($count, 0, ',', ' ')));
    }

    /**
     * @param  list<string>  $tables
     */
    private function summary(array $tables): void
    {
        $database = (string) config('services.clickhouse.database', 'analytics');
        $rows = [];

        foreach ($tables as $table) {
            $result = ClickHouseBulkWriter::execute("SELECT count() AS c FROM {$database}.{$table}");
            $rows[] = [$table, number_format((int) ($result[0]['c'] ?? 0), 0, ',', ' ')];
        }

        $revenue = ClickHouseBulkWriter::execute(
            // Не называем alias `revenue`: ClickHouse подставляет alias в
            // выражения того же SELECT и иначе превращает sum(revenue) ниже
            // в sum(round(sum(revenue))), то есть во вложенную агрегацию.
            "SELECT round(sum(revenue)) AS revenue_total, round(100 * sum(margin) / sum(revenue), 1) AS margin_percent,
                    uniqExact(document_id) AS receipts
             FROM {$database}.sales",
        );

        if ($revenue !== []) {
            $rows[] = ['— выручка за период, руб.', number_format((float) $revenue[0]['revenue_total'], 0, ',', ' ')];
            $rows[] = ['— рентабельность, %', (string) $revenue[0]['margin_percent']];
            $rows[] = ['— чеков', number_format((int) $revenue[0]['receipts'], 0, ',', ' ')];
        }

        $this->table(['Таблица', 'Строк'], $rows);
    }

    private function printAnomalies(StoreDataGenerator $generator): void
    {
        $this->newLine();
        $this->info('В данные заложены события — на них проверяются поиск аномалий и объяснение изменений:');

        $rows = [];

        foreach ($generator->anomalyReport() as $anomaly) {
            $rows[] = [$anomaly['period'], $anomaly['scope'], $anomaly['title']];
        }

        $this->table(['Период', 'Где', 'Что произошло'], $rows);
    }

    private function duration(float $seconds): string
    {
        if ($seconds < 60) {
            return round($seconds).' с';
        }

        return sprintf('%d мин %02d с', (int) ($seconds / 60), (int) $seconds % 60);
    }
}
