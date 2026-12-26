<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\LoadsFromSqlServer;
use App\Models\OneCSetting;
use App\Services\Analytics\SqlServerSupplyLoader;
use Illuminate\Console\Command;
use Throwable;

/**
 * Выгрузка поставщиков, закупок и складских документов из баз 1С за окно в месяцах.
 *
 * Дополняет etl:sqlserver-to-clickhouse и etl:sqlserver-extras: продажи, остатки, номенклатура,
 * магазины, списания, цены, себестоимость и движения этой командой не изменяются.
 * Что и как читается — см. SqlServerSupplyLoader.
 */
final class EtlSqlServerSupplyToClickHouse extends Command
{
    use LoadsFromSqlServer;

    protected $signature = 'etl:sqlserver-supply
        {--preserve-history : Перечитать последние дни, а более ранние данные той же базы сохранить}
        {--days= : Сколько последних дней перечитать (по умолчанию окно в месяцах, с сохранением истории — дни из настройки)}
        {--months= : Окно в месяцах: с той же даты столько месяцев назад по сегодня (по умолчанию — окно продаж из настройки)}
        {--only= : Что выгрузить, через запятую (без параметра — всё; полный список называет ошибка при неверном имени)}
        {--dry-run : Только показать, что будет прочитано, ничего не читая и не записывая}';

    protected $description = 'ETL: поставщики, закупки, поступления и возвраты, перемещения, пересчёты из баз 1С (MS SQL Server)';

    public function handle(SqlServerSupplyLoader $loader): int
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

        $loader = $this->withSqlServerSource($loader);

        if ($loader === null) {
            return self::FAILURE;
        }

        $entities = $this->entities();
        $preserve = (bool) $this->option('preserve-history');
        $days = $this->windowDays($preserve);

        $this->info(sprintf(
            'Источник: sqlsrv://%s:%d/%s, окно %d дн., выбрано: %s.',
            $settings->mysql_host,
            $settings->sqlPort(),
            $settings->mysql_database,
            $days,
            implode(', ', $entities),
        ));

        if ($this->option('dry-run')) {
            $this->line('  справочники: контрагенты и склады бухгалтерской базы, склады розничной;');
            $this->line('  розничная база, регистры по месяцам: закупки, расчёты с поставщиками, заказы, стоимость поставки, продажи по картам, акты излишков;');
            $this->line('  розничная база, документы: возвраты от покупателей, перемещения, пересчёты;');
            $this->line('  бухгалтерская база, документы: поступления и возвраты поставщикам, оприходования, инвентаризации.');
            $this->warn('Пробный запуск: ничего не прочитано и не записано.');

            return self::SUCCESS;
        }

        try {
            $report = $loader->load(
                $settings,
                $days,
                $this->storeToday(),
                $entities,
                fn (string $line) => $this->line($line),
                $preserve,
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
            return SqlServerSupplyLoader::ENTITIES;
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $only))));
    }
}
