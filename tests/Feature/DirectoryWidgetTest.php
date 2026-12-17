<?php

declare(strict_types=1);

use App\DTO\ToolCall;
use App\Services\Agent\QueryPlanner;
use App\Services\Authorization\AccessScope;
use App\Services\Charts\WidgetBuilder;
use App\Services\Tools\DataDictionaryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

it('renders all distinct values and their verified count without a preview limit', function (string $dimension): void {
    $names = array_map(static fn (int $id): string => 'Раздел '.$id, range(1, 1137));
    Http::fake(static function (Request $request) use ($names, $dimension) {
        $query = $request->body();
        expect($query)->toContain($dimension)->not->toContain('LIMIT 100');

        return str_contains($query, 'AS total')
            ? Http::response(json_encode(['total' => count($names)], JSON_THROW_ON_ERROR))
            : Http::response(implode("\n", array_map(static fn (string $value): string => json_encode(['value' => $value, 'product_count' => 7], JSON_THROW_ON_ERROR), $names)));
    });
    $arguments = ['list_values_of' => $dimension];
    $result = app(DataDictionaryTool::class)->execute($arguments);
    $widgets = (new WidgetBuilder)->build([new ToolCall('1', 'describe_data', $arguments, $result)]);
    expect($result['success'])->toBeTrue()
        ->and($result['data']['truncated'])->toBeFalse()
        ->and($widgets[0]['value'])->toBe(count($names))
        ->and($widgets[1]['directory'])->toBeTrue()
        ->and($widgets[1]['rows'][0]['product_count'])->toBe(7)
        ->and($widgets[1]['drill']['kind'] ?? null)->toBe($dimension === 'category' ? 'category-products' : null)
        ->and(array_column($widgets[1]['rows'], $dimension))->toBe($names);
})->with(['category', 'warehouse']);

it('limits both count and list to the same categories and stores', function (): void {
    Http::fake(static function (Request $request) {
        $sql = $request->body();
        AccessScope::assertScoped($sql);
        expect($sql)->toContain("'Чай'", "'Север'");

        return Http::response(json_encode(str_contains($sql, 'AS total') ? ['total' => 1] : ['value' => 'Чай'], JSON_THROW_ON_ERROR));
    });
    $tool = app(DataDictionaryTool::class);
    AccessScope::run(new AccessScope(['Чай'], ['Север']), function () use ($tool): void {
        $result = $tool->execute(['list_values_of' => 'category', 'table' => 'sales']);
        expect($result['data']['values'])->toBe(['Чай'])
            ->and($tool->execute([])['success'])->toBeFalse();
    });
    AccessScope::run(new AccessScope([], null), function () use ($tool): void {
        expect($tool->execute(['list_values_of' => 'category'])['success'])->toBeFalse();
    });
    Http::assertSentCount(2);
});

it('distinguishes a directory from a metric or a time filter', function (): void {
    Http::fake(['*' => Http::response('')]);
    $planner = app(QueryPlanner::class);
    foreach (['выведи все товарные категории', 'все категории таблицей', 'дай полный перечень категорий', 'список товарных групп', 'покажи все категории'] as $question) {
        $plan = $planner->planAll($question)[0];
        expect($plan->tool)->toBe('describe_data')->and($plan->arguments['list_values_of'])->toBe('category');
    }
    expect($planner->planAll('покажи все категории по выручке за ноябрь')[0]->tool)->toBe('run_pivot_query');
});

it('pages charts beyond the initial ranking and keeps the category selection on each page', function (): void {
    $rows = array_map(static fn (int $n): array => ['category' => 'Раздел '.$n, 'revenue' => 500 - $n], range(1, 100));
    $call = new ToolCall('chart', 'run_pivot_query', [
        'measures' => ['revenue'], 'dimensions' => ['category'], 'order_by' => 'revenue', 'limit' => 100,
        'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Центр']],
    ], ['success' => true, 'data' => [
        'table' => 'sales', 'dimensions' => ['category'], 'rows' => $rows, 'row_count' => 100, 'rows_in_selection' => 415,
        'truncated' => true, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'days' => 30, 'label' => 'Ноябрь'],
    ]]);
    $chart = collect((new WidgetBuilder)->build([$call]))->firstWhere('type', 'hbar');
    expect($chart['chart_pages']['size'])->toBe(30)
        ->and($chart['chart_pages']['total'])->toBe(415)
        ->and($chart['drill']['source'])->toBe('sales');
    $payload = json_decode(Crypt::decryptString($chart['drill']['selection']), true, flags: JSON_THROW_ON_ERROR);
    expect($payload['filters'])->toBe($call->arguments['filters']);
});

it('separates general, sold and stocked categories without dropping the requested month', function (): void {
    Http::fake(['*' => Http::response('')]);
    $planner = app(QueryPlanner::class);
    $all = $planner->planAll('Список всех товарных категорий')[0];
    $stocked = $planner->planAll('Выведи категории в остатках')[0];
    $sold = $planner->planAll('Покажи все категории с продажами за февраль 2024')[0];
    expect($all->arguments['table'])->toBe('nomenclature')
        ->and($stocked->arguments['table'])->toBe('stock')
        ->and($sold->arguments['table'])->toBe('sales')
        ->and($sold->arguments['period_end'])->toBe('2024-02-29');
});
