<?php

/**
 * Рендер страниц «Рабочее место» и «Аналитика» от имени администратора QA и проверка всех их ссылок.
 *
 * Запуск (из корня, в окружении QA): UI_DIR=<папка> php artisan tinker --execute "$(cat eval/ui_render.php)"
 * Демо-записи журнала создаются в транзакции и откатываются: ни в QA-базе, ни в рабочей ничего не остаётся.
 */

use App\Models\QueryLog;
use App\Services\Evaluation\UserDirectory;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$dir = getenv('UI_DIR');
$admin = (new UserDirectory)->all()['admin'];
$get = function (string $uri) use ($admin): array {
    Auth::forgetGuards();
    Auth::guard('web')->setUser($admin);
    $response = app(Kernel::class)->handle(Request::create($uri, 'GET'));

    return [$response->getStatusCode(), (string) $response->getContent(), (string) $response->headers->get('Location')];
};

DB::beginTransaction();
try {
    $sources = ['llm', 'llm', 'cache', 'cache', 'policy', 'clarification', 'llm'];
    $questions = ['Продажи по магазинам за ноябрь', 'Остатки бытовой химии', 'Средний чек за неделю', 'Сравнение выручки по отделам', 'Как сформировать отчёт по продажам за месяц?'];
    $i = 0;
    foreach (range(0, 29) as $daysAgo) {
        foreach (range(1, 2 + ($daysAgo % 5) * 2) as $n) {
            $i++;
            $log = new QueryLog(['user_id' => $admin->id, 'response' => 'демо', 'query' => $questions[$i % count($questions)], 'source' => $sources[$i % count($sources)], 'execution_time_ms' => 900 + ($i * 137) % 2400]);
            $log->created_at = now()->subDays($daysAgo)->setTime(9 + ($n % 9), ($n * 7) % 60);
            $log->save();
        }
    }

    $pages = ['dashboard' => '/dashboard', 'analytics' => '/analytics', 'analytics14' => '/analytics?days=14', 'analytics30' => '/analytics?days=30'];
    $links = [];

    foreach ($pages as $name => $uri) {
        [$status, $html] = $get($uri);
        file_put_contents("$dir/$name.html", $html);
        echo str_pad($name, 12), " $status ", strlen($html), "\n";

        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        foreach ($document->getElementsByTagName('a') as $anchor) {
            $href = trim($anchor->getAttribute('href'));

            if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:') || str_starts_with($href, 'javascript:')) {
                continue;
            }

            $path = parse_url($href, PHP_URL_PATH).(($q = parse_url($href, PHP_URL_QUERY)) ? '?'.$q : '');
            $host = parse_url($href, PHP_URL_HOST);

            if ($host !== null && ! in_array($host, ['localhost', '127.0.0.1'], true)) {
                continue;
            }

            $links[$path][] = $name;
        }
    }

    $bad = 0;
    ksort($links);

    foreach ($links as $path => $from) {
        [$status, , $location] = $get($path);
        $ok = $status < 400;
        $bad += $ok ? 0 : 1;
        echo ($ok ? 'OK   ' : 'FAIL ').$status.' '.$path.($location !== '' ? ' -> '.$location : '').'  (с '.implode(', ', array_unique($from)).")\n";
    }

    echo "LINKS ".count($links)." BAD $bad\n";
} finally {
    DB::rollBack();
}
