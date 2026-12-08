<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Uploads;

use App\Services\Uploads\UploadErrorMessage;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * Живая проверка загрузки файла: разбор упал на соединении с базой, и в списке файлов пользователь увидел
 * строку подключения, имя учётной записи `root` и пути к файлам кода. Сообщение о плохом файле показывается
 * как есть, а сбой системы — общей фразой; подробности уходят в журнал.
 */
final class UploadErrorMessageTest extends TestCase
{
    public function test_a_message_about_the_file_itself_is_shown_as_is(): void
    {
        $this->assertSame('Файл пуст: в нём нет ни одной заполненной строки.', UploadErrorMessage::for(new RuntimeException('Файл пуст: в нём нет ни одной заполненной строки.')));
    }

    public function test_a_system_failure_is_hidden_and_logged(): void
    {
        Log::spy();

        $message = UploadErrorMessage::for(new PDOException('SQLSTATE[HY000] [2002] mysql:host=127.0.0.1;port=3300;dbname=amid-ai, root'), 82);

        $this->assertSame(UploadErrorMessage::SYSTEM_FAILURE, $message);
        $this->assertStringNotContainsString('root', $message);
        $this->assertStringNotContainsString('127.0.0.1', $message);

        Log::shouldHaveReceived('error')->once();
    }
}
