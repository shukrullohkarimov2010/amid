<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Data\ClickHouseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Удалить таблицу файла из ClickHouse при удалении самой записи.
 *
 * В очереди по той же причине, что и IngestUploadedDatasetJob: DROP TABLE —
 * запись, а запись в ClickHouse разрешена только из консольного контекста.
 *
 * Имя таблицы проверяется своим форматом перед подстановкой в SQL, а не
 * доверяется как есть: даже при единственном месте вызова (контроллер
 * удаления) дешёвая проверка здесь дешевле, чем уязвимость, найденная
 * при следующей правке того единственного места.
 */
final class DropUploadedDatasetTableJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly string $table,
    ) {}

    public function handle(ClickHouseService $clickHouse): void
    {
        if (preg_match('/^dataset_\d+$/', $this->table) !== 1) {
            Log::warning('Отклонено имя таблицы при удалении файла', ['table' => $this->table]);

            return;
        }

        $database = (string) config('services.clickhouse.database', 'analytics');

        $clickHouse->command("DROP TABLE IF EXISTS {$database}.{$this->table}");
    }
}
