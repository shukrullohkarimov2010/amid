<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\CategoryScope;
use App\Services\Dashboards\DashboardVersioner;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\ToolRegistry;
use Database\Factories\DashboardVersionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Виджеты дашборда пересчитываются при открытии по ПРАВАМ СМОТРЯЩЕГО, а не владельца.
 *
 * Если смотрящему часть данных недоступна, карточка показывает честный отказ или урезанный результат с пометкой, а не данные
 * владельца. Сбой источника — «проверить не удалось»: ни нулей, ни «ок».
 */
final class DashboardsViewerRightsTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    /** @var list<array<string, mixed>> */
    private const ALL_ROWS = [
        ['category' => 'Молочка', 'revenue' => 1000.0],
        ['category' => 'Книга', 'revenue' => 300.0],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(self::byCategoryAccordingToScope(...));
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * Ответчик, который ведёт себя как настоящий инструмент: отдаёт только категории области и сообщает об этом.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>|null  $categories
     * @return array<string, mixed>
     */
    private static function byCategoryAccordingToScope(array $arguments, ?array $categories): array
    {
        if ($categories === []) {
            return ScriptedPivotTool::failure('no_categories', 'За пользователем не закреплено ни одной категории, поэтому данные ему не доступны. Это не отсутствие продаж.');
        }

        $rows = $categories === null
            ? self::ALL_ROWS
            : array_values(array_filter(self::ALL_ROWS, static fn (array $row): bool => in_array($row['category'], $categories, true)));

        return ScriptedPivotTool::byCategory($rows, $categories === null ? [] : ['category_scope' => $categories]);
    }

    private function dashboardOf(User $owner): Dashboard
    {
        $versioner = $this->app->make(DashboardVersioner::class);
        $dashboard = $versioner->create($owner, 'Сводка');
        $versioner->addWidget($dashboard, DashboardVersionFactory::widget('Выручка по категориям'), $owner);

        return $dashboard->refresh();
    }

    private function open(User $viewer, Dashboard $dashboard, int $index = 0, ?int $version = null): TestResponse
    {
        return $this->actingAs($viewer)->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => $index, 'version' => $version]));
    }

    private function shareWith(Dashboard $dashboard, User $viewer): void
    {
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey()]);
    }

    public function test_the_same_dashboard_is_recalculated_for_each_viewer_under_his_own_rights(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('category-manager', 'Книга');
        $dashboard = $this->dashboardOf($owner);
        $this->shareWith($dashboard, $viewer);

        $ownerCard = $this->open($owner, $dashboard)->assertOk()->json();
        $viewerCard = $this->open($viewer, $dashboard)->assertOk()->json();

        $this->assertSame('ok', $ownerCard['status']);
        $this->assertSame([['Молочка', '1 000,00'], ['Книга', '300,00']], $this->tableRows($ownerCard), 'Владелец видит всё.');
        $this->assertFalse($ownerCard['scope_limited']);

        $this->assertSame('ok', $viewerCard['status']);
        $this->assertSame([['Книга', '300,00']], $this->tableRows($viewerCard), 'Смотрящий видит только свою категорию.');
        $this->assertStringNotContainsString('Молочка', json_encode($viewerCard, JSON_UNESCAPED_UNICODE), 'Данные владельца не доходят до смотрящего ни в таблице, ни в диаграмме.');
        $this->assertTrue($viewerCard['scope_limited']);
        $this->assertStringContainsString('Данные ограничены вашей областью доступа (категории: Книга)', implode(' ', $viewerCard['notes']));

        $this->assertSame([$owner->getKey(), $viewer->getKey()], array_column($this->tool->calls, 'user_id'), 'Каждый расчёт — под своим пользователем.');
        $this->assertSame([null, ['Книга']], array_column($this->tool->calls, 'categories'), 'Область смотрящего поставлена на расчёт, область владельца — нет.');
    }

    public function test_a_viewer_without_pinned_categories_gets_a_refusal_not_the_owners_data(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('category-manager');
        $dashboard = $this->dashboardOf($owner);
        $this->shareWith($dashboard, $viewer);

        $card = $this->open($viewer, $dashboard)->assertOk()->json();

        $this->assertSame('forbidden', $card['status']);
        $this->assertSame('Данные вам не открыты', $card['status_label']);
        $this->assertStringContainsString('Это не отсутствие продаж', $card['message']);
        $this->assertSame([], $card['widgets']);
        $this->assertNull($card['table']);
        $this->assertStringNotContainsString('Молочка', json_encode($card, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_role_without_analytics_gets_a_refusal_and_the_tool_is_not_called(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('client');
        $dashboard = $this->dashboardOf($owner);
        $this->shareWith($dashboard, $viewer);

        $card = $this->open($viewer, $dashboard)->assertOk()->json();

        $this->assertSame('forbidden', $card['status']);
        $this->assertStringContainsString('Это не значит, что продаж нет', $card['message']);
        $this->assertSame([], $this->tool->calls, 'Закрытая роль до инструмента не доходит.');
        $this->assertNull($card['table']);
        $this->assertSame([], $card['widgets']);
    }

    public function test_a_source_outage_is_unverified_and_never_zero_or_ok(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        foreach ([
            'исключение источника' => static fn (): array => ScriptedPivotTool::outage(),
            'отказ источника' => static fn (): array => ScriptedPivotTool::failure('data_source_unavailable', 'Витрина недоступна.'),
            'таймаут' => static fn (): array => ScriptedPivotTool::failure('data_source_timeout'),
            'лимит' => static fn (): array => ScriptedPivotTool::failure('data_source_limit'),
            'сбой инструмента' => static fn (): array => ScriptedPivotTool::failure('tool_failed'),
            'неожиданное исключение' => static fn (): array => throw new \RuntimeException('Что-то сломалось'),
        ] as $case => $responder) {
            $this->useTool($responder);

            $card = $this->open($owner, $dashboard)->assertOk()->json();

            $this->assertSame('unverified', $card['status'], $case);
            $this->assertSame('Проверить не удалось', $card['status_label'], $case);
            $this->assertStringContainsString('Это не значит, что данных нет', $card['message'], $case);
            $this->assertSame([], $card['widgets'], $case);
            $this->assertNull($card['table'], $case);
            $this->assertStringNotContainsString('Что-то сломалось', json_encode($card, JSON_UNESCAPED_UNICODE), 'Текст внутренней ошибки пользователю не показывается.');
        }
    }

    public function test_an_empty_result_is_named_empty_and_not_shown_as_zero(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([]));

        $card = $this->open($owner, $dashboard)->assertOk()->json();

        $this->assertSame('empty', $card['status']);
        $this->assertStringContainsString('не ноль продаж', $card['message']);
        $this->assertNull($card['table']);
        $this->assertSame([], $card['widgets']);
    }

    public function test_a_period_beyond_the_loaded_data_is_not_replaced_by_another_window(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $this->useTool(static fn (): array => [
            'success' => true,
            'data' => [
                'table' => 'sales',
                'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => 'TJS', 'additive' => true]],
                'dimensions' => ['category'],
                'no_data_for_period' => true,
                'requested_period' => 'последние 7 дней',
                'data_last_available_date' => '2026-12-04',
                'latest_loaded_period' => ['label' => 'последний загруженный месяц', 'rows' => [['category' => 'Чужой период', 'revenue' => 777.0]]],
            ],
        ]);

        $card = $this->open($owner, $dashboard)->assertOk()->json();

        $this->assertSame('empty', $card['status']);
        $this->assertStringContainsString('выгрузка доведена до 04.12.2026', $card['message']);
        $this->assertNull($card['table']);
        $this->assertStringNotContainsString('Чужой период', json_encode($card, JSON_UNESCAPED_UNICODE), 'Число за другое окно под видом этого не показывается.');
    }

    public function test_a_filter_value_that_is_no_longer_in_the_data_is_reported_not_computed(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $this->useTool(static fn (): array => ['success' => true, 'data' => ['filter_value_not_found' => true, 'rows' => []]]);

        $card = $this->open($owner, $dashboard)->assertOk()->json();

        $this->assertSame('invalid', $card['status']);
        $this->assertStringContainsString('Расчёт не выполнялся', $card['message']);
    }

    public function test_stale_data_and_a_shifted_window_are_marked_on_the_card(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory(null, [
            'data_lag_days' => 5,
            'data_last_available_date' => '2026-12-13',
            'period' => ['start' => '2026-12-07', 'end' => '2026-12-13', 'label' => 'последние 7 дней по загруженным данным', 'days' => 7, 'shifted' => true],
        ]));

        $card = $this->open($owner, $dashboard)->assertOk()->json();

        $this->assertSame('ok', $card['status']);
        $this->assertTrue($card['stale']);
        $this->assertSame('2026-12-13', $card['data_last_date']);
        $this->assertStringContainsString('Витрина отстаёт: последние данные за 13.12.2026', implode(' ', $card['notes']));
        $this->assertStringContainsString('Окно периода сдвинуто', implode(' ', $card['notes']));
    }

    public function test_a_good_card_has_a_chart_a_table_and_the_how_it_was_obtained_line(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $card = $this->open($owner, $dashboard)->assertOk()->json();

        $this->assertSame('ok', $card['status']);
        $this->assertCount(1, $card['widgets'], 'На карточке один главный виджет, а не вся панель чата.');
        $this->assertNotEmpty($card['widgets'][0]['labels'] ?? null);
        $this->assertSame(['Категория', 'Выручка'], array_column($card['table']['columns'], 'label'));
        $this->assertSame(['Итого', '1 300,00'], $card['table']['footer']);
        $this->assertStringStartsWith('Как получено: сводный запрос к витрине', $card['method']);
        $this->assertStringContainsString('под вашими правами доступа', $card['method']);
        $this->assertSame('последние 7 дней', $card['period']);
    }

    public function test_the_table_view_has_no_chart_widgets(): void
    {
        $owner = $this->userWithRole('admin');
        $versioner = $this->app->make(DashboardVersioner::class);
        $dashboard = $versioner->create($owner, 'Таблица');
        $versioner->save($dashboard, [['chart_type' => 'table'] + DashboardVersionFactory::widget('Таблицей')], $owner);

        $card = $this->open($owner, $dashboard->refresh())->assertOk()->json();

        $this->assertSame('table', $card['chart_type']);
        $this->assertSame([], $card['widgets']);
        $this->assertNotNull($card['table']);
    }

    public function test_the_dashboard_page_itself_carries_no_numbers_only_the_specs(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        $this->shareWith($dashboard, $viewer);

        $this->actingAs($viewer)->get(route('dashboards.show', $dashboard))
            ->assertOk()
            ->assertSee('Выручка по категориям')
            ->assertSee('Считаю по вашим правам')
            ->assertDontSee('Молочка')
            ->assertDontSee('1 000');

        $this->assertSame([], $this->tool->calls, 'Страница сама ничего не считает: расчёт идёт отдельным запросом на каждый виджет.');
    }

    public function test_an_old_version_is_recalculated_from_its_own_composition(): void
    {
        $owner = $this->userWithRole('admin');
        $versioner = $this->app->make(DashboardVersioner::class);
        $dashboard = $this->dashboardOf($owner);   // версия 2 — один виджет
        $versioner->addWidget($dashboard, DashboardVersionFactory::widget('Второй'), $owner);   // версия 3 — два

        $this->open($owner, $dashboard, 1)->assertOk()->assertJsonPath('title', 'Второй');
        $this->open($owner, $dashboard, 1, 2)->assertNotFound();
        $this->open($owner, $dashboard, 0, 2)->assertOk()->assertJsonPath('title', 'Выручка по категориям');
        $this->open($owner, $dashboard, 7)->assertNotFound();
    }

    public function test_the_real_pivot_tool_runs_under_the_viewers_categories_and_not_the_owners(): void
    {
        $queries = [];
        $warehouse = new class($queries) extends ClickHouseService
        {
            /** @param  list<string>  $queries */
            public function __construct(public array &$queries) {}

            public function readQuery(string $query): array
            {
                CategoryScope::assertScoped($query);
                app(ReadOnlyQueryGuard::class)->assertReadOnly($query);
                $this->queries[] = $query;

                if (str_contains($query, 'min(date)')) {
                    return [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]];
                }

                if (str_contains($query, 'AS available_rows')) {
                    return [['available_rows' => 1000, 'period_rows' => 0]];
                }

                return [];
            }
        };

        $schema = new AnalyticsSchema;
        $pivot = new PivotQueryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
        $registry = new ToolRegistry;
        $registry->register($pivot);
        $this->app->instance(ToolRegistry::class, $registry);

        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('category-manager', 'Книга');
        $dashboard = $this->dashboardOf($owner);
        $this->shareWith($dashboard, $viewer);

        $this->open($owner, $dashboard)->assertOk();
        $ownerQueries = $queries;
        $queries = [];
        $this->open($viewer, $dashboard)->assertOk();
        $viewerQueries = $queries;

        $onSales = static fn (array $list): array => array_values(array_filter($list, static fn (string $q): bool => str_contains($q, 'analytics.sales') && ! str_contains($q, 'min(date)') && ! str_contains($q, 'max(updated_at)') && ! str_contains($q, 'AS day, count() AS lines')));

        $this->assertNotEmpty($onSales($viewerQueries), 'Расчёт смотрящего дошёл до витрины.');

        foreach ($onSales($viewerQueries) as $query) {
            $this->assertStringContainsString("category IN ('Книга')", $query, 'У смотрящего каждый запрос несёт его категории.');
        }

        foreach ($onSales($ownerQueries) as $query) {
            $this->assertStringNotContainsString('category IN (', $query, 'Владельца без ограничения категории не сужаются.');
        }
    }

    public function test_the_widget_card_requires_login_and_an_existing_widget(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $this->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0]))->assertUnauthorized();
        $this->open($owner, $dashboard, 5)->assertNotFound();
    }

    /**
     * @param  array<string, mixed>  $card
     * @return list<list<string>>
     */
    private function tableRows(array $card): array
    {
        return $card['table']['rows'];
    }
}
