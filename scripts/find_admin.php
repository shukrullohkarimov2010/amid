<?php

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;

try {
    $user = User::role('admin')->first();
    if ($user) {
        echo 'FOUND:'.$user->id.PHP_EOL;
    } else {
        echo "NONE\n";
    }
} catch (Throwable $e) {
    echo 'ERROR:'.$e->getMessage().PHP_EOL;
}
