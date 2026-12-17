<?php

declare(strict_types=1);

use App\Console\Commands\WarehouseCoverage;
use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\CategoryScopeViolationException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Evaluation\HoldoutStore;
use Illuminate\Support\Facades\Artisan;

it('flags new unreviewed columns and missing sources without granting access', function (): void {
    $columns = [
        ['table' => 'sales', 'name' => 'date', 'type' => 'Date'],
        ['table' => 'sales', 'name' => 'unknown', 'type' => 'Float64'],
        ['table' => 'unclassified', 'name' => 'amount', 'type' => 'Float64'],
        ['table' => 'dataset_5', 'name' => 'paid', 'type' => 'String'],
    ];
    $result = WarehouseCoverage::compare($columns, ['sales' => ['date', 'sku'], 'stock' => ['sku']]);
    expect($result['visible'])->toBe(1)
        ->and($result['unmapped'])->toBe(['sales.unknown', 'unclassified.amount'])
        ->and($result['missing_tables'])->toBe(['stock'])
        ->and($result['missing_fields'])->toBe(['sales.sku'])
        ->and($result['separate'])->toBe(['dataset_5.paid'])
        ->and(app(AnalyticsSchema::class)->hasTable('unclassified'))->toBeFalse();
});

it('keeps the frozen questions disjoint across whole dialogues and all five roles', function (): void {
    $path = storage_path('app/qa/warehouse/split.json');
    if (! is_file($path)) {
        $this->markTestSkipped('Run audit:warehouse freeze against QA first.');
    }
    expect(hash_file('sha256', $path))->toBe(trim(file_get_contents($path.'.sha256')));
    $sets = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $questions = [];
    foreach ($sets as $name => $rows) {
        $roles = array_unique(array_column($rows, 'role'));
        expect($roles)->toHaveCount(5);
        foreach ($rows as $row) {
            foreach ($row['turns'] as $turn) {
                $questions[$name][] = hash('sha256', HoldoutStore::normalize($turn['question']));
            }
        }
    }
    expect(array_intersect($questions['dev'], $questions['holdout']))->toBe([])
        ->and(count($questions['holdout']) / array_sum(array_map('count', $questions)))->toBeGreaterThanOrEqual(0.3)
        ->and(array_count_values(array_column($sets['dev'], 'class'))['known'])->toBe(7);
});

it('compiles scope on both delivery endpoints and refuses unsliceable registers', function (): void {
    $compiler = app(QueryCompiler::class);
    StoreScope::run(['Example'], function () use ($compiler): void {
        $where = $compiler->compileWhere('delivery_cost', null, []);
        expect($where)->toContain('warehouse IN', 'source_warehouse IN', ' AND ');
        expect(fn () => $compiler->compileWhere('discount_card_sales', null, []))->toThrow(CategoryScopeViolationException::class);
    });
    CategoryScope::run(['C'], function () use ($compiler): void {
        expect(fn () => $compiler->compileWhere('card_payments', null, []))->toThrow(CategoryScopeViolationException::class);
    });
});

it('describes reviewed sources and preserves distinct card and movement meanings', function (): void {
    $schema = app(AnalyticsSchema::class);
    foreach (['card_payments', 'discount_card_sales', 'customer_settlements', 'supplier_orders', 'supplier_items', 'delivery_cost', 'pending_surplus_shortage'] as $name) {
        expect($schema->measures($name))->not->toBeEmpty();
    }
    expect($schema->measureExpression('supplier_orders', 'incoming_quantity'))->toContain('Приход')
        ->and($schema->measureExpression('supplier_orders', 'outgoing_quantity'))->toContain('Расход')
        ->and($schema->hasMeasure('discount_card_sales', 'cards'))->toBeFalse();
});

it('registers the optional QA matrix and driver budget switches', function (): void {
    $commands = Artisan::all();
    expect($commands['audit:coverage']->getDefinition()->hasOption('roles'))->toBeTrue()
        ->and($commands['audit:warehouse']->getDefinition()->hasOption('max-calls'))->toBeTrue()
        ->and($commands['audit:warehouse']->getDefinition()->hasOption('transitions'))->toBeTrue()
        ->and($commands['audit:warehouse']->getDefinition()->hasOption('columns'))->toBeTrue()
        ->and($commands['audit:warehouse']->getDefinition()->hasOption('replacements'))->toBeTrue();
});

it('detects schema drift in type, archive columns and new identifier-only tables', function (): void {
    $rows = [
        ['table' => 'sales', 'name' => 'revenue', 'type' => 'Nullable(Decimal(14, 2))'],
        ['table' => 'sales', 'name' => 'date', 'type' => 'DateTime64(3)'],
        ['table' => 'sales_prev', 'name' => 'new_price', 'type' => 'Float64'],
        ['table' => 'new_source', 'name' => 'ref_key', 'type' => 'String'],
        ['table' => 'stores', 'name' => 'new_group', 'type' => 'String'],
    ];
    expect(WarehouseCoverage::compare($rows, ['sales' => ['revenue', 'date']])['unmapped'])
        ->toBe(['sales_prev.new_price', 'new_source.ref_key', 'stores.new_group'])
        ->and(WarehouseCoverage::typeMismatches($rows, new AnalyticsSchema))
        ->toBe(['sales.date' => ['expected' => 'date', 'actual' => 'DateTime64(3)']]);
});

it('matches every time on a selected shift day', function (string $column): void {
    $filter = new AnalyticsFilter($column, 'eq', ['2026-11-01']);
    expect(app(QueryCompiler::class)->compileWhere('cash_shifts', null, [$filter]))
        ->toContain("toDate({$column}) = '2026-11-01'");
})->with(['opened_at', 'closed_at']);

it('checks each month grouping key and the sign and presence of every amount', function (): void {
    $expected = [['week_start' => '2025-04-07', 'branch' => 'Б', 'revenue' => 0, 'margin' => -11, 'average_check' => 9.234]];
    $row = ['d_week' => '2025-04-07', 'd_warehouse' => 'Б', 'm_revenue' => 0, 'm_margin' => -11, 'm_average_check' => 9.23];
    expect(WarehouseCoverage::compareGroups($expected, [$row]))->toBe(['rows' => 1, 'values' => 3, 'mismatches' => 0]);
    foreach (['d_week' => '2025-04-08', 'd_warehouse' => 'Д', 'm_revenue' => null, 'm_margin' => 11, 'm_average_check' => 9.24] as $key => $wrong) {
        expect(WarehouseCoverage::compareGroups($expected, [[$key => $wrong] + $row])['mismatches'])->toBe(1);
    }
    expect(WarehouseCoverage::compareGroups($expected, [$row, $row])['mismatches'])->toBe(1);
});
