<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\OneCSetting;

final class OneCSettingsUpdated
{
    public function __construct(
        public readonly OneCSetting $settings,
        public readonly int|string|null $userId,
    ) {}
}
