<?php

declare(strict_types=1);

use App\DTO\Agent\QueryPlan;
use App\DTO\Analytics\PivotSpec;
use App\Services\Agent\ClarificationBuilder;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;

beforeEach(function (): void {
    $assortment = new FakeAssortment;
    $this->planner = new QueryPlanner(
        new IntentClassifier, new SubjectResolver($assortment), new AnalyticsSchema, new PeriodResolver,
        new FakeDepartments, warehouses: new WarehouseResolver($assortment, new FakeStores),
        martIsTheSource: static fn (): bool => true,
    );
});

it('keeps metric and period words out of product filters', function (string $question, string $measure): void {
    $plans = $this->planner->planAll($question);
    expect($plans)->toHaveCount(1);
    expect($plans[0]->arguments['filters'] ?? [])->toBe([])
        ->and($plans[0]->arguments['measures'])->toContain($measure);
})->with([
    ['How many receipts were there in November?', 'orders_count'],
    ['сколько checks за сентябрь', 'orders_count'],
    ['к-во чеков за декабрь', 'orders_count'],
    ['Даромад барои моҳи сентябр чӣ қадар аст?', 'revenue'],
    ['общий объём продаж за месяц октябрь', 'revenue'],
]);

it('retains both edges of a calendar month for a weekly breakdown', function (): void {
    $args = $this->planner->planAll('покажи выручку и средний чек по неделям за октябрь 2026')[0]->arguments;
    expect($args['dimensions'])->toBe(['week'])
        ->and($args['period_start'])->toBe('2026-10-01')
        ->and($args['period_end'])->toBe('2026-10-31');
});

it('keeps a single ranking for a requested extreme', function (string $question, string $direction): void {
    $plans = $this->planner->planAll($question);
    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['order_direction'])->toBe($direction)
        ->and($plans[0]->arguments['limit'])->toBe(3);
})->with([
    ['3 магазина с наименьшей выручкой за октябрь', 'asc'],
    ['3 магазина с самым высоким средним чеком за ноябрь', 'desc'],
]);

it('attaches a secondary measure to the same ranked result', function (): void {
    $plans = $this->planner->planAll('в каком магазине наибольшая выручка за октябрь и сколько там чеков?');
    expect($plans)->toHaveCount(1)
        ->and($plans[0]->arguments['measures'])->toBe(['revenue', 'orders_count'])
        ->and($plans[0]->arguments['dimensions'])->toBe(['warehouse'])
        ->and($plans[0]->arguments['limit'])->toBe(1);
});

it('selects the denominator before calculating shares and daily means', function (): void {
    $share = $this->planner->planAll('какую долю в выручке за сентябрь занимает категория «Молочные продукты»?')[0]->arguments;
    $daily = $this->planner->planAll('выручка в среднем за день за октябрь')[0]->arguments;
    expect($share['share_of_whole'])->toBeTrue()
        ->and($share['filters'][0]['value'])->toBe('Молочные продукты')
        ->and($daily['measures'])->toBe(['revenue', 'days_count'])
        ->and($daily['daily_mean'])->toBeTrue();
});

it('distinguishes excluding rows from finding shops without category sales', function (): void {
    $excluded = $this->planner->planAll('выручка за ноябрь по всем категориям кроме «Бакалея»')[0]->arguments;
    $missing = $this->planner->planAll('какие магазины не продавали товары категории «Бакалея» за сентябрь')[0]->arguments;
    expect($excluded['filters'][0]['operator'])->toBe('ne')
        ->and($missing['filters'][0]['operator'])->toBe('eq')
        ->and($missing['missing_sales'])->toBeTrue();
});

it('does not drop other filters to calculate a network share', function (): void {
    $plans = $this->planner->planAll('какую долю в выручке магазина Амид-3 за ноябрь занимает категория «Бакалея»?');
    expect(array_filter($plans, static fn (QueryPlan $plan): bool => ($plan->arguments['share_of_whole'] ?? false)
        && count($plan->arguments['filters'] ?? []) === 1))->toBe([]);
});

it('respects explicit sales page sizes without relabelling a subset as complete', function (): void {
    $rank = $this->planner->planAll('топ 75 товаров по выручке за август')[0]->arguments;
    $page = $this->planner->planAll('маржа по всем категориям за ноябрь')[0]->arguments;
    expect($rank['limit'])->toBe(75)
        ->and($rank['list_page'])->toBeTrue()
        ->and($page['list_page'])->toBeTrue()
        ->and($this->planner->isBareRequest('покажи рейтинг'))->toBeTrue()
        ->and($this->planner->isBareRequest('покажи рейтинг магазинов по чекам'))->toBeFalse();
});

it('preserves a daily threshold instead of returning the scalar average', function (): void {
    $args = $this->planner->planAll('Сколько дней в октябре 2026 выручка была выше среднедневной?')[0]->arguments;
    expect($args['dimensions'])->toBe(['date'])
        ->and($args['materiality'][0]['above_average'])->toBeTrue()
        ->and($args)->not->toHaveKey('daily_mean');
});

it('distinguishes implicit and named sales periods', function (): void {
    $implicit = $this->planner->planAll('как дела с продажами')[0]->arguments;
    $explicit = $this->planner->planAll('выручка за прошлый месяц')[0]->arguments;
    expect($implicit['assumed_period'] ?? false)->toBeTrue()
        ->and($explicit['assumed_period'] ?? false)->toBeFalse();
});

it('preserves one altered dimension, period or metric from the question through SQL', function (): void {
    $schema = new AnalyticsSchema;
    $compiler = new QueryCompiler($schema);
    $periods = new PeriodResolver;
    $errors = [];
    foreach (['выручка' => 'revenue', 'маржа' => 'margin', 'количество чеков' => 'orders_count', 'себестоимость' => 'cost'] as $word => $measure) {
        foreach (['февраль' => '02', 'июнь' => '06', 'август' => '08'] as $month => $number) {
            foreach (['магазинам' => 'warehouse', 'категориям' => 'category', 'товарам' => 'product_name'] as $label => $dimension) {
                $question = "$word по $label за $month 2024";
                $plans = $this->planner->planAll($question);
                $args = $plans[0]->arguments ?? [];
                if (count($plans) !== 1 || $plans[0]->tool !== 'run_pivot_query' || ($args['measures'][0] ?? null) !== $measure
                    || ($args['dimensions'] ?? []) !== [$dimension] || ! empty($args['filters'])) {
                    $errors[] = $question.' '.json_encode($args, JSON_UNESCAPED_UNICODE);

                    continue;
                }
                $sql = $compiler->compile(PivotSpec::fromArray($args, $schema, $periods));
                $start = "2024-$number-01";
                expect($sql)->toContain('m_'.$measure, 'd_'.$dimension, $start, date('Y-m-t', strtotime($start)));
            }
        }
    }
    $this->assertSame([], $errors);
});

it('asks for the missing metric and retains the recognized grouping', function (string $group): void {
    $builder = new ClarificationBuilder($this->planner, new FakeAssortment);
    $choice = $builder->forMisunderstood("по {$group} за июль 2025");
    expect($choice['question'])->toContain('показатель', $group, '2025');
    foreach ($choice['options'] as $option) {
        expect($option)->toContain($group, '2025');
    }
})->with(['магазинам', 'категориям', 'товарам']);

it('retains all named sales metrics on a time axis', function (string $text, array $metrics): void {
    foreach (['по дням' => 'day', 'по неделям' => 'week', 'по месяцам' => 'month'] as $phrase => $grain) {
        $plans = $this->planner->planAll("$text $phrase за октябрь 2026");
        expect($plans)->toHaveCount(1)->and($plans[0]->tool)->toBe('run_pivot_query');
        $args = $plans[0]->arguments;
        expect($args['measures'])->toBe($metrics)->and($args['dimensions'])->toBe([$grain]);
        $sql = (new QueryCompiler(new AnalyticsSchema))->compile(PivotSpec::fromArray($args, new AnalyticsSchema, new PeriodResolver));
        expect($sql)->toContain('2026-10-01', '2026-10-31', 'GROUP BY', 'ORDER BY d_'.$grain.' ASC');
        foreach ($metrics as $metric) {
            expect($sql)->toContain('m_'.$metric);
        }
    }
})->with([
    ['Себестоимость и число чеков', ['cost', 'orders_count']],
    ['Выручка, маржа и средний чек', ['revenue', 'margin', 'average_check']],
    ['Средний чек и количество чеков', ['average_check', 'orders_count']],
    ['Маржа и выручка', ['margin', 'revenue']],
]);

it('keeps joint breakdowns in one SQL without inventing a product', function (string $phrase, array $dimensions): void {
    $plans = $this->planner->planAll("Маржа $phrase за октябрь 2026");
    expect($plans)->toHaveCount(1)->and($plans[0]->tool)->toBe('run_pivot_query');
    $args = $plans[0]->arguments;
    expect($args['dimensions'])->toBe($dimensions)->and($args['filters'] ?? [])->toBe([]);
    $sql = (new QueryCompiler(new AnalyticsSchema))->compile(PivotSpec::fromArray($args, new AnalyticsSchema, new PeriodResolver));
    foreach ($dimensions as $dimension) {
        expect($sql)->toContain('d_'.$dimension);
    }
})->with([
    ['по неделям и магазинам', ['week', 'warehouse']],
    ['по торговым точкам и категориям', ['warehouse', 'category']],
    ['по категориям и месяцам', ['category', 'month']],
    ['в разрезе торговых точек', ['warehouse']],
    ['по каждой торговой точке', ['warehouse']],
    ['по магазинам, категориям и дням', ['warehouse', 'category', 'day']],
]);

it('keeps a monetary verb monetary when counting would change the ranking', function (): void {
    foreach (['филиалам', 'магазинам', 'категориям'] as $dimension) {
        $args = $this->planner->planAll("Сколько выручили за март 2025 по $dimension?")[0]->arguments;
        expect($args['measures'][0])->toBe('revenue')->and($args['order_by'])->toBe('revenue');
    }
});

it('projects exactly the coordinated metrics through one filtered period in any order', function (): void {
    $fields = ['выручка' => 'revenue', 'количество чеков' => 'orders_count', 'маржа' => 'margin',
        'средний чек' => 'average_check', 'себестоимость' => 'cost', 'маржинальность' => 'margin_percent'];
    foreach (range(2, count($fields)) as $size) {
        foreach ([$fields, array_reverse($fields)] as $order) {
            $selection = array_slice($order, 0, $size);
            $names = array_keys($selection);
            $last = array_pop($names);
            foreach (['' => [], 'по категориям' => ['category'], 'по неделям' => ['week']] as $phrase => $axes) {
                $plans = $this->planner->planAll(implode(', ', $names)." и $last $phrase с 2024-02-01 по 2024-02-29");
                expect($plans)->toHaveCount(1)->and($plans[0]->tool)->toBe('run_pivot_query');
                $args = $plans[0]->arguments;
                expect($args['measures'])->toBe(array_values($selection))->and($args['dimensions'])->toBe($axes);
                $sql = (new QueryCompiler(new AnalyticsSchema))->compile(PivotSpec::fromArray($args, new AnalyticsSchema, new PeriodResolver));
                expect($sql)->toContain('2024-02-01', '2024-02-29');
                if ($axes === []) {
                    expect($sql)->not->toContain('GROUP BY');
                }
                foreach ($selection as $field) {
                    expect($sql)->toContain('m_'.$field);
                }
            }
        }
    }
});

it('keeps the selected store when measures and the time axis are changed together', function (): void {
    $store = 'Экспресс Москва Парковый';
    foreach (['выручка и маржа', 'количество чеков и себестоимость', 'средний чек и оборот'] as $metrics) {
        foreach (['' => [], 'по месяцам' => ['month']] as $phrase => $dimensions) {
            $text = "$metrics $phrase в магазине «{$store}» за июль 2025";
            $resolver = new WarehouseResolver(new FakeAssortment, new FakeStores);
            expect($resolver->namedIn($text))->toBe([$store])->and($resolver->namedByPlace($text)['names'])->toBe([]);
            $plans = $this->planner->planAll($text);
            expect($plans)->toHaveCount(1)->and($plans[0]->tool)->toBe('run_pivot_query');
            $args = $plans[0]->arguments;
            expect($args['filters'][0]['column'])->toBe('warehouse')
                ->and($args['filters'][0]['value'])->toBe($store)
                ->and($args['dimensions'])->toBe($dimensions);
            $sql = (new QueryCompiler(new AnalyticsSchema))->compile(PivotSpec::fromArray($args, new AnalyticsSchema, new PeriodResolver));
            expect($sql)->toContain($store, '2025-07-01', '2025-07-31');
        }
    }
});
