<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResetsSalesPartitions;
use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use App\Services\Data\OneCService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * ETL-команда для ночной выгрузки данных из 1С в ClickHouse.
 *
 * ТЗ v2.1 — Раздел 6.3: Ночная выгрузка в ClickHouse.
 * Запускается по расписанию: ежедневно в 03:00.
 *
 * ## Настройка на стороне 1С
 *
 * Для работы интеграции необходимо опубликовать в 1С следующие HTTP-сервисы:
 *
 * ### 1. HTTP-сервис "nomenclature" (справочник номенклатуры)
 * - Метод "search" — поиск по наименованию/артикулу
 * - Метод "catalog" — полная выгрузка каталога
 *
 * ### 2. HTTP-сервис "stock" (остатки товаров)
 * - Метод "bySku" — остатки по артикулу
 * - Метод "byWarehouse" — остатки по складу
 * - Метод "all" — полная выгрузка остатков
 *
 * ### 3. HTTP-сервис "analytics" (продажи)
 * - Метод "sales" — продажи за период
 * - Метод "topProducts" — топ товаров
 *
 * ### 4. HTTP-сервис "orders" (заказы)
 * - Метод "status" — статус заказа
 * - Метод "list" — список заказов
 *
 * ### 5. HTTP-сервис "health" (проверка подключения)
 * - GET — проверка доступности
 */
final class EtlOneCToClickHouse extends Command
{
    use ResetsSalesPartitions;

    protected $signature = 'etl:1c-to-clickhouse
        {--full : Перезалить продажи за 36 месяцев, а не за последний}
        {--date-from= : Начальная дата для продаж (Y-m-d)}
        {--date-to= : Конечная дата для продаж (Y-m-d)}
        {--chunk-days=7 : Размер окна выгрузки продаж в днях}
        {--only= : Выгрузить только это: nomenclature, stock, sales, departments (через запятую)}';

    /**
     * Размер пакета вставки в ClickHouse.
     *
     * Выгрузка сети магазинов — это десятки тысяч строк остатков и сотни тысяч
     * строк продаж. Одна вставка на весь объём собирала бы запрос в сотни
     * мегабайт, поэтому данные пишутся пакетами.
     */
    private const INSERT_CHUNK = 20000;

    protected $description = 'ETL: выгрузка данных из 1С в ClickHouse';

    public function __construct(
        private readonly OneCService $oneC,
        private readonly ClickHouseService $clickHouse,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // Эта выгрузка читает 1С по HTTP. Если подключена SQL-база обмена,
        // витрину наполняет она (etl:mysql-to-clickhouse), а не этот путь.
        //
        // Расписание запускает эту команду каждую ночь и раз в неделю с --full,
        // не спрашивая, какая база подключена. Достаточно было доступного по HTTP
        // сервиса 1С (хоть учебного), чтобы выгрузка дописала в живую витрину
        // чужие остатки и номенклатуру, подменила дни продаж и записала отметку
        // «витрина из другой 1С» — после чего чат отвечал числами не той базы.
        $active = OneCSetting::getActive();

        if ($active !== null && $active->hasMysqlConnection()) {
            $this->warn('Подключена SQL-база обмена: витрину наполняет etl:mysql-to-clickhouse. Выгрузка по HTTP пропущена.');

            return self::SUCCESS;
        }

        $this->info('🚀 Starting ETL: 1C → ClickHouse');
        $startTime = microtime(true);

        // Шаг 1: Проверка подключений
        if (! $this->checkConnections()) {
            return self::FAILURE;
        }

        // Шаг 2: Создание таблиц
        $this->ensureTables();

        // Что именно выгружать. По умолчанию — всё; автообновление витрины
        // просит только продажи: номенклатура и остатки лежат в
        // ReplacingMergeTree, и повтор вставки каждые пять минут оставлял бы
        // дубли до слияния кусков — остатки на это время выходили бы удвоенными.
        // Продажи же повторяемы: партиции перезаливаемых дней сбрасываются.
        if ($this->wants('nomenclature')) {
            // Шаг 3: Выгрузка номенклатуры
            $this->syncNomenclature();
        }

        if ($this->wants('stock')) {
            // Шаг 4: Выгрузка остатков
            $this->syncStock();
        }

        if ($this->wants('sales')) {
            // Шаг 5: Выгрузка продаж
            $this->syncSales();
        }

        if ($this->wants('departments')) {
            $this->syncDepartments();
        }

        // Шаг 6: отметить, из какой 1С загружена витрина.
        //
        // Без неё по числам не видно, какому подключению они принадлежат:
        // адрес меняется на /one-c, выгрузка после этого может не выполниться,
        // и агент отвечает данными прежней базы под подписью «Источник
        // данных: 1С». Отметка ставится последней — она означает «выгрузка
        // дошла до конца», а не «выгрузка начиналась».
        $this->recordOrigin();

        $duration = round(microtime(true) - $startTime, 2);
        $this->info("✅ ETL completed in {$duration}s");

        Log::info('ETL 1C→ClickHouse completed', [
            'duration' => $duration,
            'full' => $this->option('full'),
        ]);

        return self::SUCCESS;
    }

    /** Выгружается ли эта часть: без --only — все. */
    private function wants(string $part): bool
    {
        $only = trim((string) ($this->option('only') ?? ''));

        return $only === '' || in_array($part, array_map('trim', explode(',', $only)), true);
    }

    /**
     * Записать, из какой 1С наполнена витрина.
     *
     * Адрес берётся из активной настройки — той самой, что задана на
     * странице /one-c, а не из конфигурации: настройка её перекрывает,
     * и записать конфигурацию значило бы записать не тот источник.
     */
    private function recordOrigin(): void
    {
        $settings = OneCSetting::getActive();

        $rows = $this->clickHouse->readQuery(
            'SELECT count() AS n FROM '.config('services.clickhouse.database', 'analytics').'.sales'
        );

        $this->clickHouse->insert('etl_runs', [[
            'finished_at' => now()->format('Y-m-d H:i:s'),
            'source_base_url' => (string) ($settings?->base_url ?? config('services.one_c.base_url', '')),
            'source_odata_url' => (string) ($settings?->odata_url ?? config('services.one_c.odata_url', '')),
            'sales_rows' => (int) ($rows[0]['n'] ?? 0),
            'full_reload' => $this->option('full') ? 1 : 0,
        ]]);

        $this->info('🏷  Origin recorded: '.($settings?->base_url ?? 'из конфигурации'));
    }

    private function checkConnections(): bool
    {
        $this->info('📡 Checking connections...');

        $settings = OneCSetting::getActive();
        $oneCResponse = $this->oneC->read(
            rtrim($settings?->base_url ?? config('services.one_c.base_url'), '/').($settings?->test_path ?? ''),
            strtolower($settings?->test_method ?? 'GET'),
        );
        if (! $oneCResponse->successful()) {
            $this->error('❌ 1C: Не удалось подключиться к серверу 1С. Проверьте настройки.');

            return false;
        }
        $this->info('✅ 1C: Соединение установлено');

        $chStatus = $this->clickHouse->checkConnection();
        if (! $chStatus['connected']) {
            $this->error("❌ ClickHouse: {$chStatus['message']}");

            return false;
        }
        $this->info("✅ ClickHouse: {$chStatus['message']}");

        return true;
    }

    private function ensureTables(): void
    {
        $this->info('📦 Ensuring ClickHouse tables...');
        $this->clickHouse->ensureTables();
        $this->info('✅ Tables ready');
    }

    private function syncNomenclature(): void
    {
        $this->info('📋 Syncing nomenclature...');
        $bar = $this->output->createProgressBar(100);

        $skip = 0;
        $top = 500;
        $total = 0;

        do {
            $items = $this->oneC->getNomenclatureCatalogOData($top, $skip);
            $count = count($items);

            if ($count === 0) {
                break;
            }

            $rows = [];
            foreach ($items as $item) {
                $rows[] = [
                    'sku' => $item['Артикул'] ?? $item['Code'] ?? '',
                    'name' => $item['Наименование'] ?? $item['Description'] ?? '',
                    'category' => $item['Категория'] ?? $item['Parent_Key'] ?? '',
                    'unit' => $item['ЕдиницаИзмерения'] ?? 'шт',
                    'price' => (float) ($item['Цена'] ?? 0),
                    'article' => $item['Артикул'] ?? '',
                    'is_active' => $item['ПометкаУдаления'] ?? false ? 0 : 1,
                ];
            }

            $this->clickHouse->insert('nomenclature', $rows);
            $total += $count;
            $skip += $top;
            $bar->advance(min($count, 10));
        } while ($count === $top);

        $bar->finish();
        $this->newLine();
        $this->info("✅ Synced {$total} nomenclature items");
    }

    private function syncStock(): void
    {
        $this->info('📦 Syncing stock...');

        $page = 5000;
        $skip = 0;
        $total = 0;

        do {
            $stockItems = $this->oneC->getStockOData(top: $page, skip: $skip);
            $received = count($stockItems);

            if ($received === 0) {
                break;
            }

            $rows = [];
            foreach ($stockItems as $item) {
                $rows[] = [
                    // Артикул проверяется первым: в стандартной выгрузке 1С
                    // Номенклатура_Key — это GUID ссылки, и записав его как sku,
                    // витрина перестала бы сходиться с продажами, где артикул
                    // приходит человекочитаемым.
                    'sku' => $item['Артикул'] ?? $item['Номенклатура_Key'] ?? $item['sku'] ?? '',
                    'product_name' => $item['Номенклатура'] ?? $item['product_name'] ?? '',
                    'category' => $item['Категория'] ?? '',
                    'warehouse' => $item['Склад'] ?? $item['warehouse'] ?? 'Основной',
                    'quantity' => (float) ($item['Количество'] ?? $item['quantity'] ?? 0),
                    'reserved' => (float) ($item['Зарезервировано'] ?? $item['reserved'] ?? 0),
                    'price' => (float) ($item['Цена'] ?? $item['price'] ?? 0),
                ];
            }

            $this->insertChunked('stock', $rows);
            $total += $received;
            $skip += $page;

            $this->output->write("\r  ...{$total} записей");
        } while ($received === $page);

        $this->newLine();

        if ($total === 0) {
            $this->warn('⚠️ No stock data received from 1C');

            return;
        }

        $this->info("✅ Synced {$total} stock records");
    }

    /**
     * Карта «отдел → категория» — один раз за выгрузку.
     *
     * Отдел есть только в 1С, категория — только в витрине, связывает их
     * артикул. Сводились они на каждый вопрос, и это стоило полной выгрузки
     * склада из 1С: 80 342 строки и 37,4 МБ ради одного поля, которого нет
     * в постраничном методе. Здесь полный проход уместен — прогон ночной
     * и делается раз в сутки, — а из пути ответа обращение к 1С уходит.
     *
     * Отдел без единой категории в карту не идёт: пустой перечень
     * превратился бы в отбор без условий, то есть в ответ по всему
     * магазину под именем отдела.
     */
    private function syncDepartments(): void
    {
        $this->info('🏬 Собираю карту отделов...');

        $all = $this->oneC->getStockAll();

        if (($all['success'] ?? false) !== true) {
            $this->warn('⚠️ Отделы недоступны — карта осталась прежней');

            return;
        }

        $categoryBySku = [];

        foreach ($this->clickHouse->readQuery(sprintf(
            'SELECT sku, any(category) AS name FROM %s.nomenclature GROUP BY sku',
            config('services.clickhouse.database', 'analytics'),
        )) as $row) {
            $categoryBySku[(string) $row['sku']] = (string) $row['name'];
        }

        $counted = [];

        foreach ($all['data']['items'] ?? [] as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            $department = trim((string) ($item['department'] ?? ''));
            $category = $categoryBySku[$sku] ?? '';

            if ($sku === '' || $department === '' || $category === '') {
                continue;
            }

            $counted[$department][$category][$sku] = true;
        }

        $rows = [];

        foreach ($counted as $department => $categories) {
            foreach ($categories as $category => $skus) {
                $rows[] = [
                    'department' => (string) $department,
                    'category' => (string) $category,
                    'skus' => count($skus),
                ];
            }
        }

        if ($rows === []) {
            $this->warn('⚠️ Карта отделов вышла пустой — прежняя не тронута');

            return;
        }

        $database = config('services.clickhouse.database', 'analytics');
        $this->clickHouse->command("TRUNCATE TABLE {$database}.departments");
        $this->insertChunked('departments', $rows);

        $this->info('✅ Карта отделов: '.count($counted).' отделов, '.count($rows).' пар с категориями');
    }

    private function syncSales(): void
    {
        $this->info('📊 Syncing sales...');

        $dateFrom = $this->option('date-from') ?? now()->subMonths($this->option('full') ? 36 : 1)->format('Y-m-d');
        $dateTo = $this->option('date-to') ?? now()->format('Y-m-d');
        $chunkDays = max(1, (int) $this->option('chunk-days'));

        // Окно берётся ровно тем, о котором просили.
        //
        // Раньше оно расширялось до границ месяцев, потому что партиция
        // была месяцем: сбросить её и залить часть значило бы потерять
        // начало месяца. Партиция стала днём, и расширять больше нечего —
        // ночной прогон тянет из 1С один день вместо тридцати.
        //
        // Даты изменения 1С не публикует (у продажи есть только дата самой
        // продажи), поэтому «выгрузить изменённое» неоткуда узнать. День —
        // наименьшая единица, которую можно перезалить повторяемо.
        $reloadFrom = new \DateTimeImmutable($dateFrom);
        $reloadTo = new \DateTimeImmutable($dateTo);

        $this->dropSalesPartitions($reloadFrom, $reloadTo);

        $dateFrom = $reloadFrom->format('Y-m-d');
        $dateTo = $reloadTo->format('Y-m-d');

        // Период режется на окна, а не запрашивается целиком: за три года
        // продажи сети — это миллионы строк, и один ответ 1С такого размера
        // не переживёт ни она сама, ни разбор JSON на нашей стороне.
        $cursor = new \DateTimeImmutable($dateFrom);
        $end = new \DateTimeImmutable($dateTo);
        $total = 0;

        while ($cursor <= $end) {
            $windowEnd = min($cursor->modify('+'.($chunkDays - 1).' days'), $end);
            $windowFrom = $cursor->format('Y-m-d');
            $windowTo = $windowEnd->format('Y-m-d');

            $sales = $this->oneC->getSales($windowFrom, $windowTo);

            $rows = [];
            foreach ($sales as $sale) {
                $rows[] = [
                    'date' => $sale['date'] ?? $windowFrom,
                    'sku' => $sale['sku'] ?? '',
                    'product_name' => $sale['product_name'] ?? $sale['name'] ?? '',
                    'category' => $sale['category'] ?? '',
                    'warehouse' => $sale['warehouse'] ?? '',
                    'quantity' => (float) ($sale['quantity'] ?? 0),
                    'revenue' => (float) ($sale['revenue'] ?? 0),
                    'cost' => (float) ($sale['cost'] ?? 0),
                    'margin' => (float) ($sale['margin'] ?? 0),
                    'document_id' => $sale['document_id'] ?? '',
                ];
            }

            $this->insertChunked('sales', $rows);
            $total += count($rows);

            $this->output->write("\r  {$windowFrom} — {$windowTo}: всего {$total} строк   ");

            $cursor = $windowEnd->modify('+1 day');
            unset($sales, $rows);
        }

        $this->newLine();

        if ($total === 0) {
            $this->warn("⚠️ No sales data for period {$dateFrom} - {$dateTo}");

            return;
        }

        $this->info("✅ Synced {$total} sales records for {$dateFrom} - {$dateTo}");
    }

    /**
     * Записать строки в ClickHouse пакетами.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function insertChunked(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $this->clickHouse->insert($table, $chunk);
        }
    }
}
