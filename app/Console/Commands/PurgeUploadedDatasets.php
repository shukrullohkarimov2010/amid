<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Uploads\UploadPurger;
use Illuminate\Console\Command;

/**
 * Убрать просроченные загруженные таблицы и пометить оборвавшиеся разборы.
 */
final class PurgeUploadedDatasets extends Command
{
    protected $signature = 'uploads:purge';

    protected $description = 'Удалить загруженные таблицы с истёкшим сроком и пометить оборвавшиеся разборы';

    public function handle(UploadPurger $purger): int
    {
        $failed = $purger->failStale();
        $purged = $purger->purgeExpired();

        $this->info(sprintf('Убрано просроченных таблиц: %d. Оборвавшихся разборов помечено: %d.', $purged, $failed));

        return self::SUCCESS;
    }
}
