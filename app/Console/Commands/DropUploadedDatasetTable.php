<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Data\ClickHouseService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Удалить из витрины таблицу загруженного файла.
 *
 * DROP TABLE — запись, а запись в ClickHouse разрешена только из консоли. Поэтому удаление файла в чате
 * запускает эту команду отдельным процессом и ждёт её (см. DatasetIngestRunner::dropTable). Очередь для этого
 * не годится: при драйвере `sync` задание выполняется прямо в веб-запросе, запись запрещена, и файл
 * не удалялся — без единого слова пользователю.
 *
 * Имя таблицы проверяется своим форматом перед подстановкой в SQL: подставить сюда можно только `dataset_<число>`.
 */
final class DropUploadedDatasetTable extends Command
{
    protected $signature = 'uploads:drop-table {table : Имя таблицы загруженного файла, например dataset_12}';

    protected $description = 'Удалить из витрины таблицу загруженного файла';

    public function handle(ClickHouseService $clickHouse): int
    {
        $table = (string) $this->argument('table');

        if (preg_match('/^dataset_\d+$/', $table) !== 1) {
            $this->error('Имя таблицы не похоже на таблицу загруженного файла.');

            return self::FAILURE;
        }

        $database = (string) config('services.clickhouse.database', 'analytics');

        try {
            $clickHouse->command("DROP TABLE IF EXISTS {$database}.{$table}");
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Таблица {$table} удалена.");

        return self::SUCCESS;
    }
}
