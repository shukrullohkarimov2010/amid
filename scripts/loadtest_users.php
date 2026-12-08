<?php

/**
 * Временные пользователи для нагрузочного теста чата.
 *
 *   php scripts/loadtest_users.php setup [N]   — создать N (по умолчанию 10) и выпустить токены
 *   php scripts/loadtest_users.php teardown    — удалить их и всё, что они успели создать
 *
 * Адреса loadtest+N@example.test; токены — storage/logs/loadtest_tokens.json.
 * Реальные учётные записи не затрагиваются.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';
$count = (int) ($argv[2] ?? 10);
$tokensFile = __DIR__.'/../storage/logs/loadtest_tokens.json';

if ($mode === 'setup') {
    $tokens = [];

    for ($i = 1; $i <= $count; $i++) {
        $user = User::query()->firstOrCreate(
            ['email' => "loadtest+{$i}@example.test"],
            ['name' => "Loadtest {$i}", 'password' => Hash::make(bin2hex(random_bytes(12)))],
        );

        $user->forceFill(['email_verified_at' => now()])->save();
        $user->syncRoles(['admin']);
        $tokens[] = ['user_id' => $user->id, 'token' => $user->createToken('loadtest')->plainTextToken];
    }

    file_put_contents($tokensFile, json_encode($tokens, JSON_PRETTY_PRINT));
    echo "Создано пользователей: {$count}\n";

    exit(0);
}

if ($mode === 'teardown') {
    $ids = User::query()->where('email', 'like', 'loadtest+%@example.test')->pluck('id')->all();

    if ($ids === []) {
        echo "Временных пользователей нет.\n";

        exit(0);
    }

    $deleted = [];

    // Всё, что ссылается на пользователей через user_id/tokenable_id/model_id.
    foreach (Schema::getTables() as $table) {
        $name = $table['name'];

        foreach (['user_id', 'tokenable_id', 'model_id'] as $column) {
            if (! Schema::hasColumn($name, $column)) {
                continue;
            }

            $query = DB::table($name)->whereIn($column, $ids);

            if ($column === 'tokenable_id') {
                $query->where('tokenable_type', User::class);
            }

            if ($column === 'model_id') {
                $query->where('model_type', User::class);
            }

            $count = $query->delete();

            if ($count > 0) {
                $deleted[$name] = ($deleted[$name] ?? 0) + $count;
            }
        }
    }

    User::query()->whereIn('id', $ids)->delete();
    @unlink($tokensFile);

    echo 'Удалено пользователей: '.count($ids).'; связанные строки: '.json_encode($deleted)."\n";

    exit(0);
}

echo "Использование: setup [N] | teardown\n";
