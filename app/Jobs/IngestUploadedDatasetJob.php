<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\UploadedDataset;
use App\Services\Uploads\DocumentDatasetIngestor;
use App\Services\Uploads\TabularDatasetIngestor;
use App\Services\Uploads\UploadErrorMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Разобрать загруженный файл — в очереди, а не в веб-запросе.
 *
 * ClickHouseService принимает запись только из консольного контекста
 * (php artisan queue:work/queue:listen — то же, чем и запускается ETL
 * из 1С), и это правило не имеет исключения для загрузки файлов: сам
 * веб-запрос только сохраняет файл и создаёт запись со статусом
 * processing, а разбор происходит здесь.
 */
final class IngestUploadedDatasetJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly UploadedDataset $dataset,
    ) {}

    public function handle(TabularDatasetIngestor $tabular, DocumentDatasetIngestor $document): void
    {
        try {
            if ($this->dataset->isTabular()) {
                $tabular->ingest($this->dataset);
            } else {
                $document->ingest($this->dataset);
            }
        } catch (\Throwable $e) {
            Log::warning('Разбор загруженного файла не удался', [
                'dataset_id' => $this->dataset->id,
                'error' => $e->getMessage(),
            ]);

            $this->dataset->update([
                'status' => 'failed',
                'error_message' => UploadErrorMessage::for($e),
            ]);
        }
    }
}
