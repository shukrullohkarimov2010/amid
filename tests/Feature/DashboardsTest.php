<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Dashboard;
use App\Models\DashboardShare;
use App\Models\DashboardVersion;
use App\Models\User;
use App\Services\Dashboards\DashboardPresenter;
use App\Services\Dashboards\DashboardVersioner;
use Database\Factories\DashboardVersionFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Постоянные дашборды: создание, версии, восстановление, права и доступ другим людям и ролям.
 *
 * Чужой и недоступный дашборд отвечает 404, как несуществующий. Версия не правится: каждое изменение состава — новая версия.
 */
final class DashboardsTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot();
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    private function versioner(): DashboardVersioner
    {
        return $this->app->make(DashboardVersioner::class);
    }

    /**
     * Дашборд владельца: версия 1 пустая, дальше по версии на каждый добавленный виджет.
     */
    private function dashboardOf(User $owner, int $widgets = 1): Dashboard
    {
        $dashboard = $this->versioner()->create($owner, 'Утренняя сводка');

        for ($i = 1; $i <= $widgets; $i++) {
            $this->versioner()->addWidget($dashboard, DashboardVersionFactory::widget('Виджет '.$i), $owner);
        }

        return $dashboard->refresh();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function newWidgetForm(array $overrides = []): array
    {
        return $overrides + ['title' => 'Выручка по категориям', 'measures' => ['sales:revenue'], 'dimension' => 'category', 'period' => 'last_7_days', 'limit' => 10];
    }

    // ---------------------------------------------------------------- создание и версии

    public function test_a_user_creates_a_dashboard_and_gets_version_one(): void
    {
        $owner = $this->userWithRole('admin');

        $this->actingAs($owner)->post(route('dashboards.store'), ['title' => '  Утренняя сводка ', 'description' => 'Для планёрки'])
            ->assertRedirect();

        $dashboard = Dashboard::query()->firstOrFail();
        $this->assertSame('Утренняя сводка', $dashboard->title);
        $this->assertSame($owner->getKey(), $dashboard->user_id);
        $this->assertSame([1], $dashboard->versions()->pluck('number')->all());
        $this->assertSame([], $dashboard->currentVersion->widgets);
    }

    public function test_the_title_is_required(): void
    {
        $owner = $this->userWithRole('admin');

        $this->actingAs($owner)->post(route('dashboards.store'), ['title' => ''])->assertSessionHasErrors('title');
        $this->assertSame(0, Dashboard::query()->count());
    }

    public function test_adding_a_widget_makes_a_new_version_and_keeps_the_old_one_untouched(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->versioner()->create($owner, 'Сводка');

        $this->actingAs($owner)->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm())->assertRedirect(route('dashboards.show', $dashboard));

        $this->assertSame([2, 1], $dashboard->versions()->pluck('number')->all());
        $this->assertSame([], DashboardVersion::query()->where('number', 1)->firstOrFail()->widgets, 'Версия 1 не должна измениться.');

        $widget = $dashboard->currentVersion()->first()->widgets[0];
        $this->assertSame('Выручка по категориям', $widget['title']);
        $this->assertSame('run_pivot_query', $widget['tool']);
        $this->assertSame(['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_7_days', 'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 10], $widget['arguments']);
    }

    public function test_the_stored_widget_is_a_spec_and_not_numbers(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $json = json_encode($dashboard->currentVersion()->first()->widgets, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('"period":"last_7_days"', $json, 'Период хранится относительным.');
        $this->assertStringNotContainsString('"rows"', $json, 'Строки результата в версию не попадают.');
        $this->assertStringNotContainsString('"totals"', $json);
    }

    public function test_saving_the_same_composition_does_not_create_a_version(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $before = $dashboard->versions()->count();

        $this->versioner()->save($dashboard, $this->versioner()->currentWidgets($dashboard), $owner, 'Без изменений');

        $this->assertSame($before, $dashboard->versions()->count());
    }

    public function test_removing_and_reordering_widgets_create_versions(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 3);
        $versions = $dashboard->versions()->count();

        $this->actingAs($owner)->post(route('dashboards.widgets.move', [$dashboard, 0]), ['direction' => 'down'])->assertRedirect();

        $this->assertSame($versions + 1, $dashboard->versions()->count());
        $this->assertSame(['Виджет 2', 'Виджет 1', 'Виджет 3'], array_column($this->versioner()->currentWidgets($dashboard), 'title'));

        $this->actingAs($owner)->delete(route('dashboards.widgets.destroy', [$dashboard, 1]))->assertRedirect();

        $this->assertSame($versions + 2, $dashboard->versions()->count());
        $this->assertSame(['Виджет 2', 'Виджет 3'], array_column($this->versioner()->currentWidgets($dashboard), 'title'));
    }

    public function test_moving_beyond_the_edge_is_refused(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);

        $this->actingAs($owner)->post(route('dashboards.widgets.move', [$dashboard, 0]), ['direction' => 'up'])->assertSessionHasErrors('widget');
    }

    public function test_restoring_an_old_version_makes_a_new_version_copy(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);   // версии: 1 пустая, 2 — один виджет, 3 — два
        $this->versioner()->removeWidget($dashboard, 0, $owner);   // версия 4 — один виджет («Виджет 2»)

        $this->actingAs($owner)->post(route('dashboards.versions.restore', [$dashboard, 3]))->assertRedirect(route('dashboards.show', $dashboard));

        $this->assertSame([5, 4, 3, 2, 1], $dashboard->versions()->pluck('number')->all());
        $fifth = DashboardVersion::query()->where('number', 5)->firstOrFail();
        $this->assertSame(['Виджет 1', 'Виджет 2'], array_column($fifth->widgets, 'title'));
        $this->assertSame('Восстановлена версия 3', $fifth->note);
        $this->assertSame(
            DashboardVersion::query()->where('number', 3)->firstOrFail()->widgets,
            $fifth->widgets,
            'Состав восстановленной версии совпадает с исходной.',
        );
        $this->assertCount(1, DashboardVersion::query()->where('number', 4)->firstOrFail()->widgets, 'Старые версии не меняются.');
    }

    public function test_restoring_the_current_version_changes_nothing(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $count = $dashboard->versions()->count();

        $this->actingAs($owner)->post(route('dashboards.versions.restore', [$dashboard, $count]))->assertRedirect();

        $this->assertSame($count, $dashboard->versions()->count());
    }

    public function test_the_history_page_lists_versions_and_an_old_version_is_read_only(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);

        $this->actingAs($owner)->get(route('dashboards.versions.index', $dashboard))
            ->assertOk()
            ->assertSee('№ 3')
            ->assertSee('Добавлен виджет «Виджет 2»')
            ->assertSee('Восстановить');

        $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'version' => 2]))
            ->assertOk()
            ->assertSee('Вы смотрите старую версию № 2')
            ->assertDontSee('Добавить виджет');

        $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'version' => 99]))->assertNotFound();
    }

    public function test_the_dashboard_page_for_the_owner_has_the_actions(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->get(route('dashboards.show', $dashboard))
            ->assertOk()
            ->assertSee('Утренняя сводка')
            ->assertSee('Переименовать')
            ->assertSee('Поделиться')
            ->assertSee('Удалить')
            ->assertSee('История')
            ->assertSee('Редактирование')
            ->assertSee('data-dashboard-widget', false)
            ->assertSee('name="store"', false)
            ->assertSee('name="category"', false)
            ->assertDontSee('Добавить виджет', false);

        // Кнопки правки появляются только в режиме «Редактирование».
        $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'mode' => 'edit']))
            ->assertOk()
            ->assertSee('Добавить виджет')
            ->assertSee('Поднять выше')
            ->assertSee('Убрать из дашборда');
    }

    public function test_a_view_only_recipient_does_not_get_the_edit_mode_even_by_the_address(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey(), 'can_edit' => false]);

        $this->actingAs($viewer)->get(route('dashboards.show', ['dashboard' => $dashboard, 'mode' => 'edit']))
            ->assertOk()
            ->assertDontSee('Добавить виджет')
            ->assertDontSee('Убрать из дашборда')
            ->assertDontSee('Редактирование');
    }

    // ---------------------------------------------------------------- фильтры страницы

    public function test_page_filters_reach_the_tool_for_every_widget_and_are_not_stored(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);
        $before = $this->versioner()->currentWidgets($dashboard);

        $card = $this->actingAs($owner)->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0, 'period' => 'last_month', 'store' => 'Магазин А', 'category' => 'Молочка']))
            ->assertOk()->json();

        $arguments = $this->tool->calls[array_key_last($this->tool->calls)]['arguments'];
        $this->assertSame('last_month', $arguments['period']);
        $columns = array_column($arguments['filters'], 'value', 'column');
        $this->assertSame('Магазин А', $columns['warehouse']);
        $this->assertArrayNotHasKey('category', $columns, 'виджет сравнивает категории: фильтр «одна категория» ему не накладывается');
        $this->assertSame(['период', 'магазин'], $card['page_filters']['applied']);
        $this->assertSame(['категория: виджет сравнивает категории'], $card['page_filters']['skipped']);

        $this->assertSame($before, $this->versioner()->currentWidgets($dashboard), 'сохранённые виджеты не изменились');
        $this->assertSame(3, $dashboard->versions()->count(), 'фильтр не создаёт версию');
    }

    public function test_a_bad_page_filter_is_a_422_for_the_widget_and_a_message_on_the_page_not_a_crash(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $this->actingAs($owner)->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0, 'period' => 'next_decade']))
            ->assertStatus(422)->assertJsonPath('message', 'Такого периода нет в списке: выберите период из списка или задайте свой.');

        $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'period' => 'next_decade']))
            ->assertOk()->assertSee('Фильтр страницы не применён');
    }

    public function test_filters_are_calculated_under_the_rights_of_the_viewer(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);
        $viewer = $this->userWithRole('category-manager', 'Молочка');
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey(), 'can_edit' => false]);

        $this->actingAs($viewer)->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0, 'category' => 'Хлеб']))->assertOk();

        $call = $this->tool->calls[array_key_last($this->tool->calls)];
        $this->assertSame($viewer->getKey(), $call['user_id']);
        $this->assertSame(['Молочка'], $call['categories'], 'фильтр страницы не расширил область смотрящего');
    }

    public function test_the_page_keeps_the_typed_filters_and_passes_them_to_widgets_and_downloads(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 1);

        $page = $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'period' => 'last_week', 'store' => 'Магазин Б']))->assertOk();

        $page->assertSee('value="Магазин Б"', false)
            ->assertSee(e(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0, 'period' => 'last_week', 'store' => 'Магазин Б', 'version' => 2])), false)
            ->assertSee(e(route('dashboards.export', ['dashboard' => $dashboard, 'period' => 'last_week', 'store' => 'Магазин Б', 'version' => 2])), false)
            ->assertSee('Сбросить');
    }

    public function test_rename_keeps_the_versions(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        $versions = $dashboard->versions()->count();

        $this->actingAs($owner)->patch(route('dashboards.update', $dashboard), ['title' => 'Вечерняя сводка', 'description' => ''])->assertRedirect();

        $this->assertSame('Вечерняя сводка', $dashboard->refresh()->title);
        $this->assertNull($dashboard->description);
        $this->assertSame($versions, $dashboard->versions()->count(), 'Переименование версий не создаёт.');
    }

    public function test_the_owner_deletes_a_dashboard_with_its_versions_and_shares(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey()]);

        $this->actingAs($owner)->delete(route('dashboards.destroy', $dashboard))->assertRedirect(route('dashboards.index'));

        $this->assertSame(0, Dashboard::query()->count());
        $this->assertSame(0, DashboardVersion::query()->count());
        $this->assertSame(0, DashboardShare::query()->count());
    }

    // ---------------------------------------------------------------- проверка спецификации

    public function test_a_widget_with_an_unknown_measure_is_refused(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->versioner()->create($owner, 'Сводка');

        $this->actingAs($owner)->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm(['measures' => ['sales:profit_of_the_century']]))
            ->assertSessionHasErrors('widget');

        $this->assertSame(1, $dashboard->versions()->count());
    }

    public function test_a_stock_widget_has_no_period(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->versioner()->create($owner, 'Остатки');

        $this->actingAs($owner)->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm(['measures' => ['stock:quantity'], 'dimension' => 'category', 'period' => 'last_7_days']))
            ->assertRedirect(route('dashboards.show', $dashboard));

        $arguments = $this->versioner()->currentWidgets($dashboard)[0]['arguments'];
        $this->assertSame('stock', $arguments['table']);
        $this->assertArrayNotHasKey('period', $arguments, 'У среза остатков периода нет.');
    }

    public function test_a_role_without_analytics_cannot_compose_widgets(): void
    {
        $owner = $this->userWithRole('client');
        $dashboard = $this->versioner()->create($owner, 'Мой');

        $this->actingAs($owner)->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm())->assertSessionHasErrors('widget');
    }

    // ---------------------------------------------------------------- права: 404 и 403

    public function test_a_foreign_or_missing_dashboard_is_404_everywhere(): void
    {
        $owner = $this->userWithRole('admin');
        $stranger = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($stranger);

        $this->get(route('dashboards.show', $dashboard))->assertNotFound();
        $this->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0]))->assertNotFound();
        $this->get(route('dashboards.versions.index', $dashboard))->assertNotFound();
        $this->post(route('dashboards.versions.restore', [$dashboard, 1]))->assertNotFound();
        $this->patch(route('dashboards.update', $dashboard), ['title' => 'Чужое'])->assertNotFound();
        $this->delete(route('dashboards.destroy', $dashboard))->assertNotFound();
        $this->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm())->assertNotFound();
        $this->post(route('dashboards.shares.store', $dashboard), ['type' => 'role', 'role_name' => 'client'])->assertNotFound();
        $this->get(route('dashboards.show', 999999))->assertNotFound();

        $this->assertSame('Утренняя сводка', $dashboard->refresh()->title);
        $this->assertSame(1, Dashboard::query()->count());
    }

    public function test_the_lists_show_only_my_and_shared_dashboards(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $other = $this->userWithRole('marketer');
        $this->versioner()->create($viewer, 'Мой личный');
        $shared = $this->versioner()->create($owner, 'Общая сводка');
        $this->versioner()->create($owner, 'Секретная');
        $byRole = $this->versioner()->create($owner, 'Для маркетологов');
        DashboardShare::factory()->create(['dashboard_id' => $shared->getKey(), 'user_id' => $viewer->getKey()]);
        DashboardShare::factory()->forRole('marketer')->create(['dashboard_id' => $byRole->getKey()]);

        $this->actingAs($viewer)->get(route('dashboards.index'))
            ->assertOk()
            ->assertSee('Мой личный')
            ->assertSee('Общая сводка')
            ->assertSee('Для маркетологов')
            ->assertDontSee('Секретная');

        $this->actingAs($other)->get(route('dashboards.index'))
            ->assertOk()
            ->assertSee('Для маркетологов')
            ->assertDontSee('Общая сводка')
            ->assertDontSee('Мой личный');
    }

    public function test_a_view_only_recipient_can_open_but_not_change_anything(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner, 2);
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey(), 'can_edit' => false]);
        $versions = $dashboard->versions()->count();

        $this->actingAs($viewer);

        $this->get(route('dashboards.show', $dashboard))->assertOk()->assertSee('Открыт вам на просмотр')->assertDontSee('Переименовать')->assertDontSee('Добавить виджет');
        $this->get(route('dashboards.versions.index', $dashboard))->assertOk()->assertDontSee('Восстановить');

        $this->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm())->assertForbidden();
        $this->delete(route('dashboards.widgets.destroy', [$dashboard, 0]))->assertForbidden();
        $this->post(route('dashboards.widgets.move', [$dashboard, 0]), ['direction' => 'down'])->assertForbidden();
        $this->post(route('dashboards.versions.restore', [$dashboard, 2]))->assertForbidden();
        $this->patch(route('dashboards.update', $dashboard), ['title' => 'Моё'])->assertForbidden();
        $this->delete(route('dashboards.destroy', $dashboard))->assertForbidden();
        $this->post(route('dashboards.shares.store', $dashboard), ['type' => 'role', 'role_name' => 'client'])->assertForbidden();

        $this->assertSame($versions, $dashboard->versions()->count());
        $this->assertSame('Утренняя сводка', $dashboard->refresh()->title);
    }

    public function test_an_editor_changes_widgets_but_cannot_rename_share_or_delete(): void
    {
        $owner = $this->userWithRole('admin');
        $editor = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $editor->getKey(), 'can_edit' => true]);

        $this->actingAs($editor);

        $this->post(route('dashboards.widgets.store', $dashboard), $this->newWidgetForm(['title' => 'От редактора']))->assertRedirect();
        $this->assertSame($editor->getKey(), $dashboard->currentVersion()->first()->created_by, 'Автор версии — тот, кто её сохранил.');

        $this->patch(route('dashboards.update', $dashboard), ['title' => 'Моё'])->assertForbidden();
        $this->delete(route('dashboards.destroy', $dashboard))->assertForbidden();
        $this->post(route('dashboards.shares.store', $dashboard), ['type' => 'role', 'role_name' => 'client'])->assertForbidden();
    }

    // ---------------------------------------------------------------- «поделиться»

    public function test_the_owner_shares_with_a_user_by_exact_email_and_with_a_role(): void
    {
        $owner = $this->userWithRole('admin');
        $person = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user', 'email' => $person->email, 'can_edit' => '1'])->assertRedirect();
        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'role', 'role_name' => 'financial-analyst'])->assertRedirect();

        $this->assertDatabaseHas('dashboard_shares', ['dashboard_id' => $dashboard->getKey(), 'user_id' => $person->getKey(), 'role_name' => null, 'can_edit' => true]);
        $this->assertDatabaseHas('dashboard_shares', ['dashboard_id' => $dashboard->getKey(), 'user_id' => null, 'role_name' => 'financial-analyst', 'can_edit' => false]);

        $analyst = $this->userWithRole('financial-analyst');
        $this->actingAs($person)->get(route('dashboards.show', $dashboard))->assertOk();
        $this->actingAs($analyst)->get(route('dashboards.show', $dashboard))->assertOk()->assertSee('Открыт вам на просмотр');
        $this->actingAs($this->userWithRole('category-manager'))->get(route('dashboards.show', $dashboard))->assertNotFound();
    }

    public function test_sharing_again_updates_the_right_instead_of_duplicating(): void
    {
        $owner = $this->userWithRole('admin');
        $person = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user', 'email' => $person->email]);
        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user', 'email' => $person->email, 'can_edit' => '1']);

        $this->assertSame(1, DashboardShare::query()->where('user_id', $person->getKey())->count());
        $this->assertTrue(DashboardShare::query()->where('user_id', $person->getKey())->firstOrFail()->can_edit);
    }

    public function test_sharing_with_a_stranger_email_a_missing_role_or_yourself_is_refused(): void
    {
        $owner = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user', 'email' => 'nobody@example.test'])->assertSessionHasErrors('share');
        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'role', 'role_name' => 'нет-такой-роли'])->assertSessionHasErrors('share');
        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user', 'email' => $owner->email])->assertSessionHasErrors('share');
        $this->actingAs($owner)->post(route('dashboards.shares.store', $dashboard), ['type' => 'user'])->assertSessionHasErrors('email');

        $this->assertSame(0, DashboardShare::query()->count());
    }

    public function test_revoking_a_share_closes_the_dashboard_again(): void
    {
        $owner = $this->userWithRole('admin');
        $person = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        $share = DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $person->getKey()]);

        $this->actingAs($person)->get(route('dashboards.show', $dashboard))->assertOk();
        $this->actingAs($owner)->delete(route('dashboards.shares.destroy', [$dashboard, $share]))->assertRedirect();
        $this->actingAs($person)->get(route('dashboards.show', $dashboard))->assertNotFound();
    }

    public function test_a_share_of_another_dashboard_cannot_be_deleted_through_this_one(): void
    {
        $owner = $this->userWithRole('admin');
        $mine = $this->dashboardOf($owner);
        $other = $this->dashboardOf($this->userWithRole('admin'));
        $foreignShare = DashboardShare::factory()->create(['dashboard_id' => $other->getKey()]);

        $this->actingAs($owner)->delete(route('dashboards.shares.destroy', [$mine, $foreignShare]))->assertNotFound();

        $this->assertDatabaseHas('dashboard_shares', ['id' => $foreignShare->getKey()]);
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('dashboards.index'))->assertRedirect(route('login'));
        $this->getJson(route('dashboards.options'))->assertUnauthorized();
    }

    // ---------------------------------------------------------------- «Сохранить в дашборд» из чата

    public function test_saving_a_widget_from_the_chat_into_a_new_dashboard(): void
    {
        $user = $this->userWithRole('marketer');

        $response = $this->actingAs($user)->postJson(route('dashboards.widgets.save'), [
            'new_title' => 'Из чата',
            'widget' => ['title' => 'Топ категорий', 'tool' => 'run_pivot_query', 'arguments' => ['measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_30_days']],
        ])->assertCreated()->assertJsonPath('dashboard.title', 'Из чата')->assertJsonPath('version', 1)->assertJsonPath('widgets_count', 1);

        $dashboard = Dashboard::query()->findOrFail($response->json('dashboard.id'));
        $this->assertSame($user->getKey(), $dashboard->user_id);
        $this->assertSame('sales', $dashboard->currentVersion()->first()->widgets[0]['arguments']['table'], 'Таблица по умолчанию — продажи.');
    }

    public function test_saving_a_widget_from_the_chat_into_an_existing_dashboard_makes_a_new_version(): void
    {
        $user = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($user);

        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), [
            'dashboard_id' => $dashboard->getKey(),
            'widget' => ['arguments' => ['measures' => ['orders_count'], 'period' => 'yesterday']],
        ])->assertCreated()->assertJsonPath('version', 3);

        $this->assertSame('Количество чеков', $this->versioner()->currentWidgets($dashboard)[1]['title'], 'Заголовок по умолчанию — из названия показателя.');
    }

    public function test_the_chat_cannot_save_into_a_foreign_or_view_only_dashboard(): void
    {
        $owner = $this->userWithRole('admin');
        $user = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        $widget = ['arguments' => ['measures' => ['revenue']]];

        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['dashboard_id' => $dashboard->getKey(), 'widget' => $widget])->assertNotFound();

        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $user->getKey(), 'can_edit' => false]);
        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['dashboard_id' => $dashboard->getKey(), 'widget' => $widget])->assertForbidden();

        $this->assertSame(2, $dashboard->versions()->count());
    }

    public function test_the_chat_widget_with_parameters_the_dashboard_cannot_repeat_is_refused_not_trimmed(): void
    {
        $user = $this->userWithRole('marketer');

        $response = $this->actingAs($user)->postJson(route('dashboards.widgets.save'), [
            'new_title' => 'Из чата',
            'widget' => ['arguments' => ['measures' => ['revenue'], 'product_ranking' => ['x' => true]]],
        ])->assertStatus(422);

        $this->assertStringContainsString('product_ranking', $response->json('message'));
        $this->assertStringContainsString('не умеет повторять', $response->json('message'));
        $this->assertSame(0, Dashboard::query()->count());
    }

    /**
     * План из кадра диалога несёт пометки вида ответа («период по умолчанию», «перечень строкой»): они не меняют числа,
     * и из-за них нельзя отказывать в сохранении. Параметр, который меняет выборку, по-прежнему отклоняется.
     */
    public function test_the_presentation_flags_of_a_chat_plan_do_not_block_saving_but_real_parameters_do(): void
    {
        $user = $this->userWithRole('marketer');
        $arguments = ['measures' => ['revenue', 'margin'], 'dimensions' => ['product_name'], 'order_by' => 'revenue', 'limit' => 20, 'period' => 'last_90_days',
            'assumed_period' => true, 'list_page' => true, 'list_measures' => true, 'ratio_in_order' => true, 'summary_measures' => ['revenue']];

        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['new_title' => 'Из чата', 'widget' => ['title' => 'Бренды', 'arguments' => $arguments]])
            ->assertCreated()->assertJsonPath('widgets_count', 1);

        $stored = Dashboard::query()->firstOrFail()->currentVersion()->first()->widgets[0]['arguments'];
        $this->assertArrayNotHasKey('assumed_period', $stored);
        $this->assertArrayNotHasKey('list_page', $stored);
        $this->assertSame('last_90_days', $stored['period']);

        $refused = $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['new_title' => 'Другой', 'widget' => ['arguments' => $arguments + ['within_top' => ['dimension' => 'product_name', 'limit' => 5]]]])
            ->assertStatus(422);
        $this->assertStringContainsString('within_top', $refused->json('message'));
        $this->assertSame(1, Dashboard::query()->count());
    }

    public function test_the_chat_cannot_save_an_unknown_tool_or_a_bad_period(): void
    {
        $user = $this->userWithRole('marketer');

        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['new_title' => 'A', 'widget' => ['tool' => 'store_directory', 'arguments' => ['measures' => ['revenue']]]])->assertStatus(422);
        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['new_title' => 'A', 'widget' => ['arguments' => ['measures' => ['revenue'], 'period' => 'next_decade']]])->assertStatus(422);
        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['new_title' => 'A', 'widget' => ['arguments' => ['measures' => ['revenue'], 'period_start' => '2026-12-10', 'period_end' => '2026-12-01']]])->assertStatus(422);
        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), ['widget' => ['arguments' => ['measures' => ['revenue']]]])->assertStatus(422);

        $this->assertSame(0, Dashboard::query()->count());
    }

    public function test_fixed_dates_are_kept_and_marked_as_fixed(): void
    {
        $user = $this->userWithRole('marketer');

        $this->actingAs($user)->postJson(route('dashboards.widgets.save'), [
            'new_title' => 'Зафиксированный',
            'widget' => ['arguments' => ['measures' => ['revenue'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']],
        ])->assertCreated();

        $dashboard = Dashboard::query()->firstOrFail();
        $arguments = $this->versioner()->currentWidgets($dashboard)[0]['arguments'];
        $this->assertSame('2026-11-01', $arguments['period_start']);
        $this->assertArrayNotHasKey('period', $arguments);

        $card = $this->actingAs($user)->getJson(route('dashboards.widgets.show', ['dashboard' => $dashboard, 'index' => 0]))->assertOk()->json();
        $this->assertTrue($card['fixed_period']);
    }

    public function test_the_phone_tab_bar_offers_only_the_sections_the_role_can_open(): void
    {
        $bar = function (string $role): string {
            $page = (string) $this->actingAs($this->userWithRole($role))->get(route('dashboards.index'))->assertOk()->getContent();
            $this->assertStringContainsString('class="app-tabbar"', $page);

            return Str::before(Str::after($page, 'class="app-tabbar"'), '</nav>');
        };

        $marketer = $bar('marketer');
        $this->assertStringContainsString('href="'.route('chat').'"', $marketer);
        $this->assertStringContainsString('Оповещения', $marketer);
        $this->assertStringContainsString('Ещё', $marketer);

        $client = $bar('client');
        $this->assertStringNotContainsString('Оповещения', $client);
        $this->assertStringContainsString('Переданные', $client);
    }

    public function test_the_options_list_has_only_dashboards_i_can_edit(): void
    {
        $owner = $this->userWithRole('admin');
        $user = $this->userWithRole('marketer');
        $this->versioner()->create($user, 'Моя');
        $editable = $this->versioner()->create($owner, 'Открыта на правку');
        $readonly = $this->versioner()->create($owner, 'Открыта на просмотр');
        $this->versioner()->create($owner, 'Скрытая');
        DashboardShare::factory()->editable()->create(['dashboard_id' => $editable->getKey(), 'user_id' => $user->getKey()]);
        DashboardShare::factory()->create(['dashboard_id' => $readonly->getKey(), 'user_id' => $user->getKey()]);

        $titles = collect($this->actingAs($user)->getJson(route('dashboards.options'))->assertOk()->json('dashboards'))->pluck('title')->all();

        $this->assertEqualsCanonicalizing(['Моя', 'Открыта на правку'], $titles);
    }

    public function test_the_menu_has_dashboards_and_alerts_for_a_role_with_analytics_and_no_alerts_for_a_client(): void
    {
        $this->actingAs($this->userWithRole('marketer'))->get(route('dashboards.index'))->assertOk()->assertSee('data-nav-item="Дашборды"', false)->assertSee('data-nav-item="Оповещения"', false);
        $this->actingAs($this->userWithRole('client'))->get(route('dashboards.index'))->assertOk()->assertSee('data-nav-item="Дашборды"', false)->assertDontSee('data-nav-item="Оповещения"', false);
    }

    // ---------------------------------------------------------------- карточки списка

    public function test_a_card_tells_widgets_version_access_and_has_the_three_buttons(): void
    {
        $owner = $this->userWithRole('marketer');
        $other = $this->userWithRole('admin');
        $dashboard = $this->dashboardOf($owner, 2);
        $private = $this->versioner()->create($owner, 'Только для меня');
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $other->getKey()]);
        DashboardShare::factory()->forRole('marketer')->create(['dashboard_id' => $dashboard->getKey()]);

        $html = $this->actingAs($owner)->get(route('dashboards.index'))->assertOk()->getContent();

        $this->assertStringContainsString('2 виджета', $html);
        $this->assertStringContainsString('версия 3', $html);
        $this->assertStringContainsString('доступ: 1 чел., 1 роль', $html);
        $this->assertStringContainsString('только мне', $html);
        $this->assertStringContainsString('график', $html, 'Типы виджетов названы словами.');
        $this->assertStringContainsString('data-dx-card-open', $html);
        $this->assertStringContainsString('href="'.e(route('dashboards.show', ['dashboard' => $dashboard, 'share' => 1])).'"', $html);
        $this->assertStringContainsString('href="'.route('dashboards.export', $dashboard).'"', $html);
        $this->assertStringNotContainsString('href="'.route('dashboards.export', $private).'"', $html, 'У дашборда без виджетов выгружать нечего.');
        $this->assertStringContainsString('Виджетов пока нет', $html, 'Пустой дашборд рисуется заглушкой.');
    }

    public function test_cards_opened_to_me_name_the_owner_and_offer_neither_share_nor_delete(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);
        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $viewer->getKey()]);

        $html = $this->actingAs($viewer)->get(route('dashboards.index'))->assertOk()->getContent();

        $this->assertStringContainsString($owner->name, $html);
        $this->assertStringContainsString('data-scope="shared"', $html);
        $this->assertStringNotContainsString('data-dx-card-share', $html);
        $this->assertStringNotContainsString('action="'.route('dashboards.destroy', $dashboard).'"', $html);
        $this->assertStringNotContainsString('openRename({', $html, 'Переименовать чужой дашборд из списка нельзя.');
        $this->assertStringContainsString('data-dx-card-excel', $html);
    }

    public function test_the_tabs_count_all_mine_and_opened_to_me(): void
    {
        $owner = $this->userWithRole('admin');
        $viewer = $this->userWithRole('marketer');
        $this->versioner()->create($viewer, 'Мой один');
        $this->versioner()->create($viewer, 'Мой два');
        $shared = $this->versioner()->create($owner, 'Открыт мне');
        DashboardShare::factory()->create(['dashboard_id' => $shared->getKey(), 'user_id' => $viewer->getKey()]);

        $html = $this->actingAs($viewer)->get(route('dashboards.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~data-dx-tab="all">Все <span class="dx-count">3</span>~', $html);
        $this->assertMatchesRegularExpression('~data-dx-tab="mine">Мои <span class="dx-count">2</span>~', $html);
        $this->assertMatchesRegularExpression('~data-dx-tab="shared">Доступные мне <span class="dx-count">1</span>~', $html);
    }

    public function test_renaming_from_the_list_returns_to_the_list(): void
    {
        $owner = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->patch(route('dashboards.update', $dashboard), ['title' => 'Новое имя', 'description' => 'Для отдела', 'from' => 'index'])
            ->assertRedirect(route('dashboards.index'))->assertSessionHas('toast', 'Название сохранено.');
        $this->assertSame('Новое имя', $dashboard->refresh()->title);
        $this->assertSame('Для отдела', $dashboard->description);

        $this->actingAs($owner)->patch(route('dashboards.update', $dashboard), ['title' => 'Ещё имя'])->assertRedirect(route('dashboards.show', $dashboard));
        $this->actingAs($owner)->patch(route('dashboards.update', $dashboard), ['title' => '  ', 'from' => 'index'])->assertSessionHasErrors('title');
        $this->assertSame('Ещё имя', $dashboard->refresh()->title);
    }

    public function test_the_share_link_from_the_list_opens_the_access_panel_on_the_dashboard(): void
    {
        $owner = $this->userWithRole('marketer');
        $dashboard = $this->dashboardOf($owner);

        $this->actingAs($owner)->get(route('dashboards.show', ['dashboard' => $dashboard, 'share' => 1]))
            ->assertOk()->assertSee('id="share-email"', false);
        $opened = $this->get(route('dashboards.show', ['dashboard' => $dashboard, 'share' => 1]))->getContent();
        $closed = $this->get(route('dashboards.show', $dashboard))->getContent();

        $this->assertMatchesRegularExpression('/<details class="dv-pop"\s+open\s*>\s*<summary[^>]*>\s*<svg[^>]*>.*?Поделиться/s', $opened);
        $this->assertDoesNotMatchRegularExpression('/<details class="dv-pop"\s+open\s*>\s*<summary[^>]*>\s*<svg[^>]*>.*?Поделиться/s', $closed);
    }

    public function test_the_chat_marks_the_first_version_of_a_dashboard_it_creates(): void
    {
        $user = $this->userWithRole('marketer');

        $response = $this->actingAs($user)->postJson(route('dashboards.widgets.save'), [
            'new_title' => 'Топ категорий',
            'widget' => ['title' => 'Топ категорий', 'tool' => 'run_pivot_query', 'arguments' => ['measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_30_days']],
        ])->assertCreated();

        $version = Dashboard::query()->findOrFail($response->json('dashboard.id'))->currentVersion()->firstOrFail();
        $this->assertSame(DashboardPresenter::CHAT_NOTE, $version->note);
        $this->assertTrue(DashboardPresenter::isSingleChatSave($version));

        $this->assertSame('Дашборд создан', $this->versioner()->create($user, 'Вручную')->currentVersion()->firstOrFail()->note, 'Созданный вручную — без пометки чата.');
    }

    public function test_untouched_single_chat_saves_fold_into_one_stack_only_from_three(): void
    {
        $user = $this->userWithRole('marketer');
        $widget = DashboardVersionFactory::widget('Топ категорий');
        $save = fn (string $title) => $this->versioner()->create($user, $title, null, [$widget], DashboardPresenter::CHAT_NOTE);

        $save('Из чата 1');
        $save('Из чата 2');
        $html = $this->actingAs($user)->get(route('dashboards.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-dx-stack', $html, 'Двух сохранений мало для стопки.');

        $third = $save('Из чата 3');
        $html = $this->actingAs($user)->get(route('dashboards.index'))->getContent();
        $this->assertStringContainsString('data-dx-stack', $html);
        $this->assertStringContainsString('Из чата — 3 сохранённых', $html);
        $this->assertStringContainsString('Из чата 1', $html, 'Свёрнутые карточки остаются в странице: поиск их находит.');

        $this->versioner()->addWidget($third, $widget, $user);
        $html = $this->actingAs($user)->get(route('dashboards.index'))->getContent();
        $this->assertStringNotContainsString('data-dx-stack', $html, 'Изменённый дашборд — уже обычный, в стопку не входит.');

        $this->versioner()->create($user, 'Ручной');
        $this->assertStringNotContainsString('Из чата — 4', $this->actingAs($user)->get(route('dashboards.index'))->getContent());
    }

    public function test_a_chat_save_opened_to_someone_stays_a_normal_card(): void
    {
        $user = $this->userWithRole('marketer');
        $other = $this->userWithRole('admin');
        $widget = DashboardVersionFactory::widget();

        foreach (['А', 'Б', 'В'] as $title) {
            $dashboard = $this->versioner()->create($user, $title, null, [$widget], DashboardPresenter::CHAT_NOTE);
        }

        DashboardShare::factory()->create(['dashboard_id' => $dashboard->getKey(), 'user_id' => $other->getKey()]);

        $this->assertStringNotContainsString('data-dx-stack', $this->actingAs($user)->get(route('dashboards.index'))->getContent(), 'Открытый другим дашборд из стопки выходит: двух оставшихся мало.');
    }
}
