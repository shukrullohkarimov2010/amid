<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use App\Services\Alerts\Notices;
use App\Services\Dashboards\ResultTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Страница «Оповещения»: непрочитанные события, правила, форма правила, колокольчик в шапке.
 *
 * Всё принадлежит владельцу: чужое правило, событие или отчёт отвечает 404.
 */
final class AlertsPagesTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(static fn (): array => ScriptedPivotTool::scalar(5000.0));
        Mail::fake();
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ruleOf(User $owner, array $overrides = []): AlertRule
    {
        return AlertRule::factory()->create($overrides + ['user_id' => $owner->getKey()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ruleForm(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Выручка за вчера ниже плана',
            'measure' => 'sales:revenue',
            'period' => 'yesterday',
            'operator' => '<',
            'threshold' => '1000000',
            'schedule_kind' => 'daily',
            'schedule_time' => '09:00',
            'channels' => ['in_app', 'mail'],
            'cooldown_minutes' => 1440,
        ];
    }

    // ---------------------------------------------------------------- события

    public function test_the_page_lists_unread_events_rules_and_reports_of_the_owner_only(): void
    {
        $owner = $this->userWithRole('marketer');
        $other = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner, ['name' => 'Моё правило', 'last_state' => 'triggered', 'last_value' => 500]);
        AlertEvent::factory()->create(['rule_id' => $rule->getKey(), 'message' => 'Выручка за вчера — 500, это меньше порога.']);
        AlertEvent::factory()->unverified()->create(['rule_id' => $rule->getKey()]);
        AlertEvent::factory()->read()->create(['rule_id' => $rule->getKey(), 'message' => 'Давнее прочитанное событие']);
        ScheduledReport::factory()->create(['user_id' => $owner->getKey(), 'name' => 'Мой отчёт']);

        $foreign = $this->ruleOf($other, ['name' => 'Чужое правило']);
        AlertEvent::factory()->create(['rule_id' => $foreign->getKey(), 'message' => 'Чужое событие']);
        ScheduledReport::factory()->create(['user_id' => $other->getKey(), 'name' => 'Чужой отчёт']);

        $this->actingAs($owner)->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Моё правило')
            ->assertSee('Выручка за вчера — 500, это меньше порога.')
            ->assertSee('Сработало')
            ->assertSee('Не проверено')
            ->assertSee('Давнее прочитанное событие')
            ->assertSee('Мой отчёт')
            ->assertDontSee('Чужое правило')
            ->assertDontSee('Чужое событие')
            ->assertDontSee('Чужой отчёт');
    }

    public function test_an_unverified_event_is_not_dressed_as_a_triggered_one(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner);
        AlertEvent::factory()->unverified()->create(['rule_id' => $rule->getKey()]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Не проверено', $html);
        $this->assertStringNotContainsString('badge-danger">Сработало', $html);
    }

    public function test_marking_an_event_read_and_all_read(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner);
        $first = AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $second = AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $third = AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $this->assertSame(3, AlertEvent::unreadCountFor($owner));

        $this->actingAs($owner)->post(route('alerts.events.read', $first))->assertRedirect(route('alerts.index'));
        $this->assertNotNull($first->refresh()->read_at);
        $this->assertSame(2, AlertEvent::unreadCountFor($owner));

        $this->actingAs($owner)->post(route('alerts.events.read-all'))->assertRedirect(route('alerts.index'));
        $this->assertSame(0, AlertEvent::unreadCountFor($owner));
        $this->assertNotNull($second->refresh()->read_at);
        $this->assertNotNull($third->refresh()->read_at);
    }

    public function test_read_all_does_not_touch_foreign_events(): void
    {
        $owner = $this->userWithRole('marketer');
        $other = $this->userWithRole('marketer');
        $foreign = AlertEvent::factory()->create(['rule_id' => $this->ruleOf($other)->getKey()]);

        $this->actingAs($owner)->post(route('alerts.events.read-all'));

        $this->assertNull($foreign->refresh()->read_at);
    }

    public function test_the_bell_and_the_menu_show_the_unread_count(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner);
        AlertEvent::factory()->count(3)->create(['rule_id' => $rule->getKey()]);
        AlertEvent::factory()->read()->create(['rule_id' => $rule->getKey()]);
        AlertEvent::factory()->create(['rule_id' => $this->ruleOf($this->userWithRole('marketer'))->getKey()]);

        $html = $this->actingAs($owner)->get(route('dashboards.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-alerts-bell-count[^>]*>\s*3\s*</', $html, 'На колокольчике — три непрочитанных своих.');
        $this->assertStringContainsString('Оповещения: непрочитанных 3', $html);
        $this->assertStringContainsString('новых событий: 3', $html, 'У пункта меню — то же число для скринридера.');
    }

    public function test_the_bell_has_no_badge_when_nothing_is_unread(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->ruleOf($owner);

        $html = $this->actingAs($owner)->get(route('dashboards.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-alerts-bell', $html);
        $this->assertStringNotContainsString('data-alerts-bell-count', $html);
    }

    // ---------------------------------------------------------------- чужое — 404

    public function test_foreign_rules_events_and_reports_are_404(): void
    {
        $owner = $this->userWithRole('marketer');
        $stranger = $this->userWithRole('admin');
        $rule = $this->ruleOf($owner);
        $event = AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey()]);

        $this->actingAs($stranger);

        $this->post(route('alerts.events.read', $event))->assertNotFound();
        $this->post(route('alerts.rules.toggle', $rule))->assertNotFound();
        $this->post(route('alerts.rules.check', $rule))->assertNotFound();
        $this->delete(route('alerts.rules.destroy', $rule))->assertNotFound();
        $this->get(route('alerts.reports.show', $report))->assertNotFound();
        $this->post(route('alerts.reports.toggle', $report))->assertNotFound();
        $this->post(route('alerts.reports.run', $report))->assertNotFound();
        $this->delete(route('alerts.reports.destroy', $report))->assertNotFound();

        $this->assertNull($event->refresh()->read_at);
        $this->assertTrue($rule->refresh()->is_active);
        $this->assertSame([], $this->tool->calls, 'Чужое правило не считалось и под правами администратора.');
    }

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('alerts.index'))->assertRedirect(route('login'));
        $this->post(route('alerts.rules.store'), [])->assertRedirect(route('login'));
    }

    // ---------------------------------------------------------------- действия над правилом

    public function test_toggle_check_now_and_delete(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner, ['threshold' => 100]);
        AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);

        $this->actingAs($owner)->post(route('alerts.rules.toggle', $rule))->assertRedirect(route('alerts.index'));
        $this->assertFalse($rule->refresh()->is_active);
        $this->actingAs($owner)->post(route('alerts.rules.toggle', $rule));
        $this->assertTrue($rule->refresh()->is_active);

        $this->actingAs($owner)->post(route('alerts.rules.check', $rule))->assertRedirect(route('alerts.index'))->assertSessionHas('toast', 'Проверено. Состояние: ок.');
        $this->assertSame('ok', $rule->refresh()->last_state);
        $this->assertCount(1, $this->tool->calls);

        $this->actingAs($owner)->delete(route('alerts.rules.destroy', $rule))->assertRedirect(route('alerts.index'));
        $this->assertSame(0, AlertRule::query()->count());
        $this->assertSame(0, AlertEvent::query()->count(), 'События удаляются вместе с правилом.');
    }

    // ---------------------------------------------------------------- создание правила

    public function test_the_rule_form_offers_only_measures_open_to_the_role(): void
    {
        $this->actingAs($this->userWithRole('marketer'))->get(route('alerts.rules.create'))
            ->assertOk()
            ->assertSee('Показатель')
            ->assertSee('Выручка')
            ->assertSee('Количество чеков')
            ->assertSee('Остаток');

        $this->actingAs($this->userWithRole('client'))->get(route('alerts.rules.create'))
            ->assertOk()
            ->assertSee('Ваша роль не открывает аналитику продаж')
            ->assertDontSee('Количество чеков');
    }

    public function test_creating_a_rule_stores_the_spec_and_checks_it_at_once(): void
    {
        $owner = $this->userWithRole('category-manager', 'Книга');

        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm(['store' => ' Магазин 5 ', 'category' => 'Книга']))
            ->assertRedirect(route('alerts.index'))
            ->assertSessionHas('toast', 'Правило создано. Состояние: сработало.');

        $rule = AlertRule::query()->firstOrFail();
        $this->assertSame($owner->getKey(), $rule->user_id);
        $this->assertSame('revenue', $rule->measure);
        $this->assertSame('<', $rule->operator);
        $this->assertSame(1000000.0, $rule->threshold);
        $this->assertSame('daily', $rule->schedule_kind);
        $this->assertSame('09:00', $rule->schedule_time);
        $this->assertSame(['in_app', 'mail'], $rule->channels);
        $this->assertSame(1440, $rule->cooldown_minutes);
        $this->assertSame('run_pivot_query', $rule->spec['tool']);
        $this->assertSame(
            ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => [], 'filters' => [
                ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин 5'],
                ['column' => 'category', 'operator' => 'eq', 'value' => 'Книга'],
            ], 'period' => 'yesterday'],
            $rule->spec['arguments'],
        );

        $this->assertCount(1, $this->tool->calls, 'Первая проверка сделана сразу.');
        $this->assertSame(['Книга'], $this->tool->calls[0]['categories'], 'И сразу под правами владельца.');
        $this->assertSame('triggered', $rule->last_state, 'Значение 5000 меньше порога 1 000 000.');
    }

    public function test_a_hourly_rule_needs_no_time_and_a_daily_one_does(): void
    {
        $owner = $this->userWithRole('marketer');

        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm(['schedule_kind' => 'hourly', 'schedule_time' => null]))->assertRedirect(route('alerts.index'));
        $this->assertNull(AlertRule::query()->firstOrFail()->schedule_time);

        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm(['schedule_kind' => 'daily', 'schedule_time' => null]))->assertSessionHasErrors('schedule_time');
        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm(['schedule_kind' => 'weekdays', 'schedule_time' => '25:99']))->assertSessionHasErrors('schedule_time');
        $this->assertSame(1, AlertRule::query()->count());
    }

    public function test_the_form_is_validated(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->actingAs($owner);

        $this->post(route('alerts.rules.store'), $this->ruleForm(['name' => '']))->assertSessionHasErrors('name');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['operator' => '~']))->assertSessionHasErrors('operator');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['threshold' => 'много']))->assertSessionHasErrors('threshold');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['threshold' => '']))->assertSessionHasErrors('threshold');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['channels' => []]))->assertSessionHasErrors('channels');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['channels' => ['sms']]))->assertSessionHasErrors('channels.0');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['measure' => 'sales:vanished']))->assertSessionHasErrors('measure');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['measure' => 'revenue']))->assertSessionHasErrors('measure');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['period' => 'next_decade']))->assertSessionHasErrors('measure');
        $this->post(route('alerts.rules.store'), $this->ruleForm(['cooldown_minutes' => 1]))->assertSessionHasErrors('cooldown_minutes');

        $this->assertSame(0, AlertRule::query()->count());
    }

    public function test_a_role_without_analytics_cannot_create_a_rule(): void
    {
        $this->actingAs($this->userWithRole('client'))->post(route('alerts.rules.store'), $this->ruleForm())->assertSessionHasErrors('measure');

        $this->assertSame(0, AlertRule::query()->count());
    }

    public function test_a_stock_rule_has_no_period(): void
    {
        $owner = $this->userWithRole('marketer');

        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm(['measure' => 'stock:quantity', 'period' => 'yesterday']))->assertRedirect(route('alerts.index'));

        $rule = AlertRule::query()->firstOrFail();
        $this->assertSame('stock', $rule->spec['arguments']['table']);
        $this->assertArrayNotHasKey('period', $rule->spec['arguments']);
    }

    public function test_a_rule_whose_first_check_fails_is_still_created_and_shows_unverified(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->useTool(static fn (): array => ScriptedPivotTool::outage());

        $this->actingAs($owner)->post(route('alerts.rules.store'), $this->ruleForm())
            ->assertRedirect(route('alerts.index'))
            ->assertSessionHas('toast', 'Правило создано. Состояние: не проверено.');

        $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->assertSee('Не проверено');
    }

    public function test_a_client_sees_the_page_with_an_explanation_and_without_the_create_buttons(): void
    {
        $this->actingAs($this->userWithRole('client'))->get(route('alerts.index'))
            ->assertOk()
            ->assertSee('Ваша роль не открывает аналитику продаж')
            ->assertDontSee('Новое правило')
            ->assertDontSee('Новый отчёт');
    }

    // ---------------------------------------------------------------- вкладки, фильтры, группы событий

    public function test_the_page_opens_on_the_requested_tab_and_ignores_a_made_up_one(): void
    {
        $owner = $this->userWithRole('marketer');

        $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->assertViewHas('tab', 'rules')->assertViewHas('tabForced', false);
        $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'events']))->assertViewHas('tab', 'events')->assertViewHas('tabForced', true);
        $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'reports']))->assertViewHas('tab', 'reports');
        $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'bogus']))->assertViewHas('tab', 'rules')->assertViewHas('tabForced', false);
    }

    public function test_every_action_returns_to_the_tab_it_was_made_on(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner, ['threshold' => 100]);
        $event = AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey()]);
        $this->actingAs($owner);

        $this->post(route('alerts.rules.toggle', $rule))->assertSessionHas('tab', 'rules');
        $this->post(route('alerts.rules.check', $rule))->assertSessionHas('tab', 'rules');
        $this->post(route('alerts.reports.toggle', $report))->assertSessionHas('tab', 'reports');
        $this->post(route('alerts.events.read', $event))->assertSessionHas('tab', 'events');
        $this->post(route('alerts.events.read-all'))->assertSessionHas('tab', 'events');

        $this->post(route('alerts.reports.toggle', $report));
        $this->get(route('alerts.index'))->assertViewHas('tab', 'reports');

        $this->delete(route('alerts.reports.destroy', $report))->assertSessionHas('tab', 'reports');
        $this->delete(route('alerts.rules.destroy', $rule))->assertSessionHas('tab', 'rules');
    }

    public function test_a_rule_row_shows_state_value_threshold_and_the_distance_from_it(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->ruleOf($owner, ['name' => 'Выручка магазина', 'last_state' => 'triggered', 'last_value' => 42500, 'operator' => '<', 'threshold' => 50000, 'last_checked_at' => now()]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-state="triggered"', $html);
        $this->assertStringContainsString('dx-value-bad', $html, 'Сработавшее значение выделено.');
        $this->assertStringContainsString(e('< '.ResultTable::formatValue('revenue', 50000.0)), $html);
        $this->assertStringContainsString('На '.ResultTable::formatValue('revenue', 7500.0).' ниже порога', $html);
        $this->assertStringContainsString('Выручка · вчера', $html, 'Под названием — что и за какой период проверяется.');
    }

    public function test_the_filter_chips_count_rules_by_state_and_a_switched_off_rule_is_only_off(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->ruleOf($owner, ['name' => 'А1', 'last_state' => 'triggered']);
        $this->ruleOf($owner, ['name' => 'А2', 'last_state' => 'triggered']);
        $this->ruleOf($owner, ['name' => 'Б', 'last_state' => 'unverified', 'last_error' => 'Данные за вчера ещё не загружены.']);
        $this->ruleOf($owner, ['name' => 'В', 'last_state' => 'ok']);
        $this->ruleOf($owner, ['name' => 'Г', 'last_state' => 'triggered', 'is_active' => false]);
        $this->ruleOf($owner, ['name' => 'Д', 'last_state' => null]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        foreach (['all' => 6, 'triggered' => 2, 'unverified' => 1, 'ok' => 1, 'off' => 1, 'new' => 1] as $key => $count) {
            $this->assertMatchesRegularExpression('/data-dx-filter="'.$key.'".*?dx-filter-n">\s*'.$count.'\s*</s', $html, 'Фильтр «'.$key.'» считает '.$count.'.');
        }

        $this->assertSame(1, substr_count($html, 'data-state="off"'), 'Выключенное правило с прежним «сработало» — только «выключено».');
    }

    public function test_the_expanded_row_explains_every_state_in_words(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->ruleOf($owner, ['last_state' => 'unverified', 'last_error' => 'Данные за «вчера» ещё не загружены.']);
        $this->ruleOf($owner, ['last_state' => 'ok', 'last_value' => 60000, 'operator' => '<', 'threshold' => 50000]);
        $this->ruleOf($owner, ['last_state' => null]);
        $this->ruleOf($owner, ['is_active' => false, 'last_state' => 'ok']);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Данные за «вчера» ещё не загружены.', $html, 'У «не проверено» — причина, а не число.');
        $this->assertStringContainsString('Условие не выполнено: на '.ResultTable::formatValue('revenue', 10000.0).' выше порога', $html);
        $this->assertStringContainsString('Правило ещё не проверялось', $html);
        $this->assertStringContainsString('Правило выключено', $html);
        $this->assertStringContainsString('Проверить снова', $html);
    }

    public function test_every_switch_is_a_form_that_says_whether_it_is_on(): void
    {
        $owner = $this->userWithRole('marketer');
        $on = $this->ruleOf($owner, ['name' => 'Включённое']);
        $off = $this->ruleOf($owner, ['name' => 'Выключенное', 'is_active' => false]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('alerts.rules.toggle', $on).'"', $html);
        $this->assertMatchesRegularExpression('/role="switch" aria-checked="true" aria-label="Выключить правило «Включённое»"/', $html);
        $this->assertMatchesRegularExpression('/role="switch" aria-checked="false" aria-label="Включить правило «Выключенное»"/', $html);
        $this->assertStringContainsString(route('alerts.rules.toggle', $off), $html);
    }

    public function test_repeated_events_are_one_row_with_a_counter_and_are_read_together(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner);
        $repeats = AlertEvent::factory()->count(3)->create(['rule_id' => $rule->getKey(), 'message' => 'Выручка за прошлый месяц — 114 млн.']);
        $other = AlertEvent::factory()->unverified()->create(['rule_id' => $rule->getKey()]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'data-dx-event data-count='), 'Три одинаковых события — одна строка, ещё одна — другое.');
        $this->assertStringContainsString('data-count="3"', $html);
        $this->assertStringContainsString('× 3', $html);
        $this->assertStringContainsString('Прочитано (3)', $html);
        $this->assertStringContainsString('Показать все 3', $html);

        $this->post(route('alerts.events.read-many'), ['ids' => $repeats->pluck('id')->all()])->assertRedirect(route('alerts.index'))->assertSessionHas('tab', 'events');

        $this->assertSame(1, AlertEvent::unreadCountFor($owner), 'Прочитаны все три повтора, другое событие осталось.');
        $this->assertNull($other->refresh()->read_at);
    }

    public function test_marking_many_read_takes_no_foreign_event_and_marks_nothing_when_one_is_foreign(): void
    {
        $owner = $this->userWithRole('marketer');
        $stranger = $this->userWithRole('marketer');
        $mine = AlertEvent::factory()->create(['rule_id' => $this->ruleOf($owner)->getKey()]);
        $foreign = AlertEvent::factory()->create(['rule_id' => $this->ruleOf($stranger)->getKey()]);

        $this->actingAs($owner)->post(route('alerts.events.read-many'), ['ids' => [$mine->getKey(), $foreign->getKey()]])->assertNotFound();
        $this->actingAs($owner)->post(route('alerts.events.read-many'), ['ids' => [999999]])->assertNotFound();

        $this->assertNull($mine->refresh()->read_at, 'Один чужой номер — и ничего не отмечено.');
        $this->assertNull($foreign->refresh()->read_at);
    }

    public function test_marking_many_read_needs_a_list_of_numbers(): void
    {
        $owner = $this->userWithRole('marketer');

        $this->actingAs($owner)->post(route('alerts.events.read-many'), [])->assertSessionHasErrors('ids');
        $this->actingAs($owner)->post(route('alerts.events.read-many'), ['ids' => ['abc']])->assertSessionHasErrors('ids.0');
        $this->actingAs($owner)->post(route('alerts.events.read-many'), ['ids' => range(1, 501)])->assertSessionHasErrors('ids');
    }

    public function test_the_read_button_in_a_rule_row_carries_the_unread_events_of_that_rule_only(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner, ['name' => 'Своё правило']);
        $otherRule = $this->ruleOf($owner, ['name' => 'Другое правило']);
        $mine = AlertEvent::factory()->count(2)->create(['rule_id' => $rule->getKey()]);
        $readAlready = AlertEvent::factory()->read()->create(['rule_id' => $rule->getKey()]);
        $elsewhere = AlertEvent::factory()->create(['rule_id' => $otherRule->getKey()]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->getContent();

        foreach ($mine as $event) {
            $this->assertStringContainsString('name="ids[]" value="'.$event->getKey().'"', $html);
        }

        $this->assertStringContainsString('name="return_tab" value="rules"', $html);

        $this->post(route('alerts.events.read-many'), ['ids' => $mine->pluck('id')->all(), 'return_tab' => 'rules'])->assertSessionHas('tab', 'rules');
        $this->assertSame(1, AlertEvent::unreadCountFor($owner), 'Событие другого правила осталось непрочитанным.');
        $this->assertNull($elsewhere->refresh()->read_at);
        $this->assertNotNull($readAlready->refresh()->read_at);
    }

    public function test_the_bell_opens_the_events_tab_only_when_something_is_unread(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner);

        $quiet = $this->actingAs($owner)->get(route('dashboards.index'))->getContent();
        $this->assertStringContainsString('href="'.route('alerts.index').'"', $quiet);

        AlertEvent::factory()->create(['rule_id' => $rule->getKey()]);
        $busy = $this->actingAs($owner)->get(route('dashboards.index'))->getContent();
        $this->assertStringContainsString('href="'.route('alerts.index', ['tab' => 'events']).'"', $busy);
    }

    public function test_the_reports_tab_lists_each_report_with_its_schedule_switch_and_actions(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey(), 'name' => 'Выручка по категориям за вчера']);
        ScheduledReport::factory()->weekly(1, '07:30')->create(['user_id' => $owner->getKey(), 'name' => 'Недельный итог', 'is_active' => false]);

        $html = $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'reports']))->assertOk()->getContent();

        $this->assertStringContainsString('Ежедневно, 08:00', $html);
        $this->assertStringContainsString('По понедельникам, 07:30', $html);
        $this->assertStringContainsString('Ещё не запускался', $html);
        $this->assertStringContainsString('action="'.route('alerts.reports.run', $report).'"', $html);
        $this->assertStringContainsString('action="'.route('alerts.reports.destroy', $report).'"', $html);
        $this->assertStringContainsString('href="'.route('alerts.reports.create').'"', $html);
        $this->assertMatchesRegularExpression('/aria-checked="false" aria-label="Включить отчёт «Недельный итог»"/', $html);
    }

    // ---------------------------------------------------------------- готовые отчёты на колокольчике

    private function noticeOf(ScheduledReport $report, array $overrides = []): ScheduledReportRun
    {
        return ScheduledReportRun::factory()->create($overrides + [
            'report_id' => $report->getKey(), 'notify' => true, 'read_at' => null, 'rows_count' => 12,
            'result' => ['period' => 'прошлый месяц', 'columns' => [], 'rows' => [], 'notes' => [], 'stale' => false],
        ]);
    }

    public function test_a_finished_report_is_in_the_events_feed_with_a_link_and_counts_on_the_bell(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey(), 'name' => 'Динамика продаж по дням недели']);
        $run = $this->noticeOf($report);
        AlertEvent::factory()->create(['rule_id' => $this->ruleOf($owner)->getKey()]);

        $html = $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'events']))->assertOk()->getContent();

        $this->assertStringContainsString('Динамика продаж по дням недели', $html);
        $this->assertStringContainsString('Отчёт готов', $html);
        $this->assertStringContainsString('Строк в отчёте: 12 · период: прошлый месяц', $html);
        $this->assertStringContainsString('href="'.e(route('alerts.reports.show', ['report' => $report->getKey(), 'run' => $run->getKey()])).'"', $html);
        $this->assertMatchesRegularExpression('/data-dx-unread>\s*2\s*</', $html, 'Вкладка считает и событие правила, и отчёт.');
        $this->assertMatchesRegularExpression('/data-alerts-bell-count[^>]*>\s*2\s*</', $html);
    }

    public function test_the_read_button_of_a_report_notice_marks_it_and_a_foreign_one_is_404(): void
    {
        $owner = $this->userWithRole('marketer');
        $stranger = $this->userWithRole('marketer');
        $run = $this->noticeOf(ScheduledReport::factory()->create(['user_id' => $owner->getKey()]));

        $this->actingAs($stranger)->post(route('alerts.reports.runs.read', $run))->assertNotFound();
        $this->assertNull($run->refresh()->read_at);

        $this->actingAs($owner)->post(route('alerts.reports.runs.read', $run))->assertRedirect(route('alerts.index'))->assertSessionHas('tab', 'events');
        $this->assertNotNull($run->refresh()->read_at);
        $this->assertSame(0, Notices::unreadCountFor($owner));

        $html = $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'events']))->getContent();
        $this->assertStringContainsString('data-dx-notice', $html, 'Прочитанное уведомление остаётся в «Прочитанных».');
        $this->assertStringNotContainsString('action="'.route('alerts.reports.runs.read', $run).'"', $html, 'И кнопки «Прочитано» у него уже нет.');
    }

    public function test_mark_all_read_takes_the_report_notices_too(): void
    {
        $owner = $this->userWithRole('marketer');
        $stranger = $this->userWithRole('marketer');
        $mine = $this->noticeOf(ScheduledReport::factory()->create(['user_id' => $owner->getKey()]));
        $foreign = $this->noticeOf(ScheduledReport::factory()->create(['user_id' => $stranger->getKey()]));

        $this->actingAs($owner)->post(route('alerts.events.read-all'))->assertSessionHas('tab', 'events');

        $this->assertNotNull($mine->refresh()->read_at);
        $this->assertNull($foreign->refresh()->read_at, 'Чужие уведомления не трогаются.');
    }

    public function test_a_failed_report_notice_does_not_pass_for_a_ready_report(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey()]);
        $this->noticeOf($report, ['status' => 'unverified', 'rows_count' => null, 'result' => null, 'error' => 'Источник данных недоступен.']);

        $html = $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'events']))->getContent();

        $this->assertStringContainsString('Отчёт построить не удалось: Источник данных недоступен.', $html);
        $this->assertStringContainsString('Это не значит, что данных нет.', $html);
        $this->assertStringNotContainsString('Отчёт готов', $html);
    }

    public function test_runs_without_the_notice_flag_stay_out_of_the_feed(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey(), 'name' => 'Тихий отчёт']);
        $this->noticeOf($report, ['notify' => false]);

        $html = $this->actingAs($owner)->get(route('alerts.index', ['tab' => 'events']))->getContent();

        $this->assertStringNotContainsString('data-dx-notice', $html);
        $this->assertSame(0, Notices::unreadCountFor($owner));
    }

    // ---------------------------------------------------------------- почта

    public function test_new_rules_and_reports_are_offered_with_the_mail_channel_on_and_the_address_named(): void
    {
        $owner = $this->userWithRole('marketer');

        foreach (['alerts.rules.create', 'alerts.reports.create'] as $route) {
            $html = $this->actingAs($owner)->get(route($route))->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/name="channels\[\]" value="in_app"\s+checked/', $html);
            $this->assertMatchesRegularExpression('/name="channels\[\]" value="mail"\s+checked/', $html, 'Почта включена по умолчанию.');
            $this->assertStringContainsString('Письмо придёт на почту, с которой вы зарегистрированы: <strong>'.e($owner->email).'</strong>', $html);
        }
    }

    public function test_the_forms_warn_when_the_mail_server_is_not_configured(): void
    {
        $owner = $this->userWithRole('marketer');

        config(['mail.default' => 'log']);
        $this->actingAs($owner)->get(route('alerts.rules.create'))->assertSee('Почтовый сервер приложения пока не настроен');

        config(['mail.mailers.smtp' => ['transport' => 'smtp'], 'mail.default' => 'smtp']);
        $this->actingAs($owner)->get(route('alerts.rules.create'))->assertDontSee('Почтовый сервер приложения пока не настроен');
    }

    public function test_the_page_warns_about_mail_only_when_a_rule_or_report_wants_mail_and_nothing_can_be_delivered(): void
    {
        $owner = $this->userWithRole('marketer');
        config(['mail.default' => 'log']);

        $this->ruleOf($owner, ['channels' => ['in_app']]);
        $this->actingAs($owner)->get(route('alerts.index'))->assertOk()->assertDontSee('Почтовый сервер приложения не настроен');

        $this->ruleOf($owner, ['channels' => ['in_app', 'mail']]);
        $this->actingAs($owner)->get(route('alerts.index'))->assertSee('Почтовый сервер приложения не настроен');

        config(['mail.mailers.smtp' => ['transport' => 'smtp'], 'mail.default' => 'smtp']);
        $this->actingAs($owner)->get(route('alerts.index'))->assertDontSee('Почтовый сервер приложения не настроен');
    }

    public function test_the_mail_switch_of_a_rule_adds_and_removes_the_channel_but_never_leaves_none(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->ruleOf($owner, ['channels' => ['in_app']]);
        $this->actingAs($owner);

        $this->post(route('alerts.rules.mail', $rule))->assertRedirect(route('alerts.index'))->assertSessionHas('tab', 'rules')
            ->assertSessionHas('toast', 'Теперь уведомления приходят и на почту '.$owner->email.'.');
        $this->assertSame(['in_app', 'mail'], $rule->refresh()->channels);

        $this->post(route('alerts.rules.mail', $rule))->assertSessionHas('toast', 'Письма больше не приходят: только в приложении.');
        $this->assertSame(['in_app'], $rule->refresh()->channels);

        $mailOnly = $this->ruleOf($owner, ['channels' => ['mail']]);
        $this->post(route('alerts.rules.mail', $mailOnly));
        $this->assertSame(['in_app'], $mailOnly->refresh()->channels, 'Выключив почту у правила «только почта», остаётся «в приложении»: канал нужен всегда.');
    }

    public function test_the_mail_switch_of_a_report_works_the_same_way_and_a_foreign_one_is_404(): void
    {
        $owner = $this->userWithRole('marketer');
        $report = ScheduledReport::factory()->create(['user_id' => $owner->getKey(), 'channels' => ['in_app']]);

        $this->actingAs($this->userWithRole('marketer'))->post(route('alerts.reports.mail', $report))->assertNotFound();
        $this->post(route('alerts.rules.mail', $this->ruleOf($owner)))->assertNotFound();
        $this->assertSame(['in_app'], $report->refresh()->channels);

        $this->actingAs($owner)->post(route('alerts.reports.mail', $report))->assertSessionHas('tab', 'reports');
        $this->assertSame(['in_app', 'mail'], $report->refresh()->channels);
        $this->post(route('alerts.reports.mail', $report));
        $this->assertSame(['in_app'], $report->refresh()->channels);
    }

    public function test_the_row_menu_offers_the_opposite_of_the_current_mail_setting(): void
    {
        $owner = $this->userWithRole('marketer');
        $this->ruleOf($owner, ['name' => 'С почтой', 'channels' => ['in_app', 'mail']]);
        $this->ruleOf($owner, ['name' => 'Без почты', 'channels' => ['in_app']]);

        $html = $this->actingAs($owner)->get(route('alerts.index'))->getContent();

        $this->assertSame(1, substr_count($html, 'Не присылать на почту'));
        $this->assertSame(1, substr_count($html, 'Присылать на почту'));
    }
}
