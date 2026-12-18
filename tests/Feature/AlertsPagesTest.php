<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Models\User;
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
}
