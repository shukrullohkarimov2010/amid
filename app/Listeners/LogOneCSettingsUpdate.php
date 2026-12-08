<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\OneCSettingsUpdated;
use Illuminate\Support\Facades\Log;

final class LogOneCSettingsUpdate
{
    public function handle(OneCSettingsUpdated $event): void
    {
        Log::info('1C integration settings updated', [
            'user_id' => $event->userId,
            'base_url' => $event->settings->base_url,
            'verify_ssl' => $event->settings->verify_ssl,
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
