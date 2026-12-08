<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Что сказать пользователю, когда разбор загруженного файла не удался.
 *
 * Разбор сообщает о плохом файле обычным RuntimeException с готовой русской фразой («Файл пуст»,
 * «столбцов больше предела») — её и надо показать. Всё прочее — сбой системы: ошибка соединения
 * с базой, нехватка памяти. Её текст содержал строку подключения, имя учётной записи базы и пути
 * к файлам кода и показывался в списке файлов как есть. Такой текст уходит в журнал, а человеку —
 * понятная фраза без подробностей.
 */
final class UploadErrorMessage
{
    public const SYSTEM_FAILURE = 'Файл не удалось разобрать из-за внутренней ошибки. Попробуйте загрузить его ещё раз; '
        .'если ошибка повторится, обратитесь к администратору.';

    public static function for(Throwable $exception, ?int $datasetId = null): string
    {
        // Ровно RuntimeException — это сообщение разбора о самом файле. Наследники (PDOException,
        // QueryException и подобные) — сбои системы, хотя формально тоже RuntimeException.
        if ($exception::class === RuntimeException::class) {
            return mb_substr($exception->getMessage(), 0, 1000);
        }

        self::log($exception->getMessage(), $datasetId, $exception::class);

        return self::SYSTEM_FAILURE;
    }

    /** Технические подробности — только в журнал. */
    public static function log(string $details, ?int $datasetId = null, ?string $type = null): void
    {
        Log::error('Разбор загруженного файла не удался', [
            'dataset_id' => $datasetId,
            'type' => $type,
            'details' => mb_substr($details, 0, 2000),
        ]);
    }
}
