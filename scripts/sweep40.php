<?php

/**
 * Сорок вопросов по всем направлениям — потоковым путём, тем же, каким
 * ходит браузер. Ответы складываются в storage/logs/sweep40.json для
 * последующей сверки чисел с витриной.
 */
require __DIR__.'/../vendor/autoload.php';
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
use App\Models\User;
use App\Services\Agent\AgentService;

$agent = app(AgentService::class);
$user = User::first();

$questions = [
    'деньги' => ['какая выручка за прошлый месяц', 'сколько маржи заработали за 90 дней', 'какая рентабельность по магазину', 'какая наценка на молоко', 'во сколько нам обходится товар за месяц'],
    'разрезы' => ['выручка по категориям за прошлый месяц', 'топ 10 товаров по количеству', 'какой магазин заработал больше всех', 'выручка по дням недели', 'в каком отделе больше всего выручка'],
    'причины' => ['почему упала выручка', 'за счёт чего вырос средний чек', 'что тянет маржу вниз', 'какая категория просела сильнее всех', 'есть ли аномалии в продажах'],
    'цены' => ['сколько стоит молоко', 'что подорожало за последний месяц', 'что подешевело', 'какой самый дорогой товар', 'какая средняя цена в напитках'],
    'остатки' => ['что не хватает на складах', 'какие товары залежались', 'сколько молока на складе', 'топ 3 склада по остаткам', 'каких товаров скоро не хватит'],
    'ассортимент' => ['сколько всего товаров в каталоге', 'какие товары в группе A', 'сколько категорий', 'есть ли в наличии кока-кола', 'в каком отделе лежит хлеб'],
    'чеки' => ['какой средний чек', 'что покупают вместе с хлебом', 'сколько чеков было вчера', 'сколько раз покупали молоко', 'какие клиенты перестали покупать'],
    'периоды' => ['сколько выручка за этот месяц', 'какая выручка на этой неделе', 'сравни июль и август по выручке', 'какая динамика выручки по месяцам', 'что было вчера по продажам'],
];

$out = [];
$n = 0;

foreach ($questions as $topic => $list) {
    foreach ($list as $q) {
        $n++;
        $text = '';
        $tools = [];
        $started = microtime(true);

        try {
            foreach ($agent->streamQuery($q, $user) as $chunk) {
                if (preg_match('/event: token\ndata: (.*)/', $chunk, $m)) {
                    $payload = json_decode($m[1], true);
                    $text .= $payload['token'] ?? '';
                }

                // Поток заменяет показанный текст целиком, когда проверка
                // его исправила. Читая одни токены, измеритель показывал
                // ровно то, чего пользователь как раз НЕ видит: таблицы
                // с английскими заголовками «выжили» в отчёте прогона,
                // хотя на экране они уже приходили переведёнными.
                if (preg_match('/event: replace\ndata: (.*)/', $chunk, $m)) {
                    $payload = json_decode($m[1], true);
                    $text = $payload['replace'] ?? $text;
                }

                if (preg_match('/event: verification_failed\ndata: (.*)/', $chunk, $m)) {
                    $payload = json_decode($m[1], true);
                    $text = 'ОТКАЗ ПРОВЕРКИ: '.($payload['error'] ?? '');
                }
                if (preg_match('/event: done\ndata: (.*)/', $chunk, $m)) {
                    $payload = json_decode($m[1], true);
                    foreach ($payload['tool_calls'] ?? [] as $c) {
                        $tools[] = $c['name'] ?? '?';
                    }
                }
            }
        } catch (Throwable $e) {
            $text = 'ИСКЛЮЧЕНИЕ: '.$e->getMessage();
        }

        $seconds = round(microtime(true) - $started);
        $out[] = ['n' => $n, 'topic' => $topic, 'question' => $q, 'answer' => $text, 'tools' => $tools, 'seconds' => $seconds];

        printf("%2d [%-11s] %-42s %2dc %s\n  %s\n", $n, $topic, mb_substr($q, 0, 42), $seconds,
            implode(',', $tools) ?: '—', mb_substr(str_replace("\n", ' ', $text), 0, 160));
    }
}

file_put_contents(__DIR__.'/../storage/logs/sweep40.json', json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "\nГотово: 40 вопросов. Полные ответы — storage/logs/sweep40.json\n";
