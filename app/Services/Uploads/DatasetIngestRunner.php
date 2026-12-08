<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\UploadedDataset;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Запуск разбора файла консольным процессом и ожидание результата.
 *
 * Запись в ClickHouse разрешена только из консоли, а очередь для файла —
 * лишнее звено: она требует живого воркера, а без него файл навсегда
 * оставался «обрабатывается». Процесс запускается здесь же и ждётся, память
 * ему даётся с запасом (лимит php.ini веб-процесса рассчитан на страницы, а
 * не на книги в сотню тысяч строк).
 *
 * Класс не final намеренно: тесты подменяют запуск, не поднимая процесс.
 */
class DatasetIngestRunner
{
    /** Дольше этого разбор считается зависшим. */
    private const TIMEOUT_SECONDS = 900;

    public function run(UploadedDataset $dataset): void
    {
        $php = (new PhpExecutableFinder)->find(false) ?: PHP_BINARY;

        $process = new Process(
            [$php, '-d', 'memory_limit=3072M', base_path('artisan'), 'uploads:ingest', (string) $dataset->getKey()],
            base_path(),
            $this->environment(),
        );
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable $exception) {
            UploadErrorMessage::log($exception->getMessage(), (int) $dataset->getKey(), $exception::class);
            $this->fail($dataset, UploadErrorMessage::SYSTEM_FAILURE);

            return;
        }

        $dataset->refresh();

        // Процесс упал, не успев сменить статус (например, кончилась память):
        // без этого запись осталась бы «обрабатывается» навсегда.
        if ($dataset->status === 'processing') {
            $tail = trim(mb_substr($process->getErrorOutput().' '.$process->getOutput(), -300));

            // Хвост вывода процесса — техника (строка подключения, пути): в журнал, а не пользователю.
            UploadErrorMessage::log($tail, (int) $dataset->getKey());
            $this->fail($dataset, UploadErrorMessage::SYSTEM_FAILURE);
        }
    }

    /**
     * Окружение дочернего процесса.
     *
     * Под Windows процесс, запущенный из веб-сервера без переменной SystemRoot, не может открыть сетевое
     * соединение: подключение к базе падало с «[2002] Unknown error while connecting», и любой файл
     * оставался неразобранным. На Linux переменная не нужна и ничего не меняет.
     *
     * @return array<string, string>|null
     */
    private function environment(): ?array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }

        $root = getenv('SystemRoot') ?: getenv('SYSTEMROOT') ?: 'C:\Windows';

        return ['SystemRoot' => $root, 'SYSTEMROOT' => $root];
    }

    private function fail(UploadedDataset $dataset, string $message): void
    {
        $dataset->update(['status' => 'failed', 'error_message' => mb_substr($message, 0, 1000)]);
    }
}
