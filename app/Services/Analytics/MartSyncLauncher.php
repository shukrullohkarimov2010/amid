<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Jobs\SyncMartFromConnectedSource;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Запуск выгрузки в витрину отдельным процессом.
 *
 * Очередь для этого — лишнее звено: она требует живого воркера, а воркер,
 * умерший посреди выгрузки, оставлял «идёт загрузка» на полдня и дубли задач
 * за кнопкой. Процесс запускается напрямую и живёт сам по себе, пока веб-
 * запрос давно закончился; его состояние видно по пульсу (MartSync).
 *
 * Если процесс запустить не вышло, задание уходит в очередь — как раньше.
 *
 * Класс не final намеренно: тесты подменяют запуск, не поднимая процесс.
 */
class MartSyncLauncher
{
    /** Сколько секунд ждать, пока процесс займёт выгрузку и отметится в состоянии. */
    private const STARTUP_WAIT_SECONDS = 8;

    public function __construct(private readonly MartSync $sync) {}

    /**
     * @return 'process'|'queue' чем запущено
     */
    public function start(?string $resumeFrom = null): string
    {
        if ($this->spawn($resumeFrom)) {
            return 'process';
        }

        Log::warning('Отдельный процесс выгрузки не запустился — задание поставлено в очередь');
        SyncMartFromConnectedSource::dispatch($resumeFrom);

        return 'queue';
    }

    private function spawn(?string $resumeFrom): bool
    {
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;
        $arguments = ['-d', 'memory_limit=1024M', base_path('artisan'), 'mart:sync'];

        if ($resumeFrom !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $resumeFrom) === 1) {
            $arguments[] = '--resume-from='.$resumeFrom;
        }

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                // «start /B» отдаёт управление сразу; процесс переживает запрос.
                $command = 'start "" /B '.implode(' ', array_map(static fn (string $part): string => '"'.$part.'"', [$php, ...$arguments])).' > NUL 2>&1';
                $handle = popen($command, 'r');

                if ($handle === false) {
                    return false;
                }

                pclose($handle);
            } else {
                $command = 'nohup '.implode(' ', array_map('escapeshellarg', [$php, ...$arguments])).' > /dev/null 2>&1 &';
                exec($command);
            }
        } catch (\Throwable $exception) {
            Log::error('Не удалось запустить процесс выгрузки', ['error' => $exception->getMessage()]);

            return false;
        }

        // Процесс считается запущенным, когда он занял выгрузку и отметился.
        $deadline = time() + self::STARTUP_WAIT_SECONDS;

        while (time() < $deadline) {
            if ($this->sync->isRunning()) {
                return true;
            }

            usleep(250_000);
        }

        return false;
    }
}
