<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\Dashboards\DashboardDesign;
use App\Services\Dashboards\DashboardDesigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Дашборд по описанию: модель предлагает, код проверяет и выполняет каждый виджет.
 *
 * Берётся идея Datavue (описал словами — получил дашборд с проверкой и починкой), но состав не принимается на веру:
 * показатель из каталога, названия из данных, каждый виджет выполнен под правами автора, пустое чинится один раз,
 * остальное отбрасывается с названной причиной.
 */
final class DashboardDesignerTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(static fn (array $arguments): array => ScriptedPivotTool::byCategory());
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * @param  string|\Throwable  $answer  текст ответа модели либо сбой
     */
    private function modelSays(string|\Throwable $answer): void
    {
        $this->app->instance(LLMDriver::class, new class($answer) implements LLMDriver
        {
            public function __construct(private readonly string|\Throwable $answer) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                if ($this->answer instanceof \Throwable) {
                    throw $this->answer;
                }

                return new LLMResponse(content: $this->answer, finishReason: FinishReason::Stop);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                return [];
            }
        });
    }

    private function designer(): DashboardDesigner
    {
        return $this->app->make(DashboardDesigner::class);
    }

    private function proposal(array $widgets, string $title = 'Продажи за месяц'): string
    {
        return json_encode(['title' => $title, 'widgets' => $widgets], JSON_UNESCAPED_UNICODE);
    }

    public function test_only_widgets_that_pass_the_checks_get_into_the_dashboard_and_the_rest_are_explained(): void
    {
        $this->modelSays($this->proposal([
            ['title' => 'Выручка', 'measure' => 'sales:revenue', 'dimension' => null, 'period' => 'last_30_days', 'chart_type' => 'kpi'],
            ['title' => 'Выручка по категориям', 'measure' => 'sales:revenue', 'dimension' => 'category', 'period' => 'last_30_days', 'limit' => 10, 'chart_type' => 'doughnut'],
            ['title' => 'Выручка', 'measure' => 'sales:revenue', 'dimension' => null, 'period' => 'last_30_days', 'chart_type' => 'kpi'],
            ['title' => 'Вымышленный показатель', 'measure' => 'sales:magic', 'period' => 'last_30_days'],
            ['title' => 'По цвету', 'measure' => 'sales:revenue', 'dimension' => 'color'],
        ]));

        $design = $this->designer()->design('продажи за месяц по категориям', $this->userWithRole('admin'));

        $this->assertSame(DashboardDesign::SOURCE_MODEL, $design->source);
        $this->assertSame(['Выручка', 'Выручка по категориям'], array_column($design->widgets, 'title'), 'Дубль убран, выдуманные показатель и разрез не прошли.');
        $this->assertCount(2, $design->notes);
        $this->assertStringContainsString('Вымышленный показатель', $design->notes[0]);
        $this->assertStringContainsString('По цвету', $design->notes[1]);
        $this->assertSame('Продажи за месяц', $design->title);
    }

    public function test_the_dashboard_is_created_with_version_one_owned_by_the_author_and_stores_specs_not_numbers(): void
    {
        $this->modelSays($this->proposal([['title' => 'Выручка', 'measure' => 'sales:revenue', 'chart_type' => 'kpi']]));
        $author = $this->userWithRole('admin');

        $design = $this->designer()->design('выручка', $author);
        $dashboard = $this->designer()->create($design, $author);

        $this->assertSame($author->getKey(), $dashboard->user_id);
        $this->assertSame([1], $dashboard->versions()->pluck('number')->all());
        $stored = $dashboard->currentVersion()->first()->widgets[0];
        $this->assertSame('run_pivot_query', $stored['tool']);
        $this->assertArrayNotHasKey('rows', $stored);
        $this->assertSame(['revenue'], $stored['arguments']['measures']);
    }

    public function test_an_unusable_answer_or_a_broken_model_falls_back_to_the_standard_set(): void
    {
        $admin = $this->userWithRole('admin');

        foreach (['конечно, вот ваш дашборд!', '{"widgets": "нет"}', '{"title":"x","widgets":[]}'] as $answer) {
            $this->modelSays($answer);
            $design = $this->designer()->design('продажи по магазинам', $admin);

            $this->assertSame(DashboardDesign::SOURCE_TEMPLATE, $design->source, $answer);
            $this->assertGreaterThanOrEqual(5, count($design->widgets));
        }

        $this->modelSays(new \RuntimeException('нет связи'));
        $design = $this->designer()->design('продажи по магазинам', $admin);

        $this->assertSame(DashboardDesign::SOURCE_TEMPLATE, $design->source);
        $this->assertStringStartsWith('Дашборд: продажи по магазинам', $design->title);
    }

    public function test_the_standard_set_follows_the_request_for_stock_period_and_store(): void
    {
        $admin = $this->userWithRole('admin');
        $this->modelSays('не знаю');

        $stock = $this->designer()->design('остатки и дефицит по складам', $admin);
        $this->assertSame(['stock'], array_values(array_unique(array_column(array_column($stock->widgets, 'arguments'), 'table'))));

        $week = $this->designer()->design('продажи за прошлую неделю', $admin);
        $this->assertSame('last_week', $week->widgets[0]['arguments']['period']);

        $store = $this->designer()->design('продажи магазин 5', $admin);
        $dimensions = array_merge(...array_column(array_column($store->widgets, 'arguments'), 'dimensions'));
        $this->assertNotContains('warehouse', $dimensions, 'Магазин назван — рейтинга магазинов не нужно.');
        $this->assertSame('warehouse', $store->widgets[0]['arguments']['filters'][0]['column']);
    }

    public function test_a_trend_widget_goes_in_time_order_not_by_size(): void
    {
        $this->modelSays($this->proposal([['title' => 'Динамика', 'measure' => 'sales:revenue', 'dimension' => 'day', 'period' => 'last_30_days', 'chart_type' => 'line']]));

        $arguments = $this->designer()->design('динамика выручки', $this->userWithRole('admin'))->widgets[0]['arguments'];

        $this->assertSame('day', $arguments['order_by']);
        $this->assertSame('asc', $arguments['order_direction']);
        $this->assertSame(31, $arguments['limit']);
    }

    public function test_an_empty_widget_is_repaired_once_with_a_wider_period_and_the_note_says_so(): void
    {
        $this->useTool(static fn (array $arguments): array => ($arguments['period'] ?? null) === 'last_90_days'
            ? ScriptedPivotTool::byCategory()
            : ScriptedPivotTool::byCategory([]));
        $this->modelSays($this->proposal([['title' => 'Выручка по категориям', 'measure' => 'sales:revenue', 'dimension' => 'category', 'period' => 'last_7_days']]));

        $design = $this->designer()->design('категории за неделю', $this->userWithRole('admin'));

        $this->assertSame('last_90_days', $design->widgets[0]['arguments']['period']);
        $this->assertStringContainsString('период расширен до последних 90 дней', $design->notes[0]);
    }

    public function test_a_widget_without_data_even_for_ninety_days_is_dropped_and_a_dashboard_of_nothing_is_refused(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([]));
        $this->modelSays($this->proposal([['title' => 'Пустой', 'measure' => 'sales:revenue', 'dimension' => 'category', 'period' => 'yesterday']]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Не удалось собрать ни одного виджета');

        $this->designer()->design('что-нибудь про продажи', $this->userWithRole('admin'));
    }

    public function test_a_widget_the_tool_refuses_by_rights_is_dropped_with_the_reason_and_not_turned_into_zero(): void
    {
        $this->useTool(static fn (array $arguments): array => in_array('margin', $arguments['measures'] ?? [], true)
            ? ScriptedPivotTool::failure('category_scope', 'Эта категория вам не открыта.')
            : ScriptedPivotTool::byCategory());
        $this->modelSays($this->proposal([
            ['title' => 'Маржа', 'measure' => 'sales:margin', 'dimension' => 'category'],
            ['title' => 'Выручка', 'measure' => 'sales:revenue', 'dimension' => 'category'],
        ]));

        $design = $this->designer()->design('маржа и выручка', $this->userWithRole('admin'));

        $this->assertSame(['Выручка'], array_column($design->widgets, 'title'));
        $this->assertStringContainsString('«Маржа» не вошёл', $design->notes[0]);
    }

    public function test_the_widgets_are_executed_under_the_rights_of_the_author(): void
    {
        $this->modelSays($this->proposal([['title' => 'Выручка', 'measure' => 'sales:revenue', 'dimension' => 'category']]));
        $manager = $this->userWithRole('category-manager', 'Молочка');

        $this->designer()->design('выручка по категориям', $manager);

        $this->assertSame([$manager->getKey()], array_unique(array_column($this->tool->calls, 'user_id')));
        $this->assertSame(['Молочка'], $this->tool->calls[0]['categories']);
    }

    public function test_too_short_or_too_long_descriptions_and_roles_without_analytics_are_refused(): void
    {
        $this->modelSays('{}');

        foreach (['ab', str_repeat('я', 801)] as $text) {
            try {
                $this->designer()->design($text, $this->userWithRole('admin'));
                $this->fail('Описание должно быть отклонено.');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->designer()->design('продажи по магазинам', User::factory()->create());
    }

    public function test_the_form_creates_the_dashboard_and_shows_what_was_left_out(): void
    {
        $this->modelSays($this->proposal([
            ['title' => 'Выручка', 'measure' => 'sales:revenue', 'chart_type' => 'kpi'],
            ['title' => 'Вымышленный', 'measure' => 'sales:magic'],
        ]));
        $user = $this->userWithRole('admin');

        $response = $this->actingAs($user)->post(route('dashboards.design'), ['description' => 'выручка за месяц']);

        $dashboard = Dashboard::query()->firstOrFail();
        $response->assertRedirect(route('dashboards.show', $dashboard))->assertSessionHas('design_source', 'model');
        $this->assertSame(1, count((array) $dashboard->currentVersion()->first()->widgets));
        $this->assertStringContainsString('Вымышленный', (string) session('design_notes.0'));

        $page = $this->actingAs($user)->withSession(['design_notes' => ['Виджет «Х» не вошёл: причина.'], 'design_source' => 'model'])->get(route('dashboards.show', $dashboard));
        $page->assertOk()->assertSee('Виджет «Х» не вошёл: причина.');
    }

    public function test_the_form_validates_the_description_and_is_closed_to_guests(): void
    {
        $user = $this->userWithRole('admin');

        $this->actingAs($user)->post(route('dashboards.design'), ['description' => ''])->assertSessionHasErrors('description');
        $this->actingAs($user)->post(route('dashboards.design'), ['description' => str_repeat('я', 900)])->assertSessionHasErrors('description');
        $this->assertSame(0, Dashboard::query()->count());

        auth()->logout();
        $this->post(route('dashboards.design'), ['description' => 'продажи'])->assertRedirect(route('login'));
    }
}
