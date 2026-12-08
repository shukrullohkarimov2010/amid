<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UploadedDataset;
use App\Services\Uploads\TabularDatasetIngestor;
use App\Services\Uploads\UploadErrorMessage;
use Illuminate\Console\Command;
use Throwable;

/**
 * Разобрать загруженную таблицу и положить её в витрину.
 *
 * Запись в ClickHouse разрешена только из консоли, поэтому веб-запрос не
 * разбирает файл сам, а запускает эту команду отдельным процессом и ждёт её
 * (см. DatasetIngestRunner). Очередь и её воркер для этого не нужны: файл
 * готов через секунды, а не «когда-нибудь, если воркер жив».
 */
final class IngestUploadedDataset extends Command
{
    protected $signature = 'uploads:ingest {dataset : Идентификатор записи загруженного файла}';

    protected $description = 'Разобрать загруженную таблицу (xlsx/xls/xlsm/csv) и загрузить её в витрину';

    public function handle(TabularDatasetIngestor $ingestor): int
    {
        $dataset = UploadedDataset::query()->find($this->argument('dataset'));

        if ($dataset === null || ! $dataset->isTabular()) {
            $this->error('Запись загруженной таблицы не найдена.');

            return self::FAILURE;
        }

        try {
            $ingestor->ingest($dataset);
        } catch (Throwable $exception) {
            $dataset->update([
                'status' => 'failed',
                'error_message' => UploadErrorMessage::for($exception, (int) $dataset->getKey()),
            ]);

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $dataset->refresh();
        $this->info(sprintf('Загружено строк: %d.', (int) $dataset->row_count));

        return self::SUCCESS;
    }
}
