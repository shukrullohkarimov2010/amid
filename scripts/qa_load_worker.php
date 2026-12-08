<?php

/**
 * Агент I: рабочий процесс нагрузочной проверки аналитических инструментов (без LLM).
 * Один процесс = один «пользователь»: загружает приложение и гоняет набор инструментов по кругу.
 *
 *   . scripts/qa_env.sh && CACHE_STORE=array php scripts/qa_load_worker.php <раундов> [почта]
 *
 * Печатает JSON-строку на вызов: {tool, ms, ok}. Работает только на QA-схеме.
 */
require __DIR__.'/../vendor/autoload.php';

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'amid_ai_qa') {
    fwrite(STDERR, "Отказ: только на amid_ai_qa.\n");
    exit(1);
}

$rounds = (int) ($argv[1] ?? 3);
$user = User::query()->where('email', $argv[2] ?? 'qa-admin@example.test')->firstOrFail();
$registry = app(ToolRegistry::class);

$calls = [
    ['run_pivot_query', ['limit' => 100, 'measures' => ['revenue', 'margin'], 'order_by' => 'revenue', 'dimensions' => ['category'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'order_direction' => 'desc']],
    ['run_pivot_query', ['limit' => 10, 'measures' => ['revenue', 'margin'], 'order_by' => 'revenue', 'dimensions' => ['warehouse'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-15', 'order_direction' => 'desc']],
    ['run_pivot_query', ['limit' => 15, 'measures' => ['revenue', 'quantity'], 'order_by' => 'revenue', 'dimensions' => ['product_name'], 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'order_direction' => 'desc']],
    ['analyze_trend', ['grain' => 'day', 'measure' => 'revenue', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31']],
    ['abc_xyz_analysis', ['measure' => 'revenue', 'dimension' => 'product_name', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'include_xyz' => true]],
    ['inventory_analytics', ['action' => 'overview', 'period' => 'last_90_days', 'include_warehouses' => true]],
    ['store_directory', ['limit' => 50, 'action' => 'performance', 'group_by' => 'city', 'order_by' => 'revenue', 'period_start' => '2026-11-01', 'period_end' => '2026-11-15', 'order_direction' => 'desc']],
];

for ($round = 0; $round < $rounds; $round++) {
    foreach ($calls as [$name, $arguments]) {
        $started = microtime(true);
        $ok = false;
        $error = null;

        try {
            $result = $registry->get($name)->execute($arguments, $user);
            $ok = ($result['success'] ?? false) === true;
            $error = $ok ? null : mb_substr((string) ($result['error'] ?? 'неуспех'), 0, 120);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 120);
        }

        echo json_encode(['tool' => $name, 'ms' => (int) round((microtime(true) - $started) * 1000), 'ok' => $ok, 'error' => $error], JSON_UNESCAPED_UNICODE)."\n";
    }
}
