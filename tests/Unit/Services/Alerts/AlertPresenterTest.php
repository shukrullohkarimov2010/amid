<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Alerts;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Services\Alerts\AlertPresenter;
use App\Services\Dashboards\ResultTable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Слова таблицы правил: состояние, порог, «на сколько от порога», расписание — и сведение повторных событий в одну строку.
 */
final class AlertPresenterTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rule(array $overrides = []): AlertRule
    {
        return AlertRule::factory()->make($overrides + ['user_id' => 1, 'operator' => '<', 'threshold' => 50000.0, 'measure' => 'revenue', 'is_active' => true]);
    }

    public function test_the_state_key_puts_a_switched_off_rule_apart_from_its_last_state(): void
    {
        $this->assertSame('off', AlertPresenter::stateKey($this->rule(['is_active' => false, 'last_state' => 'triggered'])), 'Выключенное правило не проверяется: прежнее состояние устарело.');
        $this->assertSame('triggered', AlertPresenter::stateKey($this->rule(['last_state' => 'triggered'])));
        $this->assertSame('unverified', AlertPresenter::stateKey($this->rule(['last_state' => 'unverified'])));
        $this->assertSame('ok', AlertPresenter::stateKey($this->rule(['last_state' => 'ok'])));
        $this->assertSame('new', AlertPresenter::stateKey($this->rule(['last_state' => null])));
    }

    public function test_the_threshold_is_one_short_expression(): void
    {
        $money = ResultTable::formatValue('revenue', 50000.0);

        $this->assertSame('< '.$money, AlertPresenter::thresholdLabel($this->rule()));
        $this->assertSame('≤ '.$money, AlertPresenter::thresholdLabel($this->rule(['operator' => '<='])));
        $this->assertSame('≥ '.$money, AlertPresenter::thresholdLabel($this->rule(['operator' => '>='])));
        $this->assertSame('≠ '.$money, AlertPresenter::thresholdLabel($this->rule(['operator' => '!='])));
    }

    public function test_the_distance_is_told_by_the_difference_and_never_invented(): void
    {
        $below = ResultTable::formatValue('revenue', 7500.0);

        $this->assertSame('На '.$below.' ниже порога', AlertPresenter::distanceFromThreshold($this->rule(['last_value' => 42500.0])));
        $this->assertSame('На '.$below.' выше порога', AlertPresenter::distanceFromThreshold($this->rule(['last_value' => 57500.0])));
        $this->assertSame('Значение равно порогу', AlertPresenter::distanceFromThreshold($this->rule(['last_value' => 50000.0])));
        $this->assertNull(AlertPresenter::distanceFromThreshold($this->rule(['last_value' => null])), 'Нет значения — нет и расстояния.');
    }

    public function test_the_scope_names_the_measure_the_period_and_the_filters(): void
    {
        $rule = $this->rule(['spec' => ['tool' => 'run_pivot_query', 'arguments' => [
            'table' => 'sales', 'measures' => ['revenue'], 'period' => 'yesterday',
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 5'], ['column' => 'category', 'operator' => 'eq', 'value' => 'Молоко']],
        ]]]);

        $this->assertSame('Выручка · вчера · Магазин Амид- 5 · Молоко', AlertPresenter::ruleScope($rule));
        $this->assertSame('Выручка · вчера', AlertPresenter::ruleScope($this->rule()));
    }

    public function test_schedules_are_short_for_the_table(): void
    {
        $this->assertSame('Каждый час', AlertPresenter::scheduleShort($this->rule(['schedule_kind' => AlertRule::SCHEDULE_HOURLY, 'schedule_time' => null])));
        $this->assertSame('Ежедневно, 09:00', AlertPresenter::scheduleShort($this->rule(['schedule_kind' => AlertRule::SCHEDULE_DAILY, 'schedule_time' => '09:00'])));
        $this->assertSame('По будням, 08:30', AlertPresenter::scheduleShort($this->rule(['schedule_kind' => AlertRule::SCHEDULE_WEEKDAYS, 'schedule_time' => '08:30'])));

        $this->assertSame('Ежедневно, 08:00', AlertPresenter::reportScheduleShort(ScheduledReport::factory()->make(['user_id' => 1])));
        $this->assertSame('По средам, 07:15', AlertPresenter::reportScheduleShort(ScheduledReport::factory()->weekly(3, '07:15')->make(['user_id' => 1])));
    }

    public function test_identical_events_of_one_rule_become_one_group_with_a_counter(): void
    {
        $at = Carbon::parse('2026-12-19 10:00:00');
        $make = fn (int $id, int $rule, string $state, string $message, Carbon $when): AlertEvent => (new AlertEvent([
            'rule_id' => $rule, 'state' => $state, 'message' => $message, 'data_stale' => false, 'triggered_at' => $when,
        ]))->setAttribute('id', $id);

        $events = new Collection([
            $make(1, 7, 'triggered', 'Выручка — 114 млн', $at->copy()->subHours(2)),
            $make(2, 7, 'triggered', 'Выручка — 114 млн', $at),
            $make(3, 7, 'triggered', 'Выручка — 114 млн', $at->copy()->subHour()),
            $make(4, 7, 'unverified', 'Проверить не удалось', $at->copy()->subMinutes(10)),
            $make(5, 8, 'triggered', 'Выручка — 114 млн', $at->copy()->subMinutes(30)),
        ]);

        $groups = AlertPresenter::groupEvents($events);

        $this->assertCount(3, $groups, 'Другое состояние и другое правило — не повтор.');
        $this->assertSame([3, 1, 1], $groups->pluck('count')->all());
        $this->assertSame(2, $groups[0]['latest']->id, 'Группы — от новых к старым, в группе показано самое новое.');
        $this->assertSame([2, 3, 1], $groups[0]['events']->pluck('id')->all());
        $this->assertSame([4, 5], $groups->slice(1)->map(fn (array $group): int => $group['latest']->id)->values()->all());
    }
}
