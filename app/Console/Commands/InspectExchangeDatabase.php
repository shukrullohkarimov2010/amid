<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\OneCSetting;
use App\Services\Data\ExchangeMapping;
use App\Services\Data\OneCMysqlProbe;
use Illuminate\Console\Command;
use Throwable;

/**
 * Осмотр обменной базы перед настройкой выгрузки.
 *
 * Устройство обменной базы у каждого своё: её пишет тот, кто делал обмен
 * в 1С. Настраивать соответствие «таблица — витрина» по догадке нельзя,
 * поэтому сначала смотрят, что в базе есть на самом деле.
 *
 * Команда ничего не меняет: она читает список таблиц и колонок и сверяет
 * его с описанным соответствием.
 */
final class InspectExchangeDatabase extends Command
{
    protected $signature = 'etl:mysql-inspect
        {--table= : Показать колонки одной таблицы}';

    protected $description = 'Осмотреть обменную базу MySQL и сверить соответствие с витриной';

    public function handle(OneCMysqlProbe $probe, ExchangeMapping $mapping): int
    {
        $settings = OneCSetting::getActive();

        if ($settings === null || ! $settings->hasMysqlConnection()) {
            $this->error('Подключение к обменной базе не настроено — заполните его на странице «1С».');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Обменная база: %s:%d/%s',
            $settings->mysql_host,
            $settings->mysql_port,
            $settings->mysql_database,
        ));
        $this->newLine();

        try {
            $schema = $probe->schema($settings);
        } catch (Throwable $exception) {
            $this->error('Не удалось прочитать схему: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($schema === []) {
            $this->warn('В базе нет ни одной таблицы.');

            return self::FAILURE;
        }

        $table = $this->option('table');

        if (is_string($table) && $table !== '') {
            return $this->showTable($schema, $table);
        }

        $this->line('<options=bold>Таблицы базы</>');

        foreach ($schema as $name => $columns) {
            $this->line(sprintf('  %-32s %d колонок', $name, count($columns)));
        }

        $this->newLine();
        $this->line('<options=bold>Соответствие витрине</>');

        $ready = true;

        foreach ($mapping->verifyAll($settings) as $entity => $check) {
            if ($check['ok']) {
                $this->line(sprintf('  <fg=green>✓</> %-14s таблица «%s» подходит', $entity, $check['table']));

                continue;
            }

            $ready = false;

            if ($check['missing_table']) {
                $this->line(sprintf(
                    '  <fg=yellow>!</> %-14s таблицы «%s» в базе нет',
                    $entity,
                    $check['table'],
                ));

                continue;
            }

            $this->line(sprintf(
                '  <fg=red>✗</> %-14s в таблице «%s» нет колонок: %s',
                $entity,
                $check['table'],
                implode(', ', $check['missing_columns']),
            ));
        }

        $this->newLine();

        if ($ready) {
            $this->info('Соответствие сходится — выгрузку можно запускать.');

            return self::SUCCESS;
        }

        $this->warn(
            'Соответствие не сходится. Поправьте config/one-c-exchange.php '
            .'(или переменные EXCHANGE_* в .env) под настоящие имена, показанные выше.',
        );

        return self::FAILURE;
    }

    /**
     * @param  array<string, list<string>>  $schema
     */
    private function showTable(array $schema, string $table): int
    {
        foreach ($schema as $name => $columns) {
            if (mb_strtolower($name) !== mb_strtolower($table)) {
                continue;
            }

            $this->line("<options=bold>Колонки таблицы «{$name}»</>");

            foreach ($columns as $column) {
                $this->line('  '.$column);
            }

            return self::SUCCESS;
        }

        $this->error("Таблицы «{$table}» в базе нет.");

        return self::FAILURE;
    }
}
