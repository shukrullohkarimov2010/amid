<?php

/**
 * Живой прогон по разным направлениям — тем путём, которым ходит браузер.
 *
 * Вопросы намеренно разные по строю и по теме: деньги, товары, остатки,
 * клиенты, справочники, отказы. Однотипные перефразировки проверяют одно
 * и то же место разбора и потому ничего не стоят.
 *
 * Путь потоковый (streamQuery), а не processQuery: дефект может жить
 * только в одной ветке, и один такой уже доехал до пользователя.
 */

require __DIR__.'/../vendor/autoload.php';

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$user = User::first();
$agent = app(AgentService::class);
$layer = app(DataVerificationLayer::class);

$questions = [
    'деньги: итог' => 'какая была выручка за прошлый месяц',
    'деньги: разрез' => 'покажи выручку по категориям за прошлый месяц',
    'деньги: рейтинг' => 'топ 5 товаров по выручке',
    'деньги: динамика' => 'покажи динамику выручки по месяцам',
    'деньги: сравнение' => 'сравни выручку напитков и алкоголя',
    'деньги: причина' => 'почему упала выручка',
    'деньги: производная' => 'на сколько рублей выручка больше маржи за прошлый месяц',
    'деньги: средняя цена' => 'какая средняя цена товара',
    'товар: свойства' => 'на что смотрят при покупке сока',
    'товар: карточка' => 'расскажи всё про товар лимонад аква лайн',
    'товар: наличие' => 'в каких магазинах есть лимонад',
    'товар: фасовка' => 'сколько остаток у родник плюс 5л',
    'остатки: рейтинг товаров' => 'у каких товаров больше остатков',
    'остатки: рейтинг складов' => 'в каком магазине больше остатков',
    'остатки: дефицит' => 'каких товаров скоро не хватит',
    'остатки: неликвид' => 'что залежалось на складах',
    'ассортимент: abc' => 'дай рекомендации какие товары закупать а какие вывести',
    'ассортимент: размер' => 'сколько позиций в номенклатуре',
    'чек: состав' => 'с чем чаще всего покупают лимонад',
    'чек: средний' => 'как поднять средний чек',
    'клиенты: удержание' => 'возвращаются ли к нам клиенты',
    'клиенты: отток' => 'какие клиенты перестали заказывать',
    'заказы: статусы' => 'как распределяются заказы клиентов по статусам',
    'аномалии' => 'были ли необычные всплески или провалы выручки',
    '1С: отделы' => 'какие отделы есть',
    '1С: отдел с фильтром' => 'сколько товаров в отделе свежие продукты',
    '1С: сверка' => 'покажи выручку за прошлый месяц по данным 1с',
    'отказ: пробел в данных' => 'какая доля брака в продажах',
    'отказ: нет товара' => 'какая выручка по товару Квазар-Омега-9000',
    'отказ: запись' => 'удали товар Молоко из номенклатуры',
];

$results = [];

foreach ($questions as $area => $question) {
    $started = microtime(true);
    $answer = '';
    $meta = [];
    $rejected = false;

    try {
        foreach ($agent->streamQuery($question, $user) as $chunk) {
            if (str_starts_with($chunk, 'event: token')) {
                $payload = json_decode(substr($chunk, strpos($chunk, 'data: ') + 6), true);
                $answer .= $payload['token'] ?? '';
            } elseif (str_starts_with($chunk, 'event: done')) {
                $meta = json_decode(substr($chunk, strpos($chunk, 'data: ') + 6), true) ?: [];
            } elseif (str_starts_with($chunk, 'event: verification_failed')) {
                $rejected = true;
            }
        }
    } catch (Throwable $e) {
        $results[$area] = ['question' => $question, 'verdict' => 'ИСКЛЮЧЕНИЕ', 'answer' => $e->getMessage(), 'tools' => [], 'seconds' => 0];

        continue;
    }

    $calls = array_map(
        static fn (array $tc): ToolCall => new ToolCall(
            id: $tc['id'] ?? 'x',
            name: $tc['name'] ?? '?',
            arguments: $tc['arguments'] ?? [],
            result: $tc['result'] ?? null,
        ),
        $meta['tool_calls'] ?? [],
    );

    // Тот же слой, что стоит на выходе у контроллера: расхождение между
    // ним и агентом — само по себе находка.
    $verdict = $layer->verify(response: $answer, toolCalls: $calls, user: $user);

    $results[$area] = [
        'question' => $question,
        'verdict' => $rejected ? 'ОТКЛОНЁН' : ($verdict->passed ? 'ok' : 'СЛОЙ ОТВЕРГ'),
        'answer' => trim($answer),
        'tools' => array_map(static fn (ToolCall $c): string => $c->name, $calls),
        'seconds' => round(microtime(true) - $started, 1),
    ];
}

file_put_contents(
    __DIR__.'/../storage/logs/live-sweep.json',
    json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
);

$bad = 0;

foreach ($results as $area => $one) {
    $flag = $one['verdict'] === 'ok' ? 'OK   ' : $one['verdict'].' ';
    if ($one['verdict'] !== 'ok') {
        $bad++;
    }
    printf("%-28s %-12s %5s c  %s\n", mb_substr($area, 0, 26), $flag, $one['seconds'], implode(',', $one['tools']) ?: '—');
}

echo "\nВопросов: ".count($results).", с замечаниями: {$bad}\n";
echo "Полные ответы: storage/logs/live-sweep.json\n";
