<?php

use App\Providers\AIServiceProvider;
use App\Providers\AppServiceProvider;
use Spatie\Permission\PermissionServiceProvider;

return [
    AppServiceProvider::class,
    AIServiceProvider::class,
    PermissionServiceProvider::class,
];
