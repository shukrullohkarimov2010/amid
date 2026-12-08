<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OneCSetting;
use App\Services\Analytics\SqlServerRetailExtrasLoader;
use App\Services\Analytics\SqlServerRetailLoader;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Выгрузка списаний, истории себестоимости и цен и движений товара по складам.
 *
 * Дополняет etl:sqlserver-to-clickhouse: продажи, остатки, номенклатура и магазины
 * этой командой не изменяются. Что и как читается — см. SqlServerRetailExtrasLoader.
 */
final class EtlSqlServerExtrasToClickHouse extends Command
{
    protected $signature = 'etl:sqlserver-extras
        {--months= : Окно в месяцах: с той же даты столько месяцев назад по сегодня (по умолчанию — окно продаж из настройки)}
        {--only= : Что выгрузить, через запятую: writeoffs, cost_history, price_history, stock_movements}
        {--dry-run : Только показать, что будет прочитано, ничего не читая и не записывая}';

    protected $description = 'ETL: списания, история себестоимости и цен, движения по складам из розничной базы 1С (MS SQL Server)';

    public function handle(SqlServerRetailExtrasLoader $loader): int
    {
        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            $this->error('Подключение к базе не настроено — заполните его на странице «1С».');

            return self::FAILURE;
        }

        if ($settings->sqlDriver() !== 'sqlsrv') {
            $this->error('Эта выгрузка — для MS SQL Server; в настройках выбрана другая СУБД.');

            return self::FAILURE;
        }

        if (! in_array('sqlsrv', \PDO::getAvailableDrivers(), true)) {
            $this->error('В PHP не загружено расширение pdo_sqlsrv: подключиться к MS SQL Server нечем.');

            return self::FAILURE;
        }

        $entities = $this->entities();
        $days = $this->days();

        $this->info(sprintf(
            'Источник: sqlsrv://%s:%d/%s, окно %d дн., выбрано: %s.',
            $settings->mysql_host,
            $settings->sqlPort(),
            $settings->mysql_database,
            $days,
            implode(', ', $entities),
        ));

        if ($this->option('dry-run')) {
            $this->line('  списания: проведённые документы «Списание товаров» с табличной частью, по месяцам;');
            $this->line('  себестоимость: регистр напрямую, по месяцам, с первого числа месяца начала окна;');
            $this->line('  цены: записи регистра цен по месяцам (виды цен без названий);');
            $this->line('  движения: основная таблица регистра «Товары на складах» неделями, свёрнутая до дня, склада, товара и вида документа.');
            $this->warn('Пробный запуск: ничего не прочитано и не записано.');

            return self::SUCCESS;
        }

        try {
            $report = $loader->load(
                $settings,
                $days,
                new DateTimeImmutable('today'),
                $entities,
                fn (string $line) => $this->line($line),
            );
        } catch (Throwable $exception) {
            $this->error('Выгрузка остановлена: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info(sprintf('Окно %s — %s.', $report['from'], $report['to']));

        foreach ($report['rows'] as $entity => $count) {
            $this->info(sprintf('  %s: %s строк', $entity, number_format($count, 0, ',', ' ')));
        }

        $this->line(sprintf('Готово за %s с.', $report['seconds']));

        foreach ($report['warnings'] as $warning) {
            $this->warn('  ! '.$warning);
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function entities(): array
    {
        $only = (string) ($this->option('only') ?? '');

        if ($only === '') {
            return SqlServerRetailExtrasLoader::ENTITIES;
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $only))));
    }

    private function days(): int
    {
        $option = $this->option('months');
        $months = is_string($option) && $option !== ''
            ? (int) $option
            : max(1, (int) config('one-c-exchange.sqlserver_retail.window_months', 3));

        return SqlServerRetailLoader::daysForMonths(new DateTimeImmutable('today'), $months);
    }
}
