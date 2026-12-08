<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Analytics\MartSync;
use App\Services\Analytics\MartSyncRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Наполнить витрину из базы, подключённой на странице «1С» — запасной путь через очередь.
 *
 * Основной путь — консольная команда mart:sync, которую кнопка запускает
 * отдельным процессом (см. MartSyncLauncher): она не зависит от воркера
 * очереди, а воркер, умерший посреди выгрузки, прежде оставлял «идёт загрузка»
 * на полдня. Задание остаётся на случай, когда процесс запустить не удалось.
 *
 * Вся работа — в MartSyncRunner, общем для всех входов.
 */
final class SyncMartFromConnectedSource implements ShouldQueue
{
    use Queueable;

    /** Выгрузка десятков миллионов строк идёт долго; срок с запасом. */
    public int $timeout = 21600;

    public int $tries = 1;

    /**
     * @param  string|null  $resumeFrom  Y-m-d: дозагрузить продажи с этого дня, ничего не заменяя.
     */
    public function __construct(public readonly ?string $resumeFrom = null) {}

    public function handle(MartSyncRunner $runner): void
    {
        $runner->run($this->resumeFrom);
    }

    public function failed(Throwable $exception): void
    {
        app(MartSync::class)->fail($exception->getMessage());
    }
}
