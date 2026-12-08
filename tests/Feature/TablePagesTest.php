<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ToolInterface;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Exceptions\DataSourceUnavailableException;
use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Charts\WidgetBuilder;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Страницы таблицы «Все показатели»: тот же запрос витрины со сдвигом, без языковой модели.
 */
final class TablePagesTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $executed = [];

    private bool $unavailable = false;

    private function user(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * Витрина из 23 товаров: выручка убывает на единицу, страница — по десять строк.
     *
     * @return list<array<string, mixed>>
     */
    private function ranking(int $from, int $count): array
    {
        $rows = [];

        for ($i = $from; $i < $from + $count && $i <= 23; $i++) {
            $rows[] = ['product_name' => 'Товар '.$i, 'revenue' => (float) (1000 - $i), 'quantity' => (float) $i];
        }

        return $rows;
    }

    private function fakePivot(): void
    {
        $test = $this;

        $registry = new ToolRegistry;
        $registry->register(new class($test) implements ToolInterface
        {
            public function __construct(private readonly TablePagesTest $test) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'run_pivot_query', description: 'тест', inputSchema: ['type' => 'object', 'properties' => []]);
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return $this->test->answer($arguments);
            }

            public function authorized(?User $user): bool
            {
                return $user !== null;
            }

            public function isReadOnly(): bool
            {
                return true;
            }
        });
        $this->app->instance(ToolRegistry::class, $registry);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function answer(array $arguments): array
    {
        $this->executed[] = $arguments;

        if ($this->unavailable) {
            throw DataSourceUnavailableException::clickHouse();
        }

        $offset = (int) ($arguments['offset'] ?? 0);
        $limit = (int) $arguments['limit'];

        return ['success' => true, 'data' => ['rows' => $this->ranking($offset + 1, $limit)]];
    }

    /** @return array<string, mixed> */
    private function firstPage(): array
    {
        $call = new ToolCall(id: 'call_1', name: 'run_pivot_query', arguments: [
            'measures' => ['revenue', 'quantity'],
            'dimensions' => ['product_name'],
            'period' => 'last_30_days',
            'limit' => 10,
            'order_by' => 'revenue',
        ], result: [
            'success' => true,
            'data' => [
                'dimensions' => ['product_name'],
                'rows' => $this->ranking(1, 10),
                'row_count' => 10,
                'rows_in_selection' => 23,
                'truncated' => true,
                'period' => ['start' => '2026-11-04', 'end' => '2026-12-03', 'label' => 'x', 'days' => 30],
            ],
        ]);

        foreach ((new WidgetBuilder)->build([$call]) as $widget) {
            if ($widget['type'] === 'heat-table') {
                return $widget;
            }
        }

        $this->fail('Таблицы показателей в панели нет.');
    }

    public function test_a_truncated_ranking_gets_its_pages_described(): void
    {
        $table = $this->firstPage();

        $this->assertSame(['size' => 10, 'total' => 23, 'page' => 1], array_diff_key($table['pagination'], ['token' => 1]));
        $this->assertCount(10, $table['rows']);

        $payload = json_decode(Crypt::decryptString($table['pagination']['token']), true);

        $this->assertSame('run_pivot_query', $payload['tool']);
        $this->assertSame('2026-11-04', $payload['arguments']['period_start']);
        $this->assertSame('2026-12-03', $payload['arguments']['period_end']);
        $this->assertArrayNotHasKey('period', $payload['arguments'], 'Именованный период к завтрашнему дню сдвинется — в ключе стоят даты.');
        $this->assertArrayNotHasKey('limit', $payload['arguments']);
    }

    public function test_a_complete_list_or_a_time_series_has_no_pages(): void
    {
        $complete = new ToolCall(id: 'c', name: 'run_pivot_query', arguments: ['measures' => ['revenue', 'quantity']], result: [
            'success' => true,
            'data' => [
                'dimensions' => ['product_name'],
                'rows' => $this->ranking(1, 10),
                'rows_in_selection' => 10,
                'truncated' => false,
                'period' => ['start' => '2026-11-04', 'end' => '2026-12-03'],
            ],
        ]);

        $table = collect((new WidgetBuilder)->build([$complete]))->firstWhere('type', 'heat-table');

        $this->assertNotNull($table);
        $this->assertArrayNotHasKey('pagination', $table);

        $days = [];

        for ($d = 1; $d <= 10; $d++) {
            $days[] = ['day' => sprintf('2026-11-%02d', $d), 'revenue' => 100.0 + $d, 'quantity' => 5.0 + $d];
        }

        $series = new ToolCall(id: 's', name: 'run_pivot_query', arguments: ['measures' => ['revenue', 'quantity'], 'dimensions' => ['day']], result: [
            'success' => true,
            'data' => [
                'dimensions' => ['day'],
                'rows' => $days,
                'rows_in_selection' => 30,
                'truncated' => true,
                'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
            ],
        ]);

        $table = collect((new WidgetBuilder)->build([$series]))->firstWhere('type', 'heat-table');

        $this->assertTrue($table === null || ! array_key_exists('pagination', $table));
    }

    public function test_the_second_page_is_the_same_query_shifted_by_one_page(): void
    {
        $this->fakePivot();
        $token = $this->firstPage()['pagination']['token'];

        $response = $this->actingAs($this->user())->postJson(route('chat.table-page'), ['token' => $token, 'page' => 2])->assertOk();

        $this->assertSame(10, $this->executed[0]['limit']);
        $this->assertSame(10, $this->executed[0]['offset']);
        $this->assertSame('2026-11-04', $this->executed[0]['period_start']);
        $this->assertSame(['revenue', 'quantity'], $this->executed[0]['measures']);

        $response->assertJsonPath('page', 2)
            ->assertJsonPath('pages', 3)
            ->assertJsonPath('total', 23)
            ->assertJsonPath('from', 11)
            ->assertJsonPath('to', 20)
            ->assertJsonPath('rows.0.product_name', 'Товар 11')
            ->assertJsonPath('rows.0.revenue', 989)
            ->assertJsonPath('rows.9.product_name', 'Товар 20');

        // Итог страницы считает сервер по её строкам: 11 + … + 20 = 155, выручка 10 × 1000 − 155 = 9845.
        $response->assertJsonPath('footer.quantity', 155)->assertJsonPath('footer.revenue', 9845);
    }

    public function test_the_last_page_is_short_and_says_so(): void
    {
        $this->fakePivot();
        $token = $this->firstPage()['pagination']['token'];

        $this->actingAs($this->user())->postJson(route('chat.table-page'), ['token' => $token, 'page' => 3])
            ->assertOk()
            ->assertJsonPath('from', 21)
            ->assertJsonPath('to', 23)
            ->assertJsonCount(3, 'rows');
    }

    public function test_a_page_outside_the_range_is_refused_without_a_query(): void
    {
        $this->fakePivot();
        $token = $this->firstPage()['pagination']['token'];
        $user = $this->user();

        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 4])
            ->assertStatus(422)->assertJsonPath('message', 'Такой страницы нет: в таблице страниц — 3.');
        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 0])->assertStatus(422);
        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 'вторая'])->assertStatus(422);
        $this->assertSame([], $this->executed);
    }

    public function test_a_forged_or_foreign_key_is_not_executed(): void
    {
        $this->fakePivot();
        $user = $this->user();

        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => 'подделка', 'page' => 2])->assertStatus(422);

        // Ключ, подписанный приложением, но для другого инструмента, тоже не годится.
        $other = Crypt::encryptString((string) json_encode(['tool' => 'delete_everything', 'arguments' => [], 'columns' => [], 'label' => 'x', 'size' => 10, 'total' => 30]));
        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $other, 'page' => 2])->assertStatus(422);

        $this->assertSame([], $this->executed);
    }

    public function test_a_guest_has_no_access(): void
    {
        $this->postJson(route('chat.table-page'), ['token' => 'x', 'page' => 2])->assertUnauthorized();
    }

    public function test_an_unavailable_source_is_reported_plainly(): void
    {
        $this->fakePivot();
        $token = $this->firstPage()['pagination']['token'];
        $this->unavailable = true;

        $this->actingAs($this->user())->postJson(route('chat.table-page'), ['token' => $token, 'page' => 2])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Источник данных временно недоступен. Повторите попытку позже.');
    }

    public function test_an_uploaded_file_is_not_paged_from_the_mart(): void
    {
        $this->fakePivot();
        $token = $this->firstPage()['pagination']['token'];
        $user = $this->user();
        UploadedDataset::factory()->create(['user_id' => $user->id, 'is_active' => true, 'expires_at' => now()->addDay()]);

        $this->actingAs($user)->postJson(route('chat.table-page'), ['token' => $token, 'page' => 2])->assertStatus(409);
        $this->assertSame([], $this->executed);
    }

    /**
     * Страницы листаются тем запросом, что дал первую, а не тем, что предложила модель: рубеж вернул в отбор
     * потерянную фасовку — значит, она должна быть и в запросе следующих страниц.
     */
    public function test_the_widgets_are_built_from_the_arguments_the_tool_really_ran_with(): void
    {
        $agent = app(AgentService::class);
        $reflection = new \ReflectionClass($agent);

        $executed = $reflection->getProperty('executedArguments');
        $executed->setValue($agent, ['call_1' => ['measures' => ['revenue'], 'filters' => [['column' => 'product_name', 'operator' => 'words_start', 'value' => ['гель', '5л']]]]]);

        $calls = [
            new ToolCall(id: 'call_1', name: 'run_pivot_query', arguments: ['measures' => ['revenue']], result: ['success' => true]),
            new ToolCall(id: 'other', name: 'run_pivot_query', arguments: ['measures' => ['quantity']], result: ['success' => true]),
        ];

        $result = $reflection->getMethod('asExecuted')->invoke($agent, $calls);

        $this->assertSame('words_start', $result[0]->arguments['filters'][0]['operator']);
        $this->assertSame(['success' => true], $result[0]->result);
        $this->assertSame(['measures' => ['quantity']], $result[1]->arguments, 'Вызов, который не выполнялся через рубеж, остаётся как был.');
    }
}
