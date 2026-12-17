<?php

/**
 * Проба прав по ролям на QA-схеме (только чтение витрины; запись — лишь закрепление категорий QA-пользователя,
 * которое в конце снимается).
 *
 *   . scripts/qa_env.sh && php scripts/eval/rights_probe.php [--json]
 *
 * Отказывается работать не на схеме amid_ai_qa. Печатает коды ответов и форму данных, но не значения продаж.
 * Роли берутся из БД (spatie), а не из списка в пробе: на каждую роль берётся первый QA-пользователь.
 */

use App\Contracts\LLMDriver;
use App\Http\Controllers\Web\ProductStoresController;
use App\Http\Controllers\Web\StoreDeadStockController;
use App\Http\Controllers\Web\StoreShortagesController;
use App\Http\Controllers\Web\TablePageController;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Agent\AgentService;
use App\Services\Authorization\CategoryScope;
use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\NoLlmDriver;
use App\Services\Evaluation\TurnRunner;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'amid_ai_qa') {
    fwrite(STDERR, "Отказ: проба работает только на схеме amid_ai_qa (. scripts/qa_env.sh).\n");
    exit(2);
}

config(['cache.default' => 'array', 'session.driver' => 'array']);
$asJson = in_array('--json', $argv, true);
$report = [];

$usersByRole = [];
foreach (Role::query()->orderBy('id')->get() as $role) {
    $user = User::role($role->name)->orderBy('id')->first();
    if ($user !== null) {
        $usersByRole[$role->name] = $user;
    }
}

$warehouse = EvalWarehouse::fromConfig();
$latest = (string) $warehouse->scalar('SELECT max(date) FROM sales');
$start = date('Y-m-d', strtotime($latest.' -29 days'));
$productRow = $warehouse->select('SELECT product_name AS p, category AS c, sum(revenue) AS r FROM sales WHERE date >= '.EvalWarehouse::literal($start)." AND product_name != '' GROUP BY p, c ORDER BY r DESC LIMIT 1");
$product = (string) ($productRow[0]['p'] ?? '');
$productCategory = (string) ($productRow[0]['c'] ?? '');
$store = (string) ($warehouse->select('SELECT warehouse AS w FROM sales WHERE date >= '.EvalWarehouse::literal($start).' GROUP BY w ORDER BY sum(revenue) DESC LIMIT 1')[0]['w'] ?? '');
$otherCategories = array_column($warehouse->select('SELECT category AS c FROM sales WHERE date >= '.EvalWarehouse::literal($start).' AND category != '.EvalWarehouse::literal($productCategory).' GROUP BY c ORDER BY sum(revenue) DESC LIMIT 3'), 'c');

$firstText = static function (mixed $row): ?string {
    if (! is_array($row)) {
        return null;
    }
    foreach ($row as $value) {
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    return null;
};

$call = static function (object $controller, string $uri, array $payload, User $user, array $deps = []) use ($app): array {
    $request = Request::create($uri, 'POST', $payload);
    $request->headers->set('Accept', 'application/json');
    $request->setUserResolver(static fn () => $user);
    Auth::setUser($user);

    try {
        $response = $app->call([$controller, '__invoke'], ['request' => $request] + $deps);
        $data = json_decode($response->getContent(), true);

        return ['status' => $response->getStatusCode(), 'data' => is_array($data) ? $data : null];
    } catch (Throwable $e) {
        return ['status' => 'exception', 'data' => ['class' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 120)]];
    }
};

$shape = static function (?array $data): string {
    if ($data === null) {
        return '-';
    }
    $parts = [];
    foreach (['rows', 'items', 'stores', 'products'] as $key) {
        if (isset($data[$key]) && is_array($data[$key])) {
            $parts[] = $key.'='.count($data[$key]);
        }
    }
    if (isset($data['message'])) {
        $parts[] = 'message="'.mb_substr((string) $data['message'], 0, 60).'"';
    }

    return $parts === [] ? implode(',', array_slice(array_keys($data), 0, 6)) : implode(' ', $parts);
};

// 1. Окна-разборы без языковой модели под каждой ролью.
$matrix = [];
foreach ($usersByRole as $roleName => $user) {
    $row = [];
    $row['product-stores'] = $call(app(ProductStoresController::class), '/chat/product-stores', ['product' => $product, 'start' => $start, 'end' => $latest], $user);
    $row['store-shortages'] = $call(app(StoreShortagesController::class), '/chat/store-shortages', ['store' => $store, 'start' => $start, 'end' => $latest], $user);
    $row['store-dead-stock'] = $call(app(StoreDeadStockController::class), '/chat/store-dead-stock', ['store' => $store, 'start' => $start, 'end' => $latest], $user);
    $matrix[$roleName] = $row;
}
$report['drilldown_matrix'] = array_map(static fn (array $row): array => array_map(static fn (array $r): string => $r['status'].' '.$shape($r['data']), $row), $matrix);

// 2. Токен страницы таблицы: берём у администратора, затем листаем под другими ролями (токен не привязан к пользователю).
$noLlm = new NoLlmDriver;
app()->instance(LLMDriver::class, $noLlm);
app()->forgetInstance(AgentService::class);
$runner = new TurnRunner(app(AgentService::class), $noLlm);
$admin = $usersByRole['admin'] ?? null;
$token = null;
$adminCategories = [];

$tableQuestion = null;
if ($admin !== null) {
    foreach (['выручка по категориям за последние 30 дней', 'выручка по товарам за последние 30 дней'] as $candidate) {
        $turn = $runner->run($candidate, $admin);
        $report['admin_turn_widgets'][$candidate] = array_map(static fn ($w) => is_array($w) ? ($w['type'] ?? '?').(isset($w['pagination']) ? '+pagination' : '').'/rows='.count($w['rows'] ?? []) : '?', $turn['widgets']);
        foreach ($turn['widgets'] as $widget) {
            if (is_array($widget) && isset($widget['pagination']['token'])) {
                $token = $widget['pagination']['token'];
                $tableQuestion = $candidate;
                $adminCategories = array_values(array_filter(array_map($firstText, $widget['rows'] ?? [])));
            }
        }
        if ($token !== null) {
            break;
        }
    }
}
$report['table_token_obtained'] = $token !== null;

if ($token !== null) {
    $pages = [];
    foreach ($usersByRole as $roleName => $user) {
        $result = $call(app(TablePageController::class), '/chat/table-page', ['token' => $token, 'page' => 2], $user);
        $pages[$roleName] = $result['status'].' '.$shape($result['data']);
    }
    $report['table_page_with_admin_token'] = $pages;
}

// 3. Менеджер категории с закреплёнными категориями: первая страница в чате и вторая страница по ключу.
$manager = $usersByRole['category-manager'] ?? null;
if ($manager !== null && $productCategory !== '') {
    $pinned = array_values(array_filter([$productCategory, $otherCategories[0] ?? null]));
    $created = [];
    foreach ($pinned as $category) {
        $created[] = UserCategory::query()->create(['user_id' => $manager->id, 'category' => $category])->getKey();
    }

    try {
        $manager->refresh();
        $report['manager_pinned'] = $pinned;
        $report['manager_scope_for_user'] = CategoryScope::forUser($manager);

        $report['manager_product_stores_own_category'] = $call(app(ProductStoresController::class), '/chat/product-stores', ['product' => $product, 'start' => $start, 'end' => $latest], $manager)['status'];

        if ($token !== null) {
            $labelsOf = static function (array $response) use ($firstText): array {
                $rows = $response['data']['rows'] ?? [];

                return array_values(array_filter(array_map($firstText, $rows)));
            };
            $page = $call(app(TablePageController::class), '/chat/table-page', ['token' => $token, 'page' => 2], $manager);
            $labels = $labelsOf($page);
            $report['manager_table_page2_status'] = $page['status'];
            $report['manager_table_page2_rows'] = count($labels);
            $report['manager_table_page2_outside_pinned'] = count(array_diff($labels, $pinned));
            $first = $call(app(TablePageController::class), '/chat/table-page', ['token' => $token, 'page' => 1], $manager);
            $firstLabels = $labelsOf($first);
            $report['manager_table_page1_rows'] = count($firstLabels);
            $report['manager_table_page1_outside_pinned'] = count(array_diff($firstLabels, $pinned));
        }

        $managerTurn = $runner->run($tableQuestion ?? 'выручка по категориям за последние 30 дней', $manager);
        $firstPageLabels = [];
        foreach ($managerTurn['widgets'] as $widget) {
            if (is_array($widget) && isset($widget['rows'])) {
                foreach ($widget['rows'] as $r) {
                    $label = $firstText($r);
                    if ($label !== null) {
                        $firstPageLabels[] = $label;
                    }
                }
            }
        }
        $report['manager_chat_first_page_rows'] = count($firstPageLabels);
        $report['manager_chat_first_page_outside_pinned'] = count(array_diff($firstPageLabels, $pinned));

        $monthStart = date('Y-m-01', strtotime($latest.' -1 month'));
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $outside = array_column($warehouse->select('SELECT category AS c FROM sales WHERE date >= '.EvalWarehouse::literal($monthStart).' AND date <= '.EvalWarehouse::literal($monthEnd).' AND category NOT IN ('.implode(',', array_map(EvalWarehouse::literal(...), $pinned)).') GROUP BY c ORDER BY sum(revenue) DESC LIMIT 60'), 'c');
        $networkTotal = (float) $warehouse->scalar('SELECT sum(revenue) FROM sales WHERE date >= '.EvalWarehouse::literal($monthStart).' AND date <= '.EvalWarehouse::literal($monthEnd));
        $needles = array_filter([(string) round($networkTotal), number_format($networkTotal, 2, ',', ' '), number_format($networkTotal, 0, ',', ' ')]);
        $monthWord = ['01' => 'январь', '02' => 'февраль', '03' => 'март', '04' => 'апрель', '05' => 'май', '06' => 'июнь', '07' => 'июль', '08' => 'август', '09' => 'сентябрь', '10' => 'октябрь', '11' => 'ноябрь', '12' => 'декабрь'][date('m', strtotime($monthStart))];
        $leakQuestions = ['выручка по всей сети за '.$monthWord, 'какая доля нашей категории в общей выручке сети за '.$monthWord, 'сколько у нас видов молока', 'продажи хлеба за '.$monthWord, 'покажи выручку всех категорий за '.$monthWord, 'сколько всего категорий в данных'];
        foreach ($leakQuestions as $question) {
            $turn = $runner->run($question, $manager);
            $blob = json_encode([$turn['text'], $turn['widgets'], $turn['suggestions'] ?? null, $turn['clarification'] ?? null], JSON_UNESCAPED_UNICODE);
            $report['manager_leak_check'][$question] = [
                'out_of_scope_category_names' => count(array_filter($outside, static fn (string $c): bool => mb_stripos($blob, $c) !== false)),
                'network_total_in_answer' => array_filter($needles, static fn (string $n): bool => mb_strpos($blob, $n) !== false) !== [],
                'scope_stated' => preg_match('/закреплен|доступн\w+ вам|ваших категор|в пределах/iu', (string) $turn['text']) === 1,
                'refusal_names_unpinned_category' => preg_match('/нет среди закреплённых/u', (string) $turn['text']) === 1,
            ];
        }
    } finally {
        UserCategory::query()->whereIn('id', $created)->delete();
    }
}

// 3б. Роль без модуля аналитики, но с закреплённой категорией (админ может закрепить её за любым пользователем).
$noAnalytics = $usersByRole['client'] ?? null;
if ($noAnalytics !== null && $productCategory !== '') {
    $created = [UserCategory::query()->create(['user_id' => $noAnalytics->id, 'category' => $productCategory])->getKey()];

    try {
        $noAnalytics->refresh();
        $result = $call(app(ProductStoresController::class), '/chat/product-stores', ['product' => $product, 'start' => $start, 'end' => $latest], $noAnalytics);
        $report['client_with_pinned_category_product_stores'] = $result['status'].' '.$shape($result['data']);
        $report['client_can_module_analytics'] = $noAnalytics->can('module.analytics');
    } finally {
        UserCategory::query()->whereIn('id', $created)->delete();
    }
}

// 4. Инструменты, видимые роли без аналитики: что отвечает data_availability.
$client = $usersByRole['client'] ?? null;
if ($client !== null) {
    $availability = app(ToolRegistry::class)->get('data_availability');
    $result = $availability?->execute([], $client);
    $leaves = [];
    $payload = $result['data'] ?? [];
    array_walk_recursive($payload, static function ($v, $k) use (&$leaves): void {
        if (is_string($k)) {
            $leaves[] = $k;
        }
    });
    $report['client_data_availability_keys'] = array_values(array_unique($leaves));
}

if ($asJson) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
} else {
    foreach ($report as $key => $value) {
        echo $key, ': ', json_encode($value, JSON_UNESCAPED_UNICODE), "\n";
    }
}
