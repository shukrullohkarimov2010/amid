<?php

declare(strict_types=1);

use App\DTO\Analytics\PivotSpec;
use App\DTO\ToolCall;
use App\Services\Agent\QueryMeaningGuard;
use App\Services\Agent\UnappliedConditionGuard;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;

it('rejects changed conditions even when the returned number is identical', function (): void {
    $guard = new QueryMeaningGuard;
    $schema = new AnalyticsSchema;
    $compiler = new QueryCompiler($schema);
    $periods = new PeriodResolver;
    $metrics = ['выручка' => 'revenue', 'маржа' => 'margin', 'себестоимость' => 'cost', 'средний чек' => 'average_check', 'количество чеков' => 'orders_count'];
    $months = ['февраль' => '02', 'май' => '05', 'август' => '08', 'декабрь' => '12'];
    $dimensions = ['магазинам' => 'warehouse', 'товарам' => 'product_name', 'дням' => 'day', 'неделям' => 'week'];
    $changes = 0;
    foreach ($metrics as $metric => $measure) {
        foreach ($months as $month => $number) {
            $start = "2024-$number-01";
            $end = date('Y-m-t', strtotime($start));
            foreach ($dimensions as $name => $dimension) {
                foreach (['по возрастанию' => 'asc', 'по убыванию' => 'desc'] as $order => $direction) {
                    $category = 'Крупы и мука';
                    $question = "$metric категории «{$category}» по $name за $month 2024, $order";
                    $args = ['table' => 'sales', 'measures' => [$measure], 'dimensions' => [$dimension],
                        'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => $category]],
                        'period_start' => $start, 'period_end' => $end, 'order_by' => $measure, 'order_direction' => $direction, 'limit' => 7];
                    $sql = $compiler->compile(PivotSpec::fromArray($args, $schema, $periods));
                    expect($sql)->toContain($start, $end, $category, 'm_'.$measure, 'd_'.$dimension, strtoupper($direction));
                    $data = ['table' => 'sales', 'measures' => [$measure], 'dimensions' => [$dimension],
                        'period' => ['start' => $start, 'end' => $end], 'truncated' => true, 'rows' => [[$measure => 125.0]]];
                    $call = static fn (array $a, array $d): ToolCall => new ToolCall('1', 'run_pivot_query', $a, ['success' => true, 'data' => $d]);
                    $this->assertNull($guard->clarification($question, [$call($args, $data)]), $question);
                    $variants = [
                        [$args, ['measures' => [$measure === 'revenue' ? 'margin' : 'revenue']] + $data],
                        [$args, ['dimensions' => []] + $data],
                        [$args, ['period' => ['start' => '2023-03-01', 'end' => '2023-03-31']] + $data],
                        [['filters' => []] + $args, $data],
                        [['filters' => [['column' => 'category', 'operator' => 'ne', 'value' => $category]]] + $args, $data],
                        [['filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Сладости']]] + $args, $data],
                        [['order_direction' => $direction === 'asc' ? 'desc' : 'asc'] + $args, $data],
                    ];
                    foreach ($variants as $index => [$arguments, $result]) {
                        $text = $guard->clarification($question, [$call($arguments, $result)]);
                        $this->assertNotNull($text, $question.' #'.$index);
                        $this->assertTrue((new UnappliedConditionGuard)->isRefusal($text));
                        $this->assertStringNotContainsString('125', $text);
                        $changes++;
                    }
                }
            }
        }
    }
    expect($changes)->toBe(1120);
});

it('does not confuse branches with similar names or reverse exclusions', function (): void {
    $guard = new QueryMeaningGuard;
    $question = 'Выручка кроме магазина «Филиал 4»';
    $call = static fn (string $name, string $op): ToolCall => new ToolCall('1', 'run_pivot_query', [
        'filters' => [['column' => 'warehouse', 'operator' => $op, 'value' => $name]],
    ], ['success' => true, 'data' => ['table' => 'sales', 'measures' => ['revenue'], 'rows' => [['revenue' => 200]]]]);
    expect($guard->clarification($question, [$call('Филиал 4', 'ne')]))->toBeNull()
        ->and($guard->clarification($question, [$call('Филиал 40', 'ne')]))->not->toBeNull()
        ->and($guard->clarification($question, [$call('Филиал 4', 'eq')]))->not->toBeNull();
});

it('keeps explicit boundaries and source independent from a matching numeric total', function (): void {
    $guard = new QueryMeaningGuard;
    $data = ['table' => 'sales', 'measures' => ['revenue'], 'rows' => [['revenue' => 10]],
        'period' => ['start' => '2024-07-05', 'end' => '2024-07-08']];
    $call = static fn (array $overrides = []): ToolCall => new ToolCall('1', 'run_pivot_query', [], ['success' => true, 'data' => $overrides + $data]);
    $question = 'Выручка с 2024-07-01 по 2024-07-08';
    expect($guard->clarification($question, [$call()]))->not->toBeNull()
        ->and($guard->clarification($question, [$call(['requested_period' => ['start' => '2024-07-01', 'end' => '2024-07-08']])]))->toBeNull()
        ->and($guard->clarification('выручка за июль 2024', [$call(['table' => 'receipts'])]))->not->toBeNull()
        ->and($guard->clarification('выручка по всем категориям кроме «Пельмени»', [$call()]))->not->toBeNull();
});

it('requires every dimension of a joint breakdown in one result', function (): void {
    $guard = new QueryMeaningGuard;
    $call = static fn (array $dims): ToolCall => new ToolCall('1', 'run_pivot_query', [], ['success' => true, 'data' => [
        'table' => 'sales', 'measures' => ['margin'], 'dimensions' => $dims, 'rows' => [['margin' => 5]],
    ]]);
    foreach (['по категориям и по месяцам', 'по категориям и месяцам', 'по месяцам, категориям'] as $phrase) {
        $question = 'Маржа '.$phrase;
        expect($guard->clarification($question, [$call(['month']), $call(['category'])]))->not->toBeNull()
            ->and($guard->clarification($question, [$call(['month', 'category'])]))->toBeNull();
    }
});
