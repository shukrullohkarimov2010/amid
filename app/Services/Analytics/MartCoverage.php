<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Data\ClickHouseService;
use App\Support\DateLabel;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Что лежит в витрине и по какое число — для страницы «1С» администратора.
 *
 * Отвечает на вопрос, ради которого панель и открывают: ЕСТЬ ли в витрине данные
 * и ДО КАКОГО ЧИСЛА. Только чтение, лёгкие агрегаты (min/max/count по таблицам),
 * ответ запоминается на 90 секунд. Наружу не выходит ни одно исключение: сбой
 * ClickHouse превращается в состояние «unavailable», а текст сбоя в ответ не попадает.
 *
 * Состояния:
 *  - empty        — таблицы витрины пусты;
 *  - fresh        — последняя продажа не старше двух дней;
 *  - stale        — старше двух дней;
 *  - unavailable  — ClickHouse не отвечает;
 *  - unknown      — данные есть, но даты последней продажи нет.
 */
final class MartCoverage
{
    private const CACHE_KEY = 'analytics:mart-coverage';

    /** Сколько секунд держится удачный ответ. */
    private const CACHE_TTL_SECONDS = 90;

    /** Недоступность держится недолго: возвращение ClickHouse должно быть видно быстро. */
    private const UNAVAILABLE_TTL_SECONDS = 15;

    /** Сколько дней отставания ещё считается свежим. */
    public const FRESH_LAG_DAYS = 2;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly DataFreshnessProbe $freshness,
        private readonly MartOrigin $origin,
    ) {}

    /**
     * @param  bool  $fresh  пропустить кэш: загрузка идёт или только что закончилась
     * @return array{
     *     state: string,
     *     has_data: bool,
     *     retail_reports: array{first_date:?string,last_date:?string,rows:int,days:int,first_check_stores:int,first_report_stores:int}|null,
     *     sales: array{first_date: string|null, last_date: string|null, rows: int|null, lag_days: int|null},
     *     stock: array{balance_date: string|null, rows: int|null},
     *     nomenclature_rows: int|null,
     *     stores_rows: int|null,
     *     loaded_at: string|null,
     *     checked_at: string
     * }
     */
    public function describe(bool $fresh = false): array
    {
        $cached = $fresh ? null : Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            return $cached;
        }

        $coverage = $this->measure();

        Cache::put(
            self::CACHE_KEY,
            $coverage,
            $coverage['state'] === 'unavailable' ? self::UNAVAILABLE_TTL_SECONDS : self::CACHE_TTL_SECONDS,
        );

        return $coverage;
    }

    /** Уже посчитанный ответ, если он в кэше; ClickHouse не трогается. */
    public function cached(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) ? $cached : null;
    }

    /** Забыть запомненное: после окончания загрузки панель должна показать новое сразу. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Дата последней продажи в витрине (ГГГГ-ММ-ДД) — всё, что видят остальные роли.
     * Без счётчиков и технических деталей; нет данных или сбой — null.
     */
    public function dataUntil(): ?string
    {
        try {
            $status = $this->freshness->probe();
        } catch (Throwable) {
            return null;
        }

        if (! ($status['available'] ?? false)) {
            return null;
        }

        return $this->day($status['sales_last_date'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function measure(): array
    {
        $checkedAt = now()->toIso8601String();

        try {
            $sales = $this->freshness->measureNow();
        } catch (Throwable) {
            return $this->unavailable($checkedAt);
        }

        if (! ($sales['available'] ?? false)) {
            return $this->unavailable($checkedAt);
        }

        $firstDate = $this->day($sales['sales_first_date'] ?? null);
        $counts = $this->counts($firstDate);
        $salesRows = isset($sales['sales_rows']) ? (int) $sales['sales_rows'] : null;
        $lastDate = $this->day($sales['sales_last_date'] ?? null);
        $lag = isset($sales['lag_days']) ? (int) $sales['lag_days'] : null;

        $hasData = ($salesRows ?? 0) > 0
            || $counts['reports'] !== null
            || ($counts['stock'] ?? 0) > 0
            || ($counts['nomenclature'] ?? 0) > 0
            || ($counts['stores'] ?? 0) > 0;

        $state = match (true) {
            ! $hasData => 'empty',
            $lastDate === null || $lag === null => 'unknown',
            $lag <= self::FRESH_LAG_DAYS => 'fresh',
            default => 'stale',
        };

        return [
            'state' => $state,
            'has_data' => $hasData,
            'retail_reports' => $counts['reports'],
            'sales' => [
                'first_date' => $firstDate,
                'last_date' => $lastDate,
                'rows' => $salesRows,
                'lag_days' => $lag,
            ],
            'stock' => [
                'balance_date' => $this->day($sales['stock_balance_date'] ?? null),
                'rows' => $counts['stock'],
            ],
            'nomenclature_rows' => $counts['nomenclature'],
            'stores_rows' => $counts['stores'],
            'loaded_at' => $this->loadedAt(),
            'checked_at' => $checkedAt,
        ];
    }

    /**
     * Число строк справочников и остатков одним запросом.
     *
     * Сбой здесь не делает витрину недоступной: продажи уже прочитаны, а число
     * строк справочника — вторичное. Неизвестное остаётся null и показывается прочерком.
     *
     * @return array{stock: int|null, nomenclature: int|null, stores: int|null, reports: array{first_date:?string,last_date:?string,rows:int,days:int,first_check_stores:int,first_report_stores:int}|null}
     */
    private function counts(?string $firstDate): array
    {
        $database = (string) config('services.clickhouse.database', 'analytics');

        $base = sprintf(
            'SELECT (SELECT count() FROM %s) AS stock_rows, (SELECT count() FROM %s) AS nomenclature_rows, (SELECT count() FROM %s.stores) AS stores_rows',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            $database,
        );
        try {
            $withReports = $firstDate !== null && $this->hasReports($database);
            $rows = $this->clickHouse->readQuery(! $withReports ? $base : $base
                .", (SELECT uniqExactIf(warehouse,warehouse != '') FROM {$database}.sales WHERE date = '{$firstDate}') AS first_check_stores"
                .", (SELECT uniqExactIf(warehouse,warehouse != '') FROM {$database}.retail_sales_reports WHERE date = '{$firstDate}') AS first_report_stores"
                .', minOrNull(date) AS report_first, maxOrNull(date) AS report_last, count() AS report_rows, uniqExact(date) AS report_days'
                ." FROM {$database}.retail_sales_reports WHERE date < '{$firstDate}'");
        } catch (Throwable) {
            // Отчёты не прочитались — основные счётчики всё равно нужны.
            try {
                $rows = $this->clickHouse->readQuery($base);
            } catch (Throwable) {
                $rows = [];
            }
        }

        $row = $rows[0] ?? [];

        return [
            'stock' => isset($row['stock_rows']) ? (int) $row['stock_rows'] : null,
            'nomenclature' => isset($row['nomenclature_rows']) ? (int) $row['nomenclature_rows'] : null,
            'stores' => isset($row['stores_rows']) ? (int) $row['stores_rows'] : null,
            'reports' => ($row['report_rows'] ?? 0) > 0 ? [
                'first_date' => $this->day($row['report_first'] ?? null),
                'last_date' => $this->day($row['report_last'] ?? null),
                'rows' => (int) $row['report_rows'],
                'days' => (int) $row['report_days'],
                'first_check_stores' => (int) $row['first_check_stores'],
                'first_report_stores' => (int) $row['first_report_stores'],
            ] : null,
        ];
    }

    /**
     * Таблица отчётов загружается отдельно. Запрос к отсутствующей таблице — это ошибка в журнале при каждом опросе страницы.
     */
    private function hasReports(string $database): bool
    {
        return $this->clickHouse->readQuery("SHOW TABLES FROM {$database} LIKE 'retail_sales_reports'") !== [];
    }

    private function loadedAt(): ?string
    {
        try {
            $recorded = $this->origin->recorded();
        } catch (Throwable) {
            return null;
        }

        $finished = $recorded['finished_at'] ?? null;

        return is_string($finished) && $finished !== '' ? DateLabel::stored($finished)->format('Y-m-d H:i:s') : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $checkedAt): array
    {
        return [
            'state' => 'unavailable',
            'has_data' => false,
            'retail_reports' => null,
            'sales' => ['first_date' => null, 'last_date' => null, 'rows' => null, 'lag_days' => null],
            'stock' => ['balance_date' => null, 'rows' => null],
            'nomenclature_rows' => null,
            'stores_rows' => null,
            'loaded_at' => null,
            'checked_at' => $checkedAt,
        ];
    }

    /** Дата без времени: ГГГГ-ММ-ДД или null. */
    private function day(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        return substr($value, 0, 10);
    }
}
