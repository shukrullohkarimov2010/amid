<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use DateTimeImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Автообновление витрины: подтянуть свежее из подключённой базы, не перезаливая всё.
 *
 * Полная загрузка заменяет витрину целиком и идёт минуты и десятки минут. Для
 * «данных в реальном времени» она не годится, поэтому раз в несколько минут
 * перечитываются только последние дни продаж — тем же выгрузчиком, что и
 * полная загрузка. Продажи повторяемы: партиции перезаливаемых дней
 * сбрасываются, и повторное чтение того же дня выручку не удваивает.
 *
 * Номенклатура и остатки здесь НЕ дописываются. Они лежат в ReplacingMergeTree,
 * а инструменты читают их без FINAL: дописывание каждые пять минут оставляло бы
 * дубли до слияния кусков, и остатки на это время выходили бы удвоенными.
 * Их обновляют полная загрузка и ночная выгрузка.
 *
 * Розничная база на MS SQL Server устроена иначе: продажи там читаются из чеков
 * неделями и стоят около часа, поэтому их целиком обновляет ночная загрузка
 * (mart:sync по расписанию). Днём здесь перечитываются только остатки: они
 * заменяются таблицей целиком, атомарной подменой, и дублей не дают. Читается
 * боевая 1С, поэтому остатки обновляются не чаще раза в заданный срок и только
 * в рабочие часы — ночью идёт полная загрузка, и им с ней делать нечего.
 *
 * Обновление ничего не делает там, где оно могло бы навредить, и говорит,
 * почему:
 *
 *  - базы в настройках нет;
 *  - идёт полная загрузка или другое обновление (замок общий);
 *  - у витрины нет отметки происхождения — она наполнена не этой базой или
 *    генератором тестовых данных, и дописывать к ней чужие строки нельзя;
 *  - витрина выгружена из другой базы, чем подключена сейчас: сначала нужна
 *    полная загрузка, иначе в одной витрине смешались бы две базы;
 *  - в витрине ещё нет продаж: обновлять нечего, нужна первая полная загрузка.
 *
 * Состояние «идёт загрузка» обновление не пишет: оно короткое, и чат не должен
 * каждые пять минут предупреждать, что цифры могут быть неполными.
 */
class MartRefresher
{
    /** Ключ последнего запуска: что показать на странице источника. */
    public const LAST_KEY = 'mart-refresh:last';

    /** Когда в последний раз начиналось чтение остатков MS SQL Server (unix-время). */
    private const SQLSERVER_STOCK_KEY = 'mart-refresh:sqlserver-stock-at';

    /**
     * Сколько секунд замок держится без продления.
     *
     * Обновление двух дней занимает меньше минуты. Замок на полчаса означал, что
     * оборванный процесс блокировал следующие шесть запусков подряд.
     */
    private const LOCK_SECONDS = 600;

    public function __construct(
        private readonly MartSync $sync,
        private readonly MartOrigin $origin,
        private readonly ClickHouseService $clickHouse,
    ) {}

    /**
     * @param  int|null  $days  сколько последних дней продаж перечитать, считая от последнего загруженного
     * @return array{state: string, message: string, from?: string, at: string}
     */
    public function run(?int $days = null): array
    {
        $days = max(1, $days ?? (int) config('one-c.refresh_days', 2));

        $skip = $this->reasonToSkip();

        if ($skip !== null) {
            return $this->record('skipped', $skip);
        }

        $settings = OneCSetting::getActive();
        $sqlServer = $settings !== null && self::isRetailSqlServer($settings);
        $from = null;

        if ($settings === null || ! $this->sync->beginQuiet(self::LOCK_SECONDS)) {
            return $this->record('skipped', 'идёт загрузка данных — обновление подождёт');
        }

        try {
            $last = $this->lastSalesDate();

            if ($last === null) {
                return $this->record('skipped', 'в витрине ещё нет продаж — сначала нужна полная загрузка');
            }

            $from = (new DateTimeImmutable($last))->modify('-'.($days - 1).' days')->format('Y-m-d');

            if ($sqlServer) {
                // Метка ставится до чтения: оборвавшееся чтение не должно повторяться каждые пять минут.
                Cache::put(self::SQLSERVER_STOCK_KEY, now()->timestamp, 86400);
                $from = null;
                $exitCode = $this->callEtl('etl:sqlserver-to-clickhouse', ['--only' => 'stock']);
            } else {
                $exitCode = $settings->hasMysqlConnection()
                    ? $this->callEtl('etl:mysql-to-clickhouse', ['--only' => 'sales', '--date-from' => $from])
                    : $this->callEtl('etl:1c-to-clickhouse', ['--only' => 'sales', '--date-from' => $from]);
            }
        } catch (Throwable $exception) {
            Log::error('Автообновление витрины прервано', ['error' => $exception->getMessage()]);

            return $this->record('failed', mb_substr($exception->getMessage(), 0, 300));
        } finally {
            $this->sync->releaseQuiet();
        }

        if ($exitCode !== 0) {
            return $this->record('failed', 'выгрузка вернула ошибку; подробности в storage/logs/mart-refresh.log', $from);
        }

        // Кэши инструментов хранят ответы прежней витрины. Сбрасываются после
        // выгрузки, и состояние загрузки при этом сохраняется.
        $this->sync->flushCaches();

        // Сброс кэша стёр и отметку чтения: без неё остатки читались бы каждые пять минут.
        if ($sqlServer) {
            Cache::put(self::SQLSERVER_STOCK_KEY, now()->timestamp, 86400);
        }

        return $this->record(
            'done',
            $sqlServer ? 'перечитаны остатки' : sprintf('перечитаны продажи с %s', (string) $from),
            $from,
        );
    }

    /**
     * Что мешает обновлению; null — ничего.
     */
    private function reasonToSkip(): ?string
    {
        if (! (bool) config('one-c.auto_refresh', true)) {
            return 'автообновление выключено (MART_AUTO_REFRESH)';
        }

        $settings = OneCSetting::getActive();

        if ($settings === null) {
            return 'база в настройках не подключена';
        }

        if ($this->origin->recorded() === null) {
            return 'у витрины нет отметки происхождения: она наполнена не подключённой базой — нужна полная загрузка';
        }

        if ($this->origin->mismatched()) {
            return 'витрина выгружена из другой базы, чем подключена сейчас — нужна полная загрузка';
        }

        return self::isRetailSqlServer($settings) ? $this->sqlServerStockSkip() : null;
    }

    /**
     * Почему остатки розничной базы сейчас не перечитываются; null — можно.
     */
    private function sqlServerStockSkip(): ?string
    {
        $from = (string) config('one-c.sqlserver.stock_from', '06:00');
        $to = (string) config('one-c.sqlserver.stock_to', '23:00');
        $now = now((string) config('one-c.sqlserver.timezone', 'Asia/Dushanbe'))->format('H:i');

        if ($now < $from || $now >= $to) {
            return sprintf('остатки MS SQL Server обновляются с %s до %s; ночью идёт полная загрузка', $from, $to);
        }

        $every = max(1, (int) config('one-c.sqlserver.stock_every_minutes', 60));
        $last = Cache::get(self::SQLSERVER_STOCK_KEY);

        if (is_int($last) && now()->timestamp - $last < $every * 60) {
            return sprintf('остатки MS SQL Server обновляются раз в %d мин; следующее чтение через %d мин', $every, (int) ceil(($every * 60 - (now()->timestamp - $last)) / 60));
        }

        return null;
    }

    /**
     * Подключена ли розничная база на MS SQL Server.
     *
     * Не падает, если настройки прочитать не удалось: расписание вызывает это каждую минуту,
     * и недоступная база приложения не должна останавливать остальные задачи.
     */
    public static function connectedToSqlServer(): bool
    {
        try {
            $settings = OneCSetting::getActive();

            return $settings !== null && self::isRetailSqlServer($settings);
        } catch (Throwable) {
            return false;
        }
    }

    private static function isRetailSqlServer(OneCSetting $settings): bool
    {
        return $settings->hasMysqlConnection() && $settings->sqlDriver() === 'sqlsrv';
    }

    /** Последний загруженный день продаж, Y-m-d. */
    private function lastSalesDate(): ?string
    {
        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT toString(max(date)) AS last_date, count() AS n FROM %s.sales',
            config('services.clickhouse.database', 'analytics'),
        ));

        $row = $rows[0] ?? null;

        if (! is_array($row) || (int) ($row['n'] ?? 0) === 0) {
            return null;
        }

        $date = (string) ($row['last_date'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1 ? substr($date, 0, 10) : null;
    }

    /**
     * Вызвать выгрузчик. Отдельным методом, чтобы тест подменил его
     * и не трогал настоящие базы.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function callEtl(string $command, array $arguments): int
    {
        return Artisan::call($command, $arguments);
    }

    /**
     * Запомнить итог последнего запуска и вернуть его.
     *
     * @return array{state: string, message: string, from?: string, at: string}
     */
    private function record(string $state, string $message, ?string $from = null): array
    {
        $result = array_filter([
            'state' => $state,
            'message' => $message,
            'from' => $from,
            'at' => now()->toIso8601String(),
        ], static fn (mixed $value): bool => $value !== null);

        // Пропуск не затирает итог последнего настоящего обновления: «пропущено,
        // потому что идёт загрузка» ничего не говорит о том, когда данные
        // обновлялись в последний раз.
        if ($state !== 'skipped') {
            Cache::put(self::LAST_KEY, $result, 7 * 86400);
        }

        /** @var array{state: string, message: string, from?: string, at: string} $result */
        return $result;
    }

    /**
     * Итог последнего настоящего обновления.
     *
     * @return array{state: string, message: string, from?: string, at: string}|null
     */
    public static function last(): ?array
    {
        $last = Cache::get(self::LAST_KEY);

        return is_array($last) ? $last : null;
    }
}
