<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Актуальность витрины данных.
 *
 * Витрина наполняется ночной выгрузкой из 1С, поэтому ответ «выручка
 * за сегодня» почти всегда неполон. Агент обязан знать глубину данных
 * и говорить о ней вслух, иначе пользователь примет вчерашний срез
 * за сегодняшний — формально цифры верные, а вывод из них ложный.
 */
final class DataFreshnessProbe
{
    private const CACHE_KEY = 'analytics:data-freshness';

    /**
     * Актуальность запрашивается на каждый вызов инструмента, а меняется
     * раз в сутки после ETL — короткого кеша достаточно, чтобы не нагружать
     * витрину и при этом заметить свежую выгрузку в пределах часа работы.
     */
    private const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Границы имеющихся данных по таблице продаж и время снимка остатков.
     *
     * @return array{
     *     sales_first_date: string|null,
     *     sales_last_date: string|null,
     *     sales_rows: int|null,
     *     stock_updated_at: string|null,
     *     stock_balance_date: string|null,
     *     lag_days: int|null,
     *     checked_at: string,
     *     available: bool
     * }
     */
    public function probe(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        $measured = $this->measure();

        // Неудача не запоминается: витрина, не ответившая раз, пять минут оставалась бы «без данных о продажах».
        if ($measured['available']) {
            Cache::put(self::CACHE_KEY, $measured, self::CACHE_TTL_SECONDS);
        }

        return $measured;
    }

    /**
     * Те же границы без общего кэша: для вызывающего, у которого свой короткий кэш
     * (панель витрины на странице «1С»), иначе показ отставал бы на оба срока сразу.
     *
     * @return array{
     *     sales_first_date: string|null,
     *     sales_last_date: string|null,
     *     sales_rows: int|null,
     *     stock_updated_at: string|null,
     *     stock_balance_date: string|null,
     *     lag_days: int|null,
     *     checked_at: string,
     *     available: bool
     * }
     */
    public function measureNow(): array
    {
        return $this->measure();
    }

    /**
     * @return array{
     *     sales_first_date: string|null,
     *     sales_last_date: string|null,
     *     sales_rows: int|null,
     *     stock_updated_at: string|null,
     *     stock_balance_date: string|null,
     *     lag_days: int|null,
     *     checked_at: string,
     *     available: bool
     * }
     */
    private function measure(): array
    {
        // Границы витрины одни на всех и ложатся в общий кэш: ограничение по категориям их не касается.
        return CategoryScope::withoutScope(fn (): array => $this->measureWholeMart());
    }

    /**
     * @return array<string, mixed>
     */
    private function measureWholeMart(): array
    {
        $unavailable = [
            'sales_first_date' => null,
            'sales_last_date' => null,
            'sales_rows' => null,
            'stock_updated_at' => null,
            'stock_balance_date' => null,
            'lag_days' => null,
            'checked_at' => now()->toIso8601String(),
            'available' => false,
        ];

        try {
            $sales = $this->clickHouse->readQuery(sprintf(
                'SELECT min(date) AS first_date, max(date) AS last_date, count() AS rows FROM %s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            ));

            $stock = $this->clickHouse->readQuery(sprintf(
                'SELECT max(updated_at) AS updated_at FROM %s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            ));
        } catch (DataSourceUnavailableException) {
            return $unavailable;
        }

        $balanceDate = $this->stockBalanceDate();

        $firstDate = $this->nullableDate($sales[0]['first_date'] ?? null);
        $lastDate = $this->nullableDate($sales[0]['last_date'] ?? null);
        $stockUpdatedAt = $this->nullableDate($stock[0]['updated_at'] ?? null);

        return [
            'sales_first_date' => $firstDate,
            'sales_last_date' => $lastDate,
            'sales_rows' => isset($sales[0]['rows']) ? (int) $sales[0]['rows'] : null,
            'stock_updated_at' => $stockUpdatedAt,
            'stock_balance_date' => $balanceDate,
            'lag_days' => $this->lagInDays($lastDate),
            'checked_at' => now()->toIso8601String(),
            'available' => true,
        ];
    }

    /**
     * Границы таблицы заказов: у неё свой ход, не совпадающий с продажами.
     *
     * Отдельным запросом и отдельным кэшем, а не частью probe(): нужна она только инструментам
     * заказов, и остальные обращения к витрине её не оплачивают.
     *
     * @return array{first: string|null, last: string|null}
     */
    public function ordersRange(): array
    {
        return $this->rememberedRange('analytics:orders-range', sprintf(
            'SELECT toString(toDate(min(created_at))) AS first_date, toString(toDate(max(created_at))) AS last_date FROM %s',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
        ));
    }

    /**
     * Первая и последняя дата таблицы со своим календарём (закупки, поступления, возвраты, перемещения, пересчёты).
     *
     * Эти таблицы загружены отдельной выгрузкой и ходят по своим датам, а не по датам продаж: окно продаж начинается
     * на день позже и кончается на день раньше, и «всё загруженное» по его границам молча теряло крайние дни.
     * Таблица без колонки даты и недоступная витрина дают пустой ответ, а не ошибку.
     *
     * @return array{first: string|null, last: string|null}
     */
    public function tableRange(string $table): array
    {
        $dateColumn = $this->schema->hasTable($table) ? ($this->schema->table($table)['date_column'] ?? null) : null;

        if ($dateColumn === null) {
            return ['first' => null, 'last' => null];
        }

        return $this->rememberedRange('analytics:table-range:'.$table, sprintf(
            'SELECT toString(toDate(min(%1$s))) AS first_date, toString(toDate(max(%1$s))) AS last_date FROM %2$s',
            $dateColumn,
            $this->schema->qualifiedName($table),
        ));
    }

    /**
     * Границы таблицы из кэша или из витрины. Неудачный запрос отдаёт пустые границы и не запоминается.
     *
     * @return array{first: string|null, last: string|null}
     */
    private function rememberedRange(string $key, string $sql): array
    {
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $rows = CategoryScope::withoutScope(fn (): array => $this->clickHouse->readQuery($sql));
        } catch (Throwable) {
            return ['first' => null, 'last' => null];
        }

        $range = [
            'first' => $this->nullableDate($rows[0]['first_date'] ?? null),
            'last' => $this->nullableDate($rows[0]['last_date'] ?? null),
        ];

        Cache::put($key, $range, self::CACHE_TTL_SECONDS);

        return $range;
    }

    /**
     * Дата, на которую остатки действительны.
     *
     * `updated_at` в остатках — время загрузки в витрину, а не дата остатков:
     * загруженное вчера ночью может описывать позавчерашний вечер. Дата остатков
     * приходит из источника (колонка `period`); в витрине, загруженной до её
     * появления, колонки нет, и ответ честно пуст.
     */
    private function stockBalanceDate(): ?string
    {
        try {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT max(period) AS balance_date FROM %s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            ));
        } catch (Throwable) {
            return null;
        }

        return $this->nullableDate($rows[0]['balance_date'] ?? null);
    }

    /**
     * Отставание витрины от текущей даты в днях.
     */
    private function lagInDays(?string $lastDate): ?int
    {
        if ($lastDate === null) {
            return null;
        }

        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($lastDate, 0, 10));

        if ($last === false) {
            return null;
        }

        return max(0, (int) $last->diff(new \DateTimeImmutable(now()->format('Y-m-d')))->days);
    }

    /**
     * ClickHouse отдаёт «нулевую» дату вместо NULL для пустой таблицы —
     * такое значение нельзя показывать как реальную границу данных.
     */
    private function nullableDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (str_starts_with($value, '1970-01-01') || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        return $value;
    }
}
