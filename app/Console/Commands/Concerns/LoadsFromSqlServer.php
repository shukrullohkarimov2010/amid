<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Services\Analytics\SqlServerRetailLoader;
use App\Services\Data\WindowsSqlServerReader;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Общее для команд загрузки из MS SQL Server: чем читать базу и какой сегодня день у магазинов.
 */
trait LoadsFromSqlServer
{
    /**
     * Загрузчик с подходящим способом чтения; null — подключиться нечем, причина уже выведена.
     *
     * @template TLoader of object
     *
     * @param  TLoader  $loader
     * @return TLoader|null
     */
    private function withSqlServerSource(object $loader): ?object
    {
        if (PHP_OS_FAMILY === 'Windows' && config('one-c-exchange.sqlserver_retail.powershell')) {
            return app()->makeWith($loader::class, ['source' => app(WindowsSqlServerReader::class)]);
        }

        if (! in_array('sqlsrv', \PDO::getAvailableDrivers(), true)) {
            $this->error('В PHP не загружено расширение pdo_sqlsrv: подключиться к MS SQL Server нечем. На Windows без него укажите путь к PowerShell 7 в MART_SQLSERVER_PWSH.');

            return null;
        }

        return $loader;
    }

    /** Сегодня по времени магазинов: приложение живёт в UTC, и ночью его «сегодня» — ещё вчера. */
    private function storeToday(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone((string) config('one-c.sqlserver.timezone', 'Asia/Dushanbe')));
    }

    /** Окно загрузки в днях: --days, --months, при сохранении истории — дни перечитывания, иначе окно из настройки. */
    private function windowDays(bool $preserve): int
    {
        $option = static fn (mixed $value): ?int => is_string($value) && $value !== '' ? (int) $value : null;
        $days = $this->hasOption('days') ? $option($this->option('days')) : null;

        if ($days !== null) {
            return $days;
        }

        $months = $this->hasOption('months') ? $option($this->option('months')) : null;

        if ($months === null && $preserve) {
            return max(1, (int) config('one-c.sqlserver.reread_days', 31));
        }

        return SqlServerRetailLoader::daysForMonths(new DateTimeImmutable('today'), $months ?? max(1, (int) config('one-c-exchange.sqlserver_retail.window_months', 3)));
    }
}
