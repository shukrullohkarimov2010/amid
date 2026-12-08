<?php

/**
 * Настоящие спецификации виджетов для проверки отрисовки — без языковой модели.
 *
 * Вопрос разбирает тот же планировщик, инструмент вызывается по живой
 * витрине, а виджеты и график строят те же WidgetBuilder и ChartSpecBuilder,
 * что и в ответе чата (AgentService::streamQuery). Модель здесь не участвует:
 * она пишет только текст, а виджеты строятся из результата инструмента.
 *
 * Результат — storage/logs/audit_widgets.json: по нему страница-стенд
 * рисует виджеты боевым JavaScript из сборки и находит те, что не рисуются.
 *
 *   php scripts/audit_widgets.php
 */

require __DIR__.'/../vendor/autoload.php';

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\QueryPlanner;
use App\Services\Charts\ChartSpecBuilder;
use App\Services\Charts\WidgetBuilder;
use App\Services\Tools\ToolRegistry;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$planner = app(QueryPlanner::class);
$registry = app(ToolRegistry::class);
$user = User::find(2);

$questions = [
    'выручка по категориям за 2025 год',
    'топ 10 товаров по выручке за июль 2026',
    'выручка по складам за июль 2026',
    'динамика выручки по месяцам за 2025 год',
    'динамика выручки по неделям в июле 2026',
    'какая выручка за июль 2026',
    'сравни выручку 2024 и 2025 годов',
    'сделай ABC анализ за 2025 год',
    'что покупают вместе с молоком',
    'были ли аномалии в продажах в 2026 году',
    'где мы недобираем выручку по сравнению с обычным уровнем',
    'что подорожало за последний месяц',
    'какие товары залежались на складах',
    'расскажи про товар MILK-00011',
    'как распределены заказы по статусам',
    'какие бренды продаются лучше',
    'какой средний чек по складам за июль 2026',
    'остатки по складам',
    'сколько клиентов вернулось после первой покупки',
    'на сколько процентов выручка июля 2026 выше июня 2026',
];

$out = [];

foreach ($questions as $question) {
    $calls = [];

    foreach ($planner->planAll($question) as $plan) {
        $tool = $registry->get($plan->tool);

        if ($tool === null) {
            continue;
        }

        try {
            $result = $tool->execute($plan->arguments, $user);
        } catch (Throwable $e) {
            $result = ['success' => false, 'error' => $e->getMessage()];
        }

        $calls[] = new ToolCall(uniqid('t_', true), $plan->tool, $plan->arguments, $result);
    }

    $widgets = (new WidgetBuilder)->build($calls);
    $chart = (new ChartSpecBuilder)->build($calls);

    $out[] = [
        'question' => $question,
        'tools' => array_map(static fn (ToolCall $c): string => $c->name, $calls),
        'success' => array_map(static fn (ToolCall $c): bool => (bool) ($c->result['success'] ?? false), $calls),
        'widgets' => $widgets,
        'chart' => $chart,
    ];

    printf(
        "%-62s %-32s widgets: %s%s\n",
        mb_substr($question, 0, 62),
        implode(',', array_map(static fn (ToolCall $c): string => $c->name, $calls)) ?: '—',
        implode(',', array_column($widgets, 'type')) ?: '—',
        $chart !== null ? ' +chart' : '',
    );
}

file_put_contents(
    __DIR__.'/../storage/logs/audit_widgets.json',
    json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
);

echo "\nСпецификации: storage/logs/audit_widgets.json\n";
