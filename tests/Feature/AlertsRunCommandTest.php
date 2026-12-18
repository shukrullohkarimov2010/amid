<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\User;
use App\Services\Alerts\ScheduleSlots;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ScriptedPivotTool;
use Tests\Support\UsesScriptedPivot;
use Tests\TestCase;

/**
 * Команда `alerts:run`: проверяет только правила, которым подошло время, и безопасна к частым запускам.
 *
 * Идемпотентность держится на `last_checked_at`: правило проверяется, если после последней проверки наступило новое
 * место расписания (час, «09:00», будний день). Правило, созданное после места расписания, ждёт следующего.
 */
final class AlertsRunCommandTest extends TestCase
{
    use RefreshDatabase;
    use UsesScriptedPivot;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareScriptedPivot(static fn (): array => ScriptedPivotTool::scalar(5000.0));
        Mail::fake();
        $this->owner = $this->userWithRole('marketer');
    }

    protected function tearDown(): void
    {
        $this->releaseScriptedPivot();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(array $overrides = []): AlertRule
    {
        return AlertRule::factory()->create($overrides + ['user_id' => $this->owner->getKey(), 'created_at' => '2026-12-10 00:00:00']);
    }

    private function runCommand(string $at, string $arguments = ''): void
    {
        Carbon::setTestNow($at);
        $this->artisan(trim('alerts:run '.$arguments))->assertSuccessful();
    }

    public function test_an_hourly_rule_is_checked_once_per_hour(): void
    {
        $rule = $this->rule();

        $this->runCommand('2026-12-18 10:30:00');
        $this->assertCount(1, $this->tool->calls);

        $this->runCommand('2026-12-18 10:45:00');
        $this->runCommand('2026-12-18 10:59:00');
        $this->assertCount(1, $this->tool->calls, 'Повторный запуск в тот же час ничего не проверяет.');

        $this->runCommand('2026-12-18 11:00:00');
        $this->assertCount(2, $this->tool->calls);
        $this->assertSame('2026-12-18 11:00:00', $rule->refresh()->last_checked_at->format('Y-m-d H:i:s'));
    }

    public function test_the_output_says_what_happened(): void
    {
        $this->rule();
        $this->rule(['name' => 'Выключенное'])->forceFill(['is_active' => false])->save();
        Carbon::setTestNow('2026-12-18 10:30:00');

        $this->artisan('alerts:run')
            ->expectsOutputToContain('Проверено правил: 1 (сработало: 0, не проверено: 0), пропущено по расписанию: 0, сбоев: 0.')
            ->assertSuccessful();
    }

    public function test_a_daily_rule_waits_for_its_time_and_then_runs_once_a_day(): void
    {
        $this->rule(['schedule_kind' => 'daily', 'schedule_time' => '09:00', 'created_at' => '2026-12-17 00:00:00']);

        $this->runCommand('2026-12-18 08:59:00');
        $this->assertCount(1, $this->tool->calls, 'Вчерашнее место 09:00 после создания не пропущено: первая проверка наверстывается один раз.');

        $this->runCommand('2026-12-18 09:00:00');
        $this->assertCount(2, $this->tool->calls, 'Наступило сегодняшнее 09:00.');

        $this->runCommand('2026-12-18 09:15:00');
        $this->runCommand('2026-12-18 23:59:00');
        $this->assertCount(2, $this->tool->calls, 'В тот же день повторно не проверяется.');

        $this->runCommand('2026-12-19 08:59:00');
        $this->assertCount(2, $this->tool->calls);

        $this->runCommand('2026-12-19 09:00:00');
        $this->assertCount(3, $this->tool->calls);
    }

    public function test_a_rule_created_after_todays_slot_waits_for_tomorrow(): void
    {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $this->rule(['schedule_kind' => 'daily', 'schedule_time' => '09:00', 'created_at' => '2026-12-18 10:00:00']);

        $this->runCommand('2026-12-18 10:30:00');
        $this->runCommand('2026-12-18 23:00:00');
        $this->assertCount(0, $this->tool->calls, 'Прошлое до создания правила не наверстывается.');

        $this->runCommand('2026-12-19 09:00:00');
        $this->assertCount(1, $this->tool->calls);
    }

    public function test_a_missed_day_is_caught_up_once_and_not_in_a_pile(): void
    {
        $rule = $this->rule(['schedule_kind' => 'daily', 'schedule_time' => '09:00', 'last_checked_at' => '2026-12-14 09:00:00']);

        $this->runCommand('2026-12-18 12:00:00');
        $this->runCommand('2026-12-18 12:15:00');

        $this->assertCount(1, $this->tool->calls, 'Сервер лежал четыре дня: проверка одна, а не четыре.');
        $this->assertSame('2026-12-18 12:00:00', $rule->refresh()->last_checked_at->format('Y-m-d H:i:s'));
    }

    public function test_a_weekday_rule_skips_the_weekend_and_resumes_on_monday(): void
    {
        $this->rule(['schedule_kind' => 'weekdays', 'schedule_time' => '09:00']);

        $this->runCommand('2026-12-18 10:30:00');   // пятница
        $this->assertCount(1, $this->tool->calls);

        $this->runCommand('2026-12-19 12:00:00');   // суббота
        $this->runCommand('2026-12-20 12:00:00');   // воскресенье
        $this->assertCount(1, $this->tool->calls, 'В выходные «по будням» не проверяется.');

        $this->runCommand('2026-12-21 08:59:00');   // понедельник до 09:00
        $this->assertCount(1, $this->tool->calls);

        $this->runCommand('2026-12-21 09:01:00');
        $this->assertCount(2, $this->tool->calls);
    }

    public function test_the_time_is_taken_in_the_business_timezone(): void
    {
        config(['one-c.sqlserver.timezone' => 'Asia/Dushanbe']);   // UTC+5
        $this->rule(['schedule_kind' => 'daily', 'schedule_time' => '09:00', 'last_checked_at' => '2026-12-17 04:00:00']);

        $this->runCommand('2026-12-18 03:59:00');   // 08:59 по Душанбе
        $this->assertCount(0, $this->tool->calls);

        $this->runCommand('2026-12-18 04:00:00');   // 09:00 по Душанбе
        $this->assertCount(1, $this->tool->calls);
    }

    public function test_inactive_rules_are_not_checked_but_force_and_rule_options_work(): void
    {
        $inactive = $this->rule(['name' => 'Выключенное', 'is_active' => false]);
        $active = $this->rule(['name' => 'Включённое', 'schedule_kind' => 'daily', 'schedule_time' => '09:00', 'last_checked_at' => '2026-12-18 09:30:00']);

        $this->runCommand('2026-12-18 10:30:00');
        $this->assertCount(0, $this->tool->calls, 'Выключенное не проверяется, а у включённого сегодня проверка уже была.');

        $this->runCommand('2026-12-18 10:30:00', '--force');
        $this->assertCount(1, $this->tool->calls, '--force проверяет независимо от расписания, но выключенные всё равно нет.');

        $this->runCommand('2026-12-18 10:31:00', '--rule='.$active->getKey().' --force');
        $this->assertCount(2, $this->tool->calls);

        $this->runCommand('2026-12-18 10:31:00', '--rule='.$inactive->getKey().' --force');
        $this->assertCount(2, $this->tool->calls);
    }

    public function test_a_rule_that_could_not_be_checked_is_retried_after_fifteen_minutes_not_next_day(): void
    {
        $outage = true;
        $this->useTool(function () use (&$outage): array {
            return $outage ? ScriptedPivotTool::outage() : ScriptedPivotTool::scalar(5000.0);
        });
        $rule = $this->rule(['schedule_kind' => 'daily', 'schedule_time' => '09:00', 'threshold' => 100, 'last_checked_at' => '2026-12-17 09:00:00']);

        $this->runCommand('2026-12-18 09:00:00');
        $this->assertSame('unverified', $rule->refresh()->last_state);
        $this->assertCount(1, $this->tool->calls);

        $this->runCommand('2026-12-18 09:10:00');
        $this->assertCount(1, $this->tool->calls, 'Десять минут — рано.');

        $outage = false;
        $this->runCommand('2026-12-18 09:15:00');
        $this->assertCount(2, $this->tool->calls);
        $this->assertSame('ok', $rule->refresh()->last_state);

        $this->runCommand('2026-12-18 09:45:00');
        $this->assertCount(2, $this->tool->calls, 'Проверено успешно: до завтра правило не трогается.');
    }

    public function test_a_triggered_rule_does_not_spam_events_across_runs(): void
    {
        $this->useTool(static fn (): array => ScriptedPivotTool::scalar(500.0));
        $this->rule(['cooldown_minutes' => 1440]);

        foreach (['10:30', '11:30', '12:30', '13:30'] as $time) {
            $this->runCommand('2026-12-18 '.$time.':00');
        }

        $this->assertCount(4, $this->tool->calls, 'Каждый час правило проверяется…');
        $this->assertSame(1, AlertEvent::query()->count(), '…но событие одно, пока не прошли сутки.');
    }

    public function test_the_failed_run_of_one_rule_does_not_stop_the_others(): void
    {
        $first = $this->rule(['name' => 'Первое']);
        $second = $this->rule(['name' => 'Второе']);
        $this->useTool(function (array $arguments, ?array $categories, ?User $user): array {
            static $calls = 0;
            $calls++;

            return $calls === 1 ? throw new \RuntimeException('Сломалось первое') : ScriptedPivotTool::scalar(5000.0);
        });

        $this->runCommand('2026-12-18 10:30:00');

        $this->assertSame('unverified', $first->refresh()->last_state, 'Сбой — это «не проверено», а не «ок».');
        $this->assertSame('ok', $second->refresh()->last_state);
    }

    public function test_the_schedule_has_the_commands(): void
    {
        $commands = collect($this->app->make(Schedule::class)->events())->map(fn ($event): string => (string) $event->command)->implode("\n");

        $this->assertStringContainsString('alerts:run', $commands);
        $this->assertStringContainsString('reports:run', $commands);
    }

    public function test_the_latest_slot_logic(): void
    {
        $now = Carbon::parse('2026-12-18 10:30:00');   // пятница
        $hourly = new AlertRule(['schedule_kind' => 'hourly']);
        $daily = new AlertRule(['schedule_kind' => 'daily', 'schedule_time' => '11:00']);
        $weekdays = new AlertRule(['schedule_kind' => 'weekdays', 'schedule_time' => '09:00']);

        $this->assertSame('2026-12-18 10:00:00', ScheduleSlots::latestForRule($hourly, $now)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-17 11:00:00', ScheduleSlots::latestForRule($daily, $now)->format('Y-m-d H:i:s'), '11:00 сегодня ещё не наступило — последнее место вчера.');
        $this->assertSame('2026-12-18 09:00:00', ScheduleSlots::latestForRule($weekdays, $now)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-18 09:00:00', ScheduleSlots::latestForRule($weekdays, Carbon::parse('2026-12-20 15:00:00'))->format('Y-m-d H:i:s'), 'В воскресенье последнее место — пятница.');
    }
}
