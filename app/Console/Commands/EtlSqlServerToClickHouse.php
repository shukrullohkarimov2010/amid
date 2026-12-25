<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OneCSetting;
use App\Services\Analytics\SqlServerRetailLoader;
use App\Services\Data\WindowsSqlServerReader;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Throwable;

/**
 * Выгрузка розничной базы 1С на MS SQL Server в витрину.
 *
 * Подключение берётся из настроек «1С» (драйвер MS SQL Server). Что и как
 * читается — см. SqlServerRetailLoader. Витрина подменяется только после
 * сверки с прочитанным, поэтому оборванный запуск прежнюю витрину не портит.
 */
final class EtlSqlServerToClickHouse extends Command
{
    protected $signature = 'etl:sqlserver-to-clickhouse
        {--preserve-history : Сохранить предыдущие продажи той же базы и обновить последние дни}
        {--days= : Сколько последних дней продаж выгрузить, считая сегодняшний (по умолчанию окно в месяцах из настройки)}
        {--only= : Что выгрузить: sales, stock (через запятую). Остатки читаются быстро и не требуют перечитывать чеки}
        {--dry-run : Только показать, что будет прочитано, ничего не читая и не записывая}';

    protected $description = 'ETL: выгрузка розничной базы 1С (MS SQL Server) в ClickHouse';

    public function handle(SqlServerRetailLoader $loader): int
    {
        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            $this->error('Подключение к базе не настроено — заполните его на странице «1С».');

            return self::FAILURE;
        }

        if ($settings->sqlDriver() !== 'sqlsrv') {
            $this->error('Эта выгрузка — для MS SQL Server; в настройках выбрана другая СУБД. Для неё есть etl:mysql-to-clickhouse.');

            return self::FAILURE;
        }

        if (PHP_OS_FAMILY === 'Windows' && config('one-c-exchange.sqlserver_retail.powershell')) {
            $loader = app()->makeWith(SqlServerRetailLoader::class, ['source' => app(WindowsSqlServerReader::class)]);
        } elseif (! in_array('sqlsrv', \PDO::getAvailableDrivers(), true)) {
            $this->error('В PHP не загружено расширение pdo_sqlsrv: подключиться к MS SQL Server нечем.');

            return self::FAILURE;
        }

        $preserve = (bool) $this->option('preserve-history');
        $today = $preserve ? new DateTimeImmutable('today', new DateTimeZone(config('one-c.sqlserver.timezone', 'Asia/Dushanbe'))) : new DateTimeImmutable('today');
        $days = $this->days();
        if ($preserve && ! $this->option('dry-run')) {
            try {
                $days = $loader->refreshDays($settings, $today, $days);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $this->info(sprintf(
            'Источник: sqlsrv://%s:%d/%s, продажи за %d дн.',
            $settings->mysql_host,
            $settings->sqlPort(),
            $settings->mysql_database,
            $days,
        ));

        if ($this->option('dry-run')) {
            $this->line('  читается: номенклатура, категории и группы, магазины;');
            $this->line('  продажи: строки проведённых чеков ККМ неделями и себестоимость за 3 месяца до окна;');
            $this->line('  остатки: текущие итоги регистра «Товары на складах».');
            $this->line('  выбрано: '.implode(', ', $this->entities()));
            $this->warn('Пробный запуск: ничего не прочитано и не записано.');

            return self::SUCCESS;
        }

        try {
            $report = $loader->load(
                $settings,
                $days,
                $today,
                fn (string $line) => $this->line($line),
                $this->entities(),
                $preserve,
            );
        } catch (Throwable $exception) {
            $this->error('Выгрузка остановлена: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();

        if (in_array(SqlServerRetailLoader::ENTITY_SALES, $report['entities'], true)) {
            $this->info(sprintf(
                'Продажи %s — %s: %s строк, %s чеков, %s артикулов, выручка %s.',
                $report['stats']['first_day'],
                $report['stats']['last_day'],
                number_format((int) $report['stats']['rows'], 0, ',', ' '),
                number_format((int) $report['stats']['documents'], 0, ',', ' '),
                number_format((int) $report['stats']['skus'], 0, ',', ' '),
                number_format((float) $report['stats']['revenue'], 2, ',', ' '),
            ));
        }

        if (in_array(SqlServerRetailLoader::ENTITY_STOCK, $report['entities'], true)) {
            $this->info(sprintf(
                'Остатки: %s строк, %s артикулов, %s складов.',
                number_format((int) $report['stats']['stock_rows'], 0, ',', ' '),
                number_format((int) $report['stats']['stock_skus'], 0, ',', ' '),
                number_format((int) $report['stats']['stock_warehouses'], 0, ',', ' '),
            ));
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
            return [SqlServerRetailLoader::ENTITY_SALES, SqlServerRetailLoader::ENTITY_STOCK];
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $only))));
    }

    private function days(): int
    {
        $option = $this->option('days');

        if (is_string($option) && $option !== '') {
            return (int) $option;
        }

        $months = max(1, (int) config('one-c-exchange.sqlserver_retail.window_months', 1));

        return SqlServerRetailLoader::daysForMonths(new DateTimeImmutable('today'), $months);
    }
}
