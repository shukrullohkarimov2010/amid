<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Analytics\MartSync;
use App\Services\Analytics\MartSyncRunner;
use Illuminate\Console\Command;

/**
 * Выгрузить подключённую базу в витрину: со сверкой и подменой таблиц.
 *
 * Эту команду запускает кнопка «Загрузить данные» отдельным процессом (без
 * воркера очереди), она же годится для запуска вручную и по расписанию.
 * Оборвавшуюся выгрузку команда продолжает сама — по контрольной точке.
 */
final class SyncMart extends Command
{
    protected $signature = 'mart:sync
        {--preserve-history : Ночное обновление SQL Server: перечитать последние дни, историю той же базы сохранить}
        {--full : Заменить продажи SQL Server целиком окном загрузки, не сохраняя историю}
        {--resume-from= : Дозагрузить продажи с этого дня (Y-m-d), ничего не заменяя}';

    protected $description = 'Загрузить подключённую базу в витрину со сверкой и атомарной подменой';

    public function handle(MartSyncRunner $runner, MartSync $sync): int
    {
        $from = $this->option('resume-from');

        $runner->run(is_string($from) && $from !== '' ? $from : null, (bool) $this->option('preserve-history'), (bool) $this->option('full'));

        $status = $sync->status();
        $state = $status['state'] ?? 'неизвестно';

        if ($state === 'done') {
            $this->info((string) ($status['report']['summary'] ?? 'Загрузка завершена.'));

            return self::SUCCESS;
        }

        $this->error('Загрузка не завершена: '.($status['message'] ?? $state));

        return self::FAILURE;
    }
}
