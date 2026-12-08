<?php

/**
 * Маршрут каждого провалившегося вопроса — без модели и без витрины.
 * Проверяется ровно одно: доходит ли вопрос до нужного инструмента.
 */

require __DIR__.'/../vendor/autoload.php';

use App\Services\Agent\QueryPlanner;
use Illuminate\Contracts\Console\Kernel;

$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$planner = app(QueryPlanner::class);

/** вопрос => ожидаемый инструмент */
$expected = [
    'какие дни выбиваются из нормы' => 'detect_anomalies',
    'какие товары чаще всего идут в паре' => 'basket_analysis',
    'сколько новых клиентов за месяц' => 'customer_retention',
    'какие свойства товаров есть в данных' => 'analyze_product_attributes',
    'где мы теряем деньги' => 'analyze_underperformance',
    'за какой период есть данные' => 'data_availability',
    'посчитай 15% от 2 350 000' => 'calculate',
    'что делать, если товар бракованный' => 'search_knowledge_base',
    'растут ли продажи напитков' => 'analyze_trend',
    'что повлияло на выручку в прошлом месяце' => 'explain_change',
    'какие товары оборачиваются быстрее всех' => 'inventory_analytics',
    // Цена и остаток лежат в одной таблице остатков — это отбор,
    // а не карточка одного товара: «сыр» — это 178 наименований.
    'какая цена и остаток у сыра' => 'run_pivot_query',
    'сделай xyz анализ по спросу' => 'abc_xyz_analysis',
    'что докупают к молоку' => 'basket_analysis',
    'какие заказы висят необработанными' => 'order_analytics',
    'сколько заказов отменили' => 'order_analytics',
    'сколько клиентов вернулось' => 'customer_retention',
    'какие бренды продаются лучше' => 'analyze_product_attributes',
    'какой объём упаковки покупают чаще' => 'analyze_product_attributes',
    'как продаётся продукция по производителям' => 'analyze_product_attributes',
    'влияет ли жирность на продажи молока' => 'analyze_product_attributes',
    'какие товары недобирают выручку' => 'analyze_underperformance',
    'какие категории проседают против среднего' => 'analyze_underperformance',
    // Времени суток у продажи в витрине нет вовсе — ответ даёт
    // разметка пробелов в данных, а не инструмент.
    'как менялось количество чеков по неделям' => 'analyze_trend',
    'покажи карточку виски виноградник' => 'product_profile',
];

$bad = 0;

foreach ($expected as $question => $tool) {
    $plan = $planner->plan($question);
    $actual = $plan->tool ?? '—';
    $ok = $actual === $tool;
    $bad += $ok ? 0 : 1;

    printf(
        "%s %-44s %-28s %s\n",
        $ok ? '  ' : 'НЕ',
        mb_substr($question, 0, 44),
        $actual,
        $ok ? '' : "ждали: {$tool}",
    );
}

printf("\nне доходит до нужного инструмента: %d из %d\n", $bad, count($expected));
