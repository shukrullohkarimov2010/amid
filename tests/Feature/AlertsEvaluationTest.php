<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\AlertTriggeredMail;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\User;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\MailDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Проверка правила оповещения: посчитать под правами владельца, сравнить с порогом, записать состояние и событие.
 *
 * Три исхода строго раздельны: «ок», «сработало», «не проверено». Сбой источника, закрытые данные и пустой период —
 * это «не проверено»: ни «ок», ни «сработало» по ним не выводится.
 */
final class AlertsEvaluationTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(static fn (): array => ScriptedPivotTool::scalar(500.0));
        Mail::fake();
        // В тестах драйвер почты «array», который письма не доставляет; доставку проверяют отдельные тесты.
        config(['mail.default' => 'smtp']);
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    private function evaluator(): AlertEvaluator
    {
        return $this->app->make(AlertEvaluator::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(User $owner, array $overrides = []): AlertRule
    {
        return AlertRule::factory()->create($overrides + ['user_id' => $owner->getKey(), 'created_at' => '2026-12-17 00:00:00']);
    }

    // ---------------------------------------------------------------- «сработало» и «ок»

    public function test_a_value_beyond_the_threshold_triggers_an_event_and_a_mail_to_the_owner(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner);

        $event = $this->evaluator()->check($rule);

        $this->assertNotNull($event);
        $this->assertSame('triggered', $event->state);
        $this->assertSame(500.0, $event->value);
        $this->assertStringContainsString('Выручка за вчера — 500,00', $event->message);
        $this->assertStringContainsString('Сработало условие «меньше 1 000,00»', $event->message);
        $this->assertNull($event->read_at, 'Канал «в приложении» включён: событие непрочитано.');

        $rule->refresh();
        $this->assertSame('triggered', $rule->last_state);
        $this->assertSame('triggered', $rule->last_known_state);
        $this->assertSame(500.0, $rule->last_value);
        $this->assertNotNull($rule->last_checked_at);

        Mail::assertSent(AlertTriggeredMail::class, 1);
        Mail::assertSent(AlertTriggeredMail::class, fn (AlertTriggeredMail $mail): bool => $mail->hasTo($owner->email));
        $this->assertNotNull($event->refresh()->mail_sent_at);
        $this->assertNull($event->mail_error);
    }

    public function test_a_value_within_the_norm_is_ok_without_an_event_or_a_mail(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['threshold' => 100]);

        $event = $this->evaluator()->check($rule);

        $this->assertNull($event);
        $rule->refresh();
        $this->assertSame('ok', $rule->last_state);
        $this->assertSame(500.0, $rule->last_value);
        $this->assertSame(0, AlertEvent::query()->count());
        Mail::assertNothingSent();
    }

    /**
     * @return array<string, array{string, float, bool}>
     */
    public static function comparisons(): array
    {
        return [
            '< меньше' => ['<', 600.0, true],
            '< равно не срабатывает' => ['<', 500.0, false],
            '<= равно' => ['<=', 500.0, true],
            '<= больше не срабатывает' => ['<=', 499.0, false],
            '> больше' => ['>', 499.0, true],
            '> равно не срабатывает' => ['>', 500.0, false],
            '>= равно' => ['>=', 500.0, true],
            '>= меньше не срабатывает' => ['>=', 501.0, false],
            '= равно' => ['=', 500.0, true],
            '= не равно' => ['=', 500.01, false],
            '!= не равно' => ['!=', 501.0, true],
            '!= равно' => ['!=', 500.0, false],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_every_operator_compares_as_written(string $operator, float $threshold, bool $triggers): void
    {
        $rule = $this->rule($this->userWithRole('marketer'), ['operator' => $operator, 'threshold' => $threshold]);

        $this->evaluator()->check($rule);

        $this->assertSame($triggers ? 'triggered' : 'ok', $rule->refresh()->last_state);
    }

    // ---------------------------------------------------------------- повторы и cooldown

    public function test_a_still_triggered_rule_does_not_repeat_the_event_within_the_cooldown(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['cooldown_minutes' => 60]);

        $this->assertNotNull($this->evaluator()->check($rule));

        Carbon::setTestNow('2026-12-18 11:00:00');
        $this->assertNull($this->evaluator()->check($rule->refresh()), 'Через 30 минут повторять нечего.');

        Carbon::setTestNow('2026-12-18 11:29:00');
        $this->assertNull($this->evaluator()->check($rule->refresh()));

        $this->assertSame(1, AlertEvent::query()->count());
        Mail::assertSent(AlertTriggeredMail::class, 1);
        $this->assertSame('triggered', $rule->refresh()->last_state, 'Состояние обновляется, событие — нет.');
    }

    public function test_after_the_cooldown_a_persisting_breach_is_reported_again(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['cooldown_minutes' => 60]);

        $this->evaluator()->check($rule);
        Carbon::setTestNow('2026-12-18 11:31:00');

        $this->assertNotNull($this->evaluator()->check($rule->refresh()), 'Час прошёл: напоминание.');
        $this->assertSame(2, AlertEvent::query()->count());
        Mail::assertSent(AlertTriggeredMail::class, 2);
    }

    public function test_returning_to_normal_and_breaching_again_is_reported_at_once_even_within_the_cooldown(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['cooldown_minutes' => 1440]);
        $value = 500.0;
        $this->useTool(function () use (&$value): array {
            return ScriptedPivotTool::scalar($value);
        });

        $this->evaluator()->check($rule);

        Carbon::setTestNow('2026-12-18 10:45:00');
        $value = 2000.0;
        $this->assertNull($this->evaluator()->check($rule->refresh()));
        $this->assertSame('ok', $rule->refresh()->last_state);

        Carbon::setTestNow('2026-12-18 11:00:00');
        $value = 300.0;
        $second = $this->evaluator()->check($rule->refresh());

        $this->assertNotNull($second, 'Состояние вернулось в норму и снова вышло — новый эпизод, суточная пауза его не гасит.');
        $this->assertSame(2, AlertEvent::query()->count());
    }

    // ---------------------------------------------------------------- «не проверено»

    public function test_a_source_outage_is_unverified_and_recorded_once_without_ok_or_triggered(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner);
        $this->useTool(static fn (): array => ScriptedPivotTool::outage());

        $event = $this->evaluator()->check($rule);

        $rule->refresh();
        $this->assertSame('unverified', $rule->last_state);
        $this->assertNull($rule->last_known_state, 'Достоверного состояния нет.');
        $this->assertNull($rule->last_value, 'Значения нет — не ноль.');
        $this->assertNotNull($rule->last_error);
        $this->assertNotNull($event);
        $this->assertSame('unverified', $event->state);
        $this->assertNull($event->value);
        $this->assertStringContainsString('проверить не удалось', $event->message);
        $this->assertStringContainsString('состояние неизвестно', $event->message);
        Mail::assertNothingSent();

        Carbon::setTestNow('2026-12-18 10:50:00');
        $this->assertNull($this->evaluator()->check($rule->refresh()), 'Повторный сбой не плодит событий.');
        $this->assertSame(1, AlertEvent::query()->count());
        $this->assertSame('unverified', $rule->refresh()->last_state);
    }

    public function test_the_rule_recovers_from_unverified_to_ok(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'), ['threshold' => 100]);
        $this->useTool(static fn (): array => ScriptedPivotTool::failure('data_source_unavailable'));
        $this->evaluator()->check($rule);
        $this->assertSame('unverified', $rule->refresh()->last_state);

        $this->useTool(static fn (): array => ScriptedPivotTool::scalar(500.0));
        Carbon::setTestNow('2026-12-18 11:00:00');
        $this->evaluator()->check($rule->refresh());

        $rule->refresh();
        $this->assertSame('ok', $rule->last_state);
        $this->assertNull($rule->last_error);
        $this->assertSame(500.0, $rule->last_value);
    }

    public function test_an_outage_in_the_middle_of_an_episode_does_not_start_a_new_one(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['cooldown_minutes' => 1440]);
        $mode = 'breach';
        $this->useTool(function () use (&$mode): array {
            return $mode === 'outage' ? ScriptedPivotTool::outage() : ScriptedPivotTool::scalar(500.0);
        });

        $this->evaluator()->check($rule);   // сработало

        $mode = 'outage';
        Carbon::setTestNow('2026-12-18 10:45:00');
        $this->evaluator()->check($rule->refresh());   // не проверено (одно событие «не проверено»)

        $mode = 'breach';
        Carbon::setTestNow('2026-12-18 11:00:00');
        $this->evaluator()->check($rule->refresh());   // снова сработало — тот же эпизод

        $this->assertSame(1, AlertEvent::query()->where('state', 'triggered')->count(), 'Сбой источника эпизод не прерывал.');
        $this->assertSame(1, AlertEvent::query()->where('state', 'unverified')->count());
        Mail::assertSent(AlertTriggeredMail::class, 1);
    }

    public function test_an_empty_result_is_unverified_not_ok_and_not_triggered_as_a_zero(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'), ['operator' => '<', 'threshold' => 1000]);
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory([], ['dimensions' => []]));

        $event = $this->evaluator()->check($rule);

        $rule->refresh();
        $this->assertSame('unverified', $rule->last_state, 'Пустой результат не равен нулю: «0 < 1000» не выводится.');
        $this->assertNull($rule->last_value);
        $this->assertSame('unverified', $event?->state);
        $this->assertStringContainsString('за период данных в витрине нет', $rule->last_error ?? '');
        Mail::assertNothingSent();
    }

    public function test_a_period_not_yet_loaded_is_unverified(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'));
        $this->useTool(static fn (): array => ['success' => true, 'data' => [
            'no_data_for_period' => true,
            'data_last_available_date' => '2026-12-04',
            'latest_loaded_period' => ['rows' => [['revenue' => 1.0]]],
        ]]);

        $this->evaluator()->check($rule);

        $this->assertSame('unverified', $rule->refresh()->last_state);
        $this->assertNull($rule->last_value);
        $this->assertSame(0, AlertEvent::query()->where('state', 'triggered')->count());
    }

    /**
     * Настоящий инструмент на «вчера», когда выгрузка кончилась раньше, не отвечает «данных нет», а считает последний
     * загруженный день и помечает окно как сдвинутое. Порог правила относится к «вчера», поэтому ни «ок», ни «сработало»
     * по такому числу сказать нельзя (найдено в браузерной проверке: правило показывало «Ок» по числу за 10 декабря).
     */
    public function test_a_window_the_tool_shifted_to_other_days_is_unverified_not_ok_and_not_triggered(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'));
        $this->useTool(static fn (): array => ScriptedPivotTool::scalar(2136265.94, 'revenue', [
            'data_last_available_date' => '2026-12-10',
            'period' => ['start' => '2026-12-10', 'end' => '2026-12-10', 'label' => 'вчера по загруженным данным (по 2026-12-10)', 'days' => 1, 'shifted' => true, 'requested_label' => 'вчера', 'shift_days' => 6],
        ]));

        $this->evaluator()->check($rule);

        $rule->refresh();
        $this->assertSame('unverified', $rule->last_state);
        $this->assertNull($rule->last_value);
        $this->assertStringContainsString('данные за период «вчера» ещё не загружены', (string) $rule->last_error);
        $this->assertStringContainsString('10.12.2026', (string) $rule->last_error);
        $this->assertSame(0, AlertEvent::query()->where('state', 'triggered')->count());
    }

    public function test_an_unshifted_window_is_compared_as_before(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'));
        $this->useTool(static fn (): array => ScriptedPivotTool::scalar(500.0, 'revenue', [
            'period' => ['start' => '2026-12-17', 'end' => '2026-12-17', 'label' => 'вчера', 'days' => 1, 'shifted' => false],
        ]));

        $this->evaluator()->check($rule);

        $this->assertNotSame('unverified', $rule->refresh()->last_state);
    }

    public function test_the_owner_losing_access_makes_the_rule_unverified_and_the_tool_is_not_called(): void
    {
        $owner = $this->userWithRole('client');
        $rule = $this->rule($owner);

        $this->evaluator()->check($rule);

        $rule->refresh();
        $this->assertSame('unverified', $rule->last_state);
        $this->assertStringContainsString('больше не открыты', $rule->last_error ?? '');
        $this->assertSame([], $this->tool->calls);
    }

    public function test_a_rule_that_compares_a_breakdown_is_unverified(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'));
        $this->useTool(static fn (): array => ScriptedPivotTool::byCategory());

        $this->evaluator()->check($rule);

        $this->assertSame('unverified', $rule->refresh()->last_state);
        $this->assertStringContainsString('одно число', $rule->last_error ?? '');
    }

    // ---------------------------------------------------------------- права владельца

    public function test_the_rule_is_calculated_under_the_owners_categories(): void
    {
        $owner = $this->userWithRole('category-manager', 'Книга');
        $rule = $this->rule($owner);

        $this->evaluator()->check($rule);

        $this->assertCount(1, $this->tool->calls);
        $this->assertSame($owner->getKey(), $this->tool->calls[0]['user_id']);
        $this->assertSame(['Книга'], $this->tool->calls[0]['categories'], 'Область владельца поставлена на расчёт правила.');
    }

    public function test_an_owner_without_categories_gets_unverified_not_a_zero(): void
    {
        $owner = $this->userWithRole('category-manager');
        $rule = $this->rule($owner);
        $this->useTool(static fn (array $arguments, ?array $categories): array => $categories === []
            ? ScriptedPivotTool::failure('no_categories', 'Данные не открыты.')
            : ScriptedPivotTool::scalar(500.0));

        $this->evaluator()->check($rule);

        $this->assertSame('unverified', $rule->refresh()->last_state);
        $this->assertNull($rule->last_value);
    }

    // ---------------------------------------------------------------- устаревшие данные

    public function test_stale_data_is_marked_in_the_event_and_in_the_mail(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner);
        $this->useTool(static fn (): array => ScriptedPivotTool::scalar(500.0, 'revenue', ['data_lag_days' => 4, 'data_last_available_date' => '2026-12-14']));

        $event = $this->evaluator()->check($rule);

        $this->assertTrue($event->data_stale);
        $this->assertSame('2026-12-14', $event->data_last_date?->toDateString());
        $this->assertStringContainsString('Витрина отстаёт: последние данные за 14.12.2026', $event->message);

        Mail::assertSent(AlertTriggeredMail::class, function (AlertTriggeredMail $mail): bool {
            return str_contains((string) $mail->envelope()->subject, 'данные устарели')
                && str_contains($mail->render(), 'могут быть устаревшими или неполными');
        });
    }

    public function test_fresh_data_is_not_marked(): void
    {
        $event = $this->evaluator()->check($this->rule($this->userWithRole('marketer')));

        $this->assertFalse($event->data_stale);
    }

    // ---------------------------------------------------------------- письмо и каналы

    public function test_the_alert_mail_shows_the_check_time_in_the_company_time_zone(): void
    {
        config(['one-c.sqlserver.timezone' => 'Asia/Dushanbe']);
        $rule = $this->rule($this->userWithRole('marketer'));
        $event = AlertEvent::factory()->create(['rule_id' => $rule->id, 'state' => 'triggered', 'value' => 500, 'triggered_at' => Carbon::parse('2026-12-18 09:03:00', 'UTC')]);

        $html = (new AlertTriggeredMail($event->load('rule')))->render();

        $this->assertStringContainsString('14:03', $html);
        $this->assertStringNotContainsString('09:03', $html);
    }

    public function test_a_mail_failure_is_recorded_and_the_in_app_event_stays(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Connection refused: smtp.example.test:587'));

        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner);

        $event = $this->evaluator()->check($rule);

        $this->assertNotNull($event, 'Сбой письма запуск не роняет.');
        $event->refresh();
        $this->assertSame('triggered', $event->state);
        $this->assertNull($event->mail_sent_at);
        $this->assertSame('Connection refused: smtp.example.test:587', $event->mail_error);
        $this->assertSame('triggered', $rule->refresh()->last_state);
        $this->assertSame(1, AlertEvent::unreadCountFor($owner), 'Событие в приложении создано и непрочитано.');
    }

    public function test_without_the_mail_channel_nothing_is_sent(): void
    {
        $rule = $this->rule($this->userWithRole('marketer'), ['channels' => ['in_app']]);

        $event = $this->evaluator()->check($rule);

        $this->assertNotNull($event);
        Mail::assertNothingSent();
        $this->assertNull($event->mail_sent_at);
        $this->assertNull($event->mail_error);
    }

    public function test_a_mail_only_rule_keeps_the_event_as_a_log_but_does_not_ring_the_bell(): void
    {
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner, ['channels' => ['mail']]);

        $event = $this->evaluator()->check($rule);

        $this->assertNotNull($event->read_at);
        $this->assertSame(0, AlertEvent::unreadCountFor($owner));
        Mail::assertSent(AlertTriggeredMail::class, 1);
    }

    public function test_the_mail_goes_only_to_the_owner_and_shows_the_numbers_and_the_how_obtained_line(): void
    {
        $owner = $this->userWithRole('marketer');
        $someoneElse = $this->userWithRole('admin');
        $rule = $this->rule($owner, ['name' => 'Выручка ниже плана']);

        $event = $this->evaluator()->check($rule);

        Mail::assertSent(AlertTriggeredMail::class, fn (AlertTriggeredMail $mail): bool => $mail->hasTo($owner->email) && ! $mail->hasTo($someoneElse->email));

        $html = (new AlertTriggeredMail($event->load('rule')))->render();
        $this->assertStringContainsString('Выручка ниже плана', $html);
        $this->assertStringContainsString('500,00', $html);
        $this->assertStringContainsString('меньше 1 000,00', $html);
        $this->assertStringContainsString('вчера', $html);
        $this->assertStringContainsString('Как получено', $html);
        $this->assertStringContainsString(route('alerts.index'), $html);
    }

    public function test_an_owner_without_an_email_is_noted_and_does_not_break_the_run(): void
    {
        $owner = $this->userWithRole('marketer');
        $owner->forceFill(['email' => ''])->save();
        $rule = $this->rule($owner);

        $event = $this->evaluator()->check($rule->refresh());

        $this->assertNotNull($event);
        $this->assertSame('У владельца правила не указана почта.', $event->refresh()->mail_error);
        Mail::assertNothingSent();
    }

    public function test_a_mail_that_only_went_to_the_log_is_not_called_sent(): void
    {
        config(['mail.default' => 'log']);
        $owner = $this->userWithRole('marketer');
        $rule = $this->rule($owner);

        $event = $this->evaluator()->check($rule);

        Mail::assertSent(AlertTriggeredMail::class, 1);
        $event->refresh();
        $this->assertNull($event->mail_sent_at, 'Через «log» письмо в ящик не попало — «отправлено» не пишем.');
        $this->assertSame(MailDelivery::NOT_CONFIGURED, $event->mail_error);
        $this->assertSame(1, AlertEvent::unreadCountFor($owner), 'Событие в приложении при этом есть.');
    }
}
