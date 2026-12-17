<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\CatalogMatcher;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolver;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryMeaningGuard;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Tools\FilterValueResolver;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;

beforeEach(function (): void {
    $assortment = new FakeAssortment;
    $this->planner = new QueryPlanner(new IntentClassifier, new SubjectResolver($assortment), new AnalyticsSchema,
        new PeriodResolver, new FakeDepartments, warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true);
});

it('resolves full category phrases without depending on order or accidental substrings', function (): void {
    $names = ['Молоко сгущенное', 'Печенье овсяное', 'Печенье сахарное', 'Молоко 2', 'Молоко 12'];
    foreach ([$names, array_reverse($names)] as $labels) {
        expect(CatalogMatcher::match('Сахарного печенья', $labels)['names'])->toBe(['Печенье сахарное'])
            ->and(CatalogMatcher::match('печене овсяное', $labels)['names'])->toBe(['Печенье овсяное'])
            ->and(CatalogMatcher::match('печенье', $labels)['type'])->toBe('ambiguous')
            ->and(CatalogMatcher::match('Молоко 3', $labels)['type'])->toBe('missing');
    }
    expect(CatalogMatcher::match('Кофе', ['Зелёный чай'])['names'])->toBe([])
        ->and(CatalogMatcher::match('Сыр', ['Сыр', 'Сырный соус'])['names'])->toBe(['Сыр']);
});

it('limits semantic families to observed categories and distinguishes packaging', function (): void {
    $names = ['Чистящие порошки', 'Какао порошок', 'Зубной порошок', 'Стиральный порошок', 'Капсулы для кофе', 'Пятновыводители'];
    $result = CatalogMatcher::match('химии', $names);
    expect($result['type'])->toBe('family')
        ->and($result['names'])->toBe(['Чистящие порошки', 'Стиральный порошок', 'Пятновыводители'])
        ->and(CatalogMatcher::spellingVariant('Сахра белый 10 кг', 'Сахар белый 10 кг'))->toBeTrue()
        ->and(CatalogMatcher::spellingVariant('Молоко 1 л', 'Молоко 2 л'))->toBeFalse();
});

it('preserves period and catalog scope for generated permutations of measures and objects', function (): void {
    foreach (['отдела «Новая группа»', 'категории «Сухие смеси»', 'товара «Пример продукта АБВ»'] as $selection) {
        foreach (['выручка' => 'revenue', 'маржа' => 'margin', 'себестоимость' => 'cost'] as $label => $metric) {
            foreach (['за февраль 2024' => '2024-02-29', 'за июнь 2025' => '2025-06-30'] as $window => $end) {
                $plans = $this->planner->planAll("$label $selection $window", allowProductLookup: true);
                expect($plans)->toHaveCount(1);
                $args = $plans[0]->arguments;
                expect($args['catalog_request']['name'])->not->toBeEmpty()
                    ->and($args['period_end'])->toBe($end)->and($args['measures'][0])->toBe($metric);
            }
        }
    }
});

it('keeps product comparisons in a single filtered period', function (): void {
    foreach (['лидеры и отстающие товары', 'какие товары лучше и хуже продаются', 'самые ходовые и медленные товары'] as $phrase) {
        $plans = $this->planner->planAll("$phrase по выручке в отделе канцелярии за февраль 2024");
        expect($plans)->toHaveCount(1);
        $args = $plans[0]->arguments;
        expect($args['catalog_request']['name'])->toBe('канцелярии')
            ->and($args['order_by'])->toBe('revenue')->and($args['dimensions'])->toBe(['sku'])
            ->and($args['product_ranking']['both'])->toBeTrue()->and($args['period_end'])->toBe('2024-02-29');
    }
});

it('does not issue an unfiltered aggregate after an ambiguous selection', function (): void {
    Http::fake(static function (Request $request) {
        $rows = str_contains($request->body(), 'DISTINCT category AS value') ? [['value' => 'Йогурт питьевой'], ['value' => 'Йогурт густой']] : [];

        return Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows)));
    });
    $data = app(PivotQueryTool::class)->execute(['measures' => ['revenue'],
        'catalog_request' => ['kind' => 'category', 'name' => 'йогурт'], 'period' => 'last_month']);
    expect($data['success'])->toBeTrue($data['error'] ?? '');
    $data = $data['data'];
    expect($data['status'])->toBe('needs_clarification')
        ->and($data['conclusion'])->toContain('Йогурт питьевой', 'Йогурт густой');
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->body(), 'sum(revenue)'));
});

it('does not allow the caption to imply a selection that the aggregate lost', function (): void {
    $guard = new QueryMeaningGuard;
    $question = 'Выручка в отделе товаров для сада за май';
    $plain = new QueryPlan('run_pivot_query', ['measures' => ['revenue']], 'stage', 'test');
    $filtered = new QueryPlan('run_pivot_query', ['measures' => ['revenue'], 'filters' => [
        ['column' => 'category', 'operator' => 'eq', 'value' => 'Сад'],
    ]], 'stage', 'test');
    expect($guard->missingSelection($question, [$plain]))->toContain('отбор')
        ->and($guard->missingSelection($question, [$filtered]))->toBeNull();
});

it('keeps quoted internal punctuation, explicit dates, ties and numeric package identities', function (): void {
    $request = CatalogMatcher::request('Выручка товара «Кофе "Восток" 250 г» за май');
    expect($request['name'])->toBe('кофе "восток" 250 г')
        ->and(CatalogMatcher::match('Ботинки', ['Ботинки.', 'Ботинки'])['names'])->toBe(['Ботинки'])
        ->and(CatalogMatcher::match('Молоку', ['Молоко', 'Молока'])['type'])->toBe('ambiguous');
});

it('carries catalog scope into other compatible tables and preserves rejection of negation', function (): void {
    $args = $this->planner->planAll('Списания категории «Книжные новинки» за январь 2025')[0]->arguments;
    expect($args['table'])->toBe('writeoffs')->and($args['catalog_request']['name'])->toBe('книжные новинки');
    $plans = $this->planner->planAll('Выручка по всем категориям кроме категории «Книжные новинки» за май');
    foreach ($plans as $plan) {
        expect($plan->arguments)->not->toHaveKey('catalog_request');
    }
});

it('changes the named selection without dropping the period, store or role boundary', function (): void {
    $resolver = new FollowUpResolver($this->planner);
    $store = ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Гипермаркет Север'];
    $plan = new QueryPlan('run_pivot_query', [
        'table' => 'sales', 'measures' => ['margin'], 'period_start' => '2025-11-01', 'period_end' => '2025-11-30',
        'catalog_request' => ['kind' => 'category', 'name' => 'Бакалея'],
        'filters' => [$store, ['column' => 'category', 'operator' => 'eq', 'value' => 'Бакалея']],
    ], 'stage', 'test');
    $frame = DialogueFrame::fromPlan($plan, 'Маржа категории', scopeHash: 'first');
    foreach (['А в отделе напитков?' => 'напитков', 'Теперь категория «Разные крупы»' => 'разные крупы'] as $text => $name) {
        $changed = $resolver->resolve($text, $frame, 'first')->plans[0]->arguments;
        expect($changed['catalog_request']['name'])->toBe($name)
            ->and($changed['period_start'])->toBe('2025-11-01')
            ->and($changed['filters'])->toBe([$store])
            ->and($changed['measures'])->toBe(['margin'])
            ->and($resolver->resolve($text, $frame, 'different')->plans)->toBeEmpty();
    }
});

it('keeps categories beyond the generic filter dictionary limit', function (): void {
    Http::fake(static function (Request $request) {
        expect($request->body())->toContain('DISTINCT category AS value')->not->toContain('LIMIT 5001');
        $rows = array_map(static fn (int $id): string => json_encode(['value' => 'Group '.$id], JSON_THROW_ON_ERROR), range(1, 5002));

        return Http::response(implode("\n", $rows));
    });
    $categories = app(FilterValueResolver::class)->categoriesFor('sales', true);
    expect($categories)->toHaveCount(5002)->toContain('Group 5002');
});

it('qualifies margin rankings and withholds recommendations if costs are incomplete', function (): void {
    Http::fake(static function (Request $request) {
        $rows = match (true) {
            str_contains($request->body(), 'uncosted_revenue') => [['revenue_sum' => 200, 'uncosted_revenue' => 150, 'line_count' => 5, 'uncosted_lines' => 4]],
            str_contains($request->body(), 'AS population') => [
                ['item_name' => 'Большая коробка', 'sku' => '1', 'm_orders_count' => 4, 'm_revenue' => 150, 'm_margin' => 150, 'population' => 2, 'place' => 1, 'tied' => 1],
                ['item_name' => 'Малая коробка', 'sku' => '2', 'm_orders_count' => 1, 'm_revenue' => 50, 'm_margin' => 8, 'population' => 2, 'place' => 2, 'tied' => 1],
            ],
            default => [],
        };

        return Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR), $rows)));
    });
    $result = app(PivotQueryTool::class)->execute(['measures' => ['margin', 'orders_count', 'revenue'], 'dimensions' => ['sku'],
        'order_by' => 'margin', 'limit' => 1, 'period' => 'last_month', 'product_ranking' => ['both' => true, 'advice' => true]]);
    expect($result['success'])->toBeTrue($result['error'] ?? '');
    expect($result['data']['conclusion_is_fact'])->toBeFalse()
        ->and($result['data']['conclusion'])->toContain('Себестоимость', 'предварительный')->not->toContain('Протестируйте');
});

it('prefers an existing category without sales to a similarly named category with sales', function (): void {
    Http::fake(static function (Request $request) {
        $name = str_contains($request->body(), 'nomenclature') ? 'Зерно' : 'Зерно кукурузы';

        return Http::response(json_encode(['value' => $name], JSON_THROW_ON_ERROR));
    });
    $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue'], 'period' => 'last_month',
        'catalog_request' => ['kind' => 'category', 'name' => 'зерно']]);
    expect($result['data']['status'])->toBe('no_data')
        ->and($result['data']['conclusion'])->toContain('есть в номенклатуре')->not->toContain('кукурузы');
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->body(), 'sum(revenue)'));
});
