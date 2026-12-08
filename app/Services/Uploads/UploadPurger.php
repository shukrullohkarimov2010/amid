<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\UploadedDataset;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Storage;

/**
 * Уборка загруженных файлов: просроченные таблицы и оборванные разборы.
 *
 * Исходный файл удаляется сразу после разбора, а таблица в витрине живёт
 * ограниченное время. Две разные уборки, и вторая нужна не для места, а для
 * честности: запись «обрабатывается», за которой давно никто не стоит, —
 * это обещание, которое не будет выполнено.
 */
final class UploadPurger
{
    public function __construct(private readonly ClickHouseService $clickHouse) {}

    /**
     * Убрать таблицы, срок хранения которых вышел. Только из консоли: удаляет таблицы витрины.
     *
     * @return int сколько записей убрано
     */
    public function purgeExpired(): int
    {
        $count = 0;

        UploadedDataset::query()
            ->where('kind', 'tabular')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->each(function (UploadedDataset $dataset) use (&$count): void {
                $this->dropTable($dataset);
                Storage::disk((string) config('uploads.disk'))->delete($dataset->storage_path);
                $dataset->delete();
                $count++;
            });

        return $count;
    }

    /**
     * Пометить оборвавшиеся разборы как неудачные. Работает и из веба: трогает только записи.
     *
     * @return int сколько записей помечено
     */
    public function failStale(): int
    {
        $stale = UploadedDataset::query()
            ->where('status', 'processing')
            ->where('created_at', '<', now()->subMinutes((int) config('uploads.stale_minutes', 30)))
            ->get();

        foreach ($stale as $dataset) {
            $dataset->update([
                'status' => 'failed',
                'error_message' => $dataset->isTabular()
                    ? 'Разбор прервался: процесс остановился раньше, чем закончил. Загрузите файл ещё раз.'
                    : 'Разбор документа не начался: не запущен обработчик очереди (php artisan queue:work).',
            ]);
        }

        return $stale->count();
    }

    private function dropTable(UploadedDataset $dataset): void
    {
        if ($dataset->clickhouse_table === null) {
            return;
        }

        $this->clickHouse->command(sprintf(
            'DROP TABLE IF EXISTS %s.%s',
            config('services.clickhouse.database', 'analytics'),
            $dataset->clickhouse_table,
        ));
    }
}
