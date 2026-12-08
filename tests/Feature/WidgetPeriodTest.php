<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ToolInterface;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Charts\WidgetBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Период на панели виджетов: виден, ограничен данными витрины и выбирается пользователем.
 *
 * Пользователь вправе знать, за какие даты числа на экране, и вправе их менять. Выбранные даты не пересказываются
 * словами, а подставляются в вызов каждого инструмента с периодом: виджеты и текст ответа считаются за один отрезок.
 */
class WidgetPeriodTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<int, ToolCall> */
    private function salesCall(?array $period): array
    {
        $data = ['rows' => [
            ['warehouse' => 'Магазин А', 'revenue' => 100.0],
            ['warehouse' => 'Магазин Б', 'revenue' => 50.0],
            ['warehouse' => 'Магазин В', 'revenue' => 25.0],
        ], 'data_last_available_date' => '2026-12-03'];

        if ($period !== null) {
            $data['period'] = $period;
        }

        return [new ToolCall(id: '1', name: 'run_pivot_query', arguments: [], result: ['success' => true, 'data' => $data])];
    }

    /** Границы витрины кладутся в кэш пробы: сама проба — финальный класс, и подменять её нечем. */
    private function probe(?string $first, ?string $last): void
    {
        Cache::put('analytics:data-freshness', [
            'sales_first_date' => $first,
            'sales_last_date' => $last,
            'sales_rows' => 1,
            'stock_updated_at' => null,
            'stock_balance_date' => null,
            'lag_days' => 0,
            'checked_at' => now()->toIso8601String(),
            'available' => $first !== null,
        ], 60);
    }

    public function test_every_widget_carries_the_period_the_numbers_are_for(): void
    {
        $this->probe('2026-11-04', '2026-12-03');

        $widgets = (new WidgetBuilder)->build($this->salesCall(['start' => '2026-11-01', 'end' => '2026-11-30', 'label' => 'ноябрь 2026']));

        $this->assertNotEmpty($widgets);

        foreach ($widgets as $widget) {
            $this->assertSame([
                'start' => '2026-11-01',
                'end' => '2026-11-30',
                'label' => 'ноябрь 2026',
                'data_first' => '2026-11-04',
                'data_last' => '2026-12-03',
            ], $widget['period']);
        }
    }

    /** Ответ одним числом несёт период ответа: панель не остаётся с периодом прошлого вопроса. */
    public function test_a_single_number_answer_carries_its_own_period(): void
    {
        $this->probe('2026-01-01', '2026-12-03');

        $widgets = (new WidgetBuilder)->build([new ToolCall(id: '1', name: 'run_pivot_query', arguments: ['measures' => ['orders_count']], result: [
            'success' => true,
            'data' => [
                'rows' => [['orders_count' => 7977]],
                'measures' => ['orders_count' => ['unit' => 'шт', 'label' => 'Количество чеков', 'additive' => false]],
                'dimensions' => [],
                'row_count' => 1,
                'period' => ['start' => '2026-10-01', 'end' => '2026-10-31', 'label' => 'с 2026-10-01 по 2026-10-31'],
            ],
        ])]);

        $this->assertCount(1, $widgets);
        $this->assertSame('kpi', $widgets[0]['type']);
        $this->assertSame('2026-10-01', $widgets[0]['period']['start']);
        $this->assertSame('2026-10-31', $widgets[0]['period']['end']);
    }

    public function test_a_result_without_a_period_gets_no_invented_one(): void
    {
        $this->probe('2026-11-04', '2026-12-03');

        foreach ((new WidgetBuilder)->build($this->salesCall(null)) as $widget) {
            $this->assertArrayNotHasKey('period', $widget);
        }
    }

    public function test_a_broken_period_is_not_shown(): void
    {
        $this->probe('2026-11-04', '2026-12-03');

        foreach ((new WidgetBuilder)->build($this->salesCall(['start' => 'вчера', 'end' => '2026-11-30'])) as $widget) {
            $this->assertArrayNotHasKey('period', $widget);
        }
    }

    public function test_the_period_survives_a_silent_warehouse(): void
    {
        // Витрина не ответила: границ нет.
        $this->probe(null, null);

        $widgets = (new WidgetBuilder)->build($this->salesCall(['start' => '2026-11-01', 'end' => '2026-11-30', 'label' => null]));

        $this->assertSame('2026-11-01', $widgets[0]['period']['start']);
        $this->assertSame('2026-12-03', $widgets[0]['period']['data_last'], 'Последний день данных берётся из самого результата инструмента.');
        $this->assertNull($widgets[0]['period']['data_first']);
    }

    /** @return array<string, array{mixed}> */
    public static function badOverrides(): array
    {
        return [
            'не массив' => ['2026-11-01'],
            'нет конца' => [['start' => '2026-11-01']],
            'не дата' => [['start' => 'вчера', 'end' => '2026-11-30']],
            'несуществующий день' => [['start' => '2026-02-30', 'end' => '2026-03-05']],
            'начало позже конца' => [['start' => '2026-11-30', 'end' => '2026-11-01']],
            'другой формат' => [['start' => '01.11.2026', 'end' => '30.11.2026']],
        ];
    }

    #[DataProvider('badOverrides')]
    public function test_a_broken_override_is_ignored(mixed $override): void
    {
        $this->assertNull($this->overrideFrom(['period_override' => $override]));
    }

    public function test_two_real_dates_make_an_override(): void
    {
        $this->assertSame(
            ['start' => '2026-11-05', 'end' => '2026-11-12'],
            $this->overrideFrom(['period_override' => ['start' => '2026-11-05', 'end' => '2026-11-12']]),
        );
        $this->assertSame(
            ['start' => '2026-11-05', 'end' => '2026-11-05'],
            $this->overrideFrom(['period_override' => ['start' => '2026-11-05', 'end' => '2026-11-05']]),
            'Один день — это тоже период.',
        );
    }

    public function test_the_chosen_dates_replace_the_period_of_a_tool_that_has_one(): void
    {
        $arguments = $this->withOverride(
            ['measure' => 'revenue', 'period' => 'last_90_days', 'period_start' => '2026-09-01', 'period_end' => '2026-09-30'],
            $this->tool(['period', 'period_start', 'period_end', 'measure']),
            ['start' => '2026-11-05', 'end' => '2026-11-12'],
        );

        $this->assertSame(['measure' => 'revenue', 'period_start' => '2026-11-05', 'period_end' => '2026-11-12'], $arguments);
    }

    /** В журнале вызовов должны стоять те даты, за которые посчитано, а не те, что назвала модель. */
    public function test_the_call_record_carries_the_chosen_dates(): void
    {
        $service = app(AgentService::class);
        $service->registerTool($this->tool(['period', 'period_start', 'period_end']));
        (new \ReflectionProperty(AgentService::class, 'periodOverride'))->setValue($service, ['start' => '2026-11-05', 'end' => '2026-11-12']);

        $call = new ToolCall(id: 'c1', name: 'fake', arguments: ['period' => 'last_90_days']);
        $recorded = (new ReflectionMethod(AgentService::class, 'callWithChosenPeriod'))->invoke($service, $call);

        $this->assertSame('c1', $recorded->id);
        $this->assertSame(['period_start' => '2026-11-05', 'period_end' => '2026-11-12'], $recorded->arguments);

        (new \ReflectionProperty(AgentService::class, 'periodOverride'))->setValue($service, null);
        $this->assertSame($call, (new ReflectionMethod(AgentService::class, 'callWithChosenPeriod'))->invoke($service, $call));
    }

    public function test_a_tool_without_a_period_is_left_alone(): void
    {
        $arguments = ['limit' => 5];

        $this->assertSame($arguments, $this->withOverride($arguments, $this->tool(['limit']), ['start' => '2026-11-05', 'end' => '2026-11-12']));
    }

    public function test_without_a_chosen_period_nothing_changes(): void
    {
        $arguments = ['period' => 'last_30_days'];

        $this->assertSame($arguments, $this->withOverride($arguments, $this->tool(['period', 'period_start', 'period_end']), null));
    }

    public function test_the_endpoint_refuses_a_period_that_is_not_a_date_range(): void
    {
        $user = User::factory()->create();

        foreach ([
            ['start' => '2026-11-30', 'end' => '2026-11-01'],
            ['start' => 'вчера', 'end' => '2026-11-30'],
            ['start' => '2026-11-01'],
        ] as $override) {
            $response = $this->actingAs($user, 'sanctum')
                ->postJson('/api/v1/chat/ask', ['query' => 'выручка', 'options' => ['period_override' => $override]])
                ->assertStatus(422);

            $fields = array_keys((array) $response->json('details'));

            $this->assertNotEmpty(
                array_filter($fields, static fn (string $field): bool => str_starts_with($field, 'options.period_override')),
                'Отказ называет поле периода: '.json_encode($override, JSON_UNESCAPED_UNICODE),
            );
        }
    }

    /** @param array<string, mixed> $options */
    private function overrideFrom(array $options): ?array
    {
        $method = new ReflectionMethod(AgentService::class, 'periodOverrideFrom');

        return $method->invoke(app(AgentService::class), $options);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string}|null  $override
     * @return array<string, mixed>
     */
    private function withOverride(array $arguments, ToolInterface $tool, ?array $override): array
    {
        $service = app(AgentService::class);
        $property = new \ReflectionProperty(AgentService::class, 'periodOverride');
        $property->setValue($service, $override);

        return (new ReflectionMethod(AgentService::class, 'withPeriodOverride'))->invoke($service, $arguments, $tool);
    }

    /** @param list<string> $properties */
    private function tool(array $properties): ToolInterface
    {
        return new class($properties) implements ToolInterface
        {
            /** @param list<string> $properties */
            public function __construct(private readonly array $properties) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'fake',
                    description: 'тестовый инструмент',
                    inputSchema: ['type' => 'object', 'properties' => array_fill_keys($this->properties, ['type' => 'string'])],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return [];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }

            public function isReadOnly(): bool
            {
                return true;
            }
        };
    }
}
