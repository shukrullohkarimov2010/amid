<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\OneCSetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Выполнить выгрузку подключённой базы в витрину — от занятия замка до итога.
 *
 * Одно место для трёх входов: консольной команды mart:sync (её запускает
 * кнопка отдельным процессом), задания очереди (запасной путь) и ручного
 * запуска. Запись в ClickHouse разрешена только из консоли, поэтому выгрузка
 * идёт командой, а не из веб-запроса.
 */
class MartSyncRunner
{
    public function __construct(private readonly MartSync $sync) {}

    /**
     * @param  string|null  $resumeFrom  Y-m-d: дозагрузить продажи с этого дня, ничего не заменяя.
     *                                   Нужен для ручного исправления хвоста; обычная выгрузка
     *                                   докачивается сама — по контрольной точке.
     * @param  bool  $nightly  ночное обновление розничной базы: историю только сохранять. Чужая база — ошибка, а не замена.
     * @param  bool  $replace  заменить продажи целиком, даже если они из этой же базы
     */
    public function run(?string $resumeFrom = null, bool $nightly = false, bool $replace = false): void
    {
        $settings = OneCSetting::getActive();

        if ($settings === null) {
            return;
        }

        $viaSql = $settings->hasMysqlConnection();
        if ($nightly && (! $viaSql || $settings->sqlDriver() !== 'sqlsrv')) {
            return;
        }
        $source = $viaSql
            ? sprintf('%s · %s', OneCSetting::SQL_DRIVERS[$settings->sqlDriver()] ?? 'SQL', $settings->mysql_database)
            : '1С · '.(string) parse_url((string) $settings->base_url, PHP_URL_HOST);

        if (! $this->sync->begin($source)) {
            Log::info('Выгрузка в витрину уже идёт — повторный запуск отброшен');

            return;
        }

        try {
            $exitCode = match (true) {
                $viaSql && $settings->sqlDriver() === 'sqlsrv' => Artisan::call('etl:sqlserver-to-clickhouse', $this->keepsHistory($settings, $nightly, $replace) ? ['--preserve-history' => true] : []),
                $viaSql => Artisan::call('etl:mysql-to-clickhouse', $resumeFrom === null
                    ? ['--replace' => true]
                    : ['--only' => 'sales', '--date-from' => $resumeFrom]),
                default => Artisan::call('etl:1c-to-clickhouse', ['--full' => true]),
            };

            $output = trim(Artisan::output());

            if ($exitCode !== 0) {
                $this->sync->fail($this->tail($output));

                return;
            }

            // Отчёт сверки читается до сброса кэша: сброс стирает и его.
            $report = $this->sync->report();

            // Кэши инструментов и справочника ассортимента хранят ответы
            // прежней витрины; без сброса чат ещё минуты отвечал бы по ним.
            Cache::flush();

            $this->sync->finish((int) (app(MartOrigin::class)->recorded()['sales_rows'] ?? 0), $source, $report);
        } catch (Throwable $exception) {
            Log::error('Выгрузка в витрину прервана', ['error' => $exception->getMessage()]);

            $this->sync->fail($exception->getMessage());
        }
    }

    /**
     * Продажи этой же базы не заменяются окном загрузки: кнопка «Загрузить данные» иначе стирала бы всё старше трёх месяцев.
     * Новая база заменяет витрину целиком.
     */
    private function keepsHistory(OneCSetting $settings, bool $nightly, bool $replace): bool
    {
        return $nightly || (! $replace && app(SqlServerRetailLoader::class)->holdsSalesOf($settings));
    }

    /**
     * Последние строки вывода команды: причина отказа стоит в конце.
     */
    private function tail(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => $line !== ''));

        return implode(' ', array_slice($lines, -3)) ?: 'Команда выгрузки завершилась с ошибкой.';
    }
}
