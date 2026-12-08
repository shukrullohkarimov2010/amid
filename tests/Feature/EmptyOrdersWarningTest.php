<?php

declare(strict_types=1);

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\OrderAnalyticsTool;
use App\Services\Tools\StoreDirectoryTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Пустая таблица заказов не выдаётся за «нет данных о продажах».
 *
 * Оговорка периода для набора заказов называет заказы, для продаж — прежняя.
 * Витрина подставная: у заказов нет ни строки, у продаж — смотря по сценарию.
 */

/**
 * @param  array{first_date: string|null, last_date: string|null, rows: int}|null  $sales  границы продаж; null — продаж нет
 */
function emptyOrdersWarehouse(?array $sales): ClickHouseService
{
    Cache::flush();
    Carbon::setTestNow('2026-09-30');

    return new class($sales) extends ClickHouseService
    {
        /** @param array<string, mixed>|null $sales */
        public function __construct(private readonly ?array $sales) {}

        public function readQuery(string $query): array
        {
            if (str_contains($query, 'analytics.orders') && str_contains($query, 'first_date')) {
                return [['first_date' => '1970-01-01', 'last_date' => '1970-01-01']];
            }

            if (str_contains($query, 'min(date)')) {
                return $this->sales === null ? [['first_date' => '1970-01-01', 'last_date' => '1970-01-01', 'rows' => 0]] : [$this->sales];
            }

            if (str_contains($query, '.stores')) {
                return [[
                    'code' => 'S1', 'name' => 'Гипермаркет Москва Северный', 'city' => 'Москва', 'format' => 'Гипермаркет',
                    'area_m2' => 1000, 'opened' => '2017-04-26', 'is_distribution_center' => 0,
                ]];
            }

            return [];
        }
    };
}

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function emptyOrdersCall(ClickHouseService $warehouse, array $arguments): array
{
    $schema = new AnalyticsSchema;
    $tool = new OrderAnalyticsTool(
        $schema,
        new QueryCompiler($schema),
        new PeriodResolver,
        $warehouse,
        new DataFreshnessProbe($warehouse, $schema),
    );

    $result = $tool->execute($arguments);

    expect($result['success'])->toBeTrue((string) ($result['error'] ?? ''));

    return $result['data'];
}

test('an empty orders table is reported as orders, not as sales', function (): void {
    $warehouse = emptyOrdersWarehouse(['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]);

    $data = emptyOrdersCall($warehouse, ['action' => 'summary', 'period' => 'last_30_days']);

    expect($data['period_warning'])->toContain('заказ')
        ->toContain('таблица заказов пуста')
        ->not->toContain('продаж');
});

test('the empty orders table is not called a reliable result', function (): void {
    $warehouse = emptyOrdersWarehouse(['first_date' => '2024-09-29', 'last_date' => '2026-09-28', 'rows' => 100]);

    $summary = emptyOrdersCall($warehouse, ['action' => 'summary', 'period' => 'last_30_days']);
    $statuses = emptyOrdersCall($warehouse, ['action' => 'status_breakdown', 'period' => 'last_30_days']);

    expect($summary['conclusion'])->toContain('аблица заказов пуста')->not->toContain('достоверный')
        ->and($statuses['conclusion'])->toContain('аблица заказов пуста')->not->toContain('достоверный');
});

test('the sales warning is unchanged when sales are empty', function (): void {
    $warehouse = emptyOrdersWarehouse(null);
    $schema = new AnalyticsSchema;
    $tool = new StoreDirectoryTool(
        $schema,
        new QueryCompiler($schema),
        new PeriodResolver,
        $warehouse,
        new DataFreshnessProbe($warehouse, $schema),
    );

    $result = $tool->execute(['action' => 'performance', 'question' => 'выручка на метр']);

    expect($result['success'])->toBeTrue()
        ->and($result['data']['period_warning'])->toBe('В витрине нет данных о продажах — результат не может считаться полным.');
});
