<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DatabaseAccessRequest;
use Illuminate\Console\Command;

final class ExpireDatabaseAccessRequests extends Command
{
    protected $signature = 'db-access:expire';

    protected $description = 'Пометить истёкшими запросы на подключение базы, которые не получили ответа за 14 дней';

    public function handle(): int
    {
        $expired = DatabaseAccessRequest::expireOverdue();

        $this->info("Помечено истёкшими запросов: {$expired}.");

        return self::SUCCESS;
    }
}
