<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Dashboards\ResultTable;
use App\Services\Dashboards\WidgetSpec;
use App\Support\Measures;
use Illuminate\Support\Collection;

/**
 * Слова для страниц оповещений: расписание, условие и показатель правила — по-русски, из данных записи.
 */
final class AlertPresenter
{
    private const WEEKDAYS = [1 => 'понедельникам', 2 => 'вторникам', 3 => 'средам', 4 => 'четвергам', 5 => 'пятницам', 6 => 'субботам', 7 => 'воскресеньям'];

    /**
     * Расписание правила: «каждый час», «ежедневно в 09:00», «по будням в 09:00».
     */
    public static function ruleSchedule(AlertRule $rule): string
    {
        return match ($rule->schedule_kind) {
            AlertRule::SCHEDULE_HOURLY => 'каждый час',
            AlertRule::SCHEDULE_WEEKDAYS => 'по будням в '.$rule->schedule_time,
            default => 'ежедневно в '.$rule->schedule_time,
        };
    }

    /**
     * Расписание отчёта: «ежедневно в 08:00», «по понедельникам в 08:00», «1-го числа каждого месяца в 08:00».
     */
    public static function reportSchedule(ScheduledReport $report): string
    {
        return match ($report->frequency) {
            ScheduledReport::FREQUENCY_WEEKLY => 'по '.(self::WEEKDAYS[(int) ($report->weekday ?? 1)] ?? 'понедельникам').' в '.$report->run_time,
            ScheduledReport::FREQUENCY_MONTHLY => ((int) ($report->month_day ?? 1)).'-го числа каждого месяца в '.$report->run_time,
            default => 'ежедневно в '.$report->run_time,
        };
    }

    /**
     * Показатель правила словами схемы: «Выручка».
     */
    public static function measureLabel(AlertRule $rule): string
    {
        $table = (string) ($rule->spec['arguments']['table'] ?? AnalyticsSchema::TABLE_SALES);

        try {
            return (string) app(AnalyticsSchema::class)->measure($table, $rule->measure)['label'];
        } catch (\Throwable) {
            return Measures::TITLES[$rule->measure] ?? $rule->measure;
        }
    }

    /**
     * Что проверяется: «Выручка за вчера — меньше 1 000 сомони».
     */
    public static function ruleCondition(AlertRule $rule): string
    {
        return self::measureLabel($rule).' за '.WidgetSpec::afterFor(WidgetSpec::periodLabel((array) ($rule->spec['arguments'] ?? []))).' — '.AlertEvaluator::conditionText($rule);
    }

    /**
     * Значение последней проверки.
     */
    public static function lastValue(AlertRule $rule): string
    {
        return $rule->last_value === null ? '—' : ResultTable::formatValue($rule->measure, $rule->last_value);
    }

    /**
     * Состояние правила для фильтра и значка: off (выключено), triggered, unverified, ok или new (ещё не проверялось).
     * Выключенное правило — всегда off: по расписанию оно не проверяется, и его прежнее состояние устарело.
     */
    public static function stateKey(AlertRule $rule): string
    {
        if (! $rule->is_active) {
            return 'off';
        }

        return match ($rule->last_state) {
            AlertRule::STATE_TRIGGERED => 'triggered',
            AlertRule::STATE_UNVERIFIED => 'unverified',
            AlertRule::STATE_OK => 'ok',
            default => 'new',
        };
    }

    /**
     * Порог одним выражением: «< 50 000», «≥ 100».
     */
    public static function thresholdLabel(AlertRule $rule): string
    {
        $symbol = ['<' => '<', '<=' => '≤', '>' => '>', '>=' => '≥', '=' => '=', '!=' => '≠'][$rule->operator] ?? $rule->operator;

        return $symbol.' '.ResultTable::formatValue($rule->measure, (float) $rule->threshold);
    }

    /**
     * Что и где проверяется, без порога: «Выручка · вчера · Магазин Амид-5».
     */
    public static function ruleScope(AlertRule $rule): string
    {
        $arguments = (array) ($rule->spec['arguments'] ?? []);
        $parts = [self::measureLabel($rule), WidgetSpec::periodLabel($arguments)];

        foreach ((array) ($arguments['filters'] ?? []) as $filter) {
            if (is_array($filter) && is_string($filter['value'] ?? null) && $filter['value'] !== '') {
                $parts[] = $filter['value'];
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Расписание правила для таблицы: «Ежедневно, 09:00», «Каждый час», «По будням, 09:00».
     */
    public static function scheduleShort(AlertRule $rule): string
    {
        return match ($rule->schedule_kind) {
            AlertRule::SCHEDULE_HOURLY => 'Каждый час',
            AlertRule::SCHEDULE_WEEKDAYS => 'По будням, '.$rule->schedule_time,
            default => 'Ежедневно, '.$rule->schedule_time,
        };
    }

    /**
     * Расписание отчёта для таблицы: «Ежедневно, 08:00», «По понедельникам, 08:00».
     */
    public static function reportScheduleShort(ScheduledReport $report): string
    {
        $text = str_replace(' в ', ', ', self::reportSchedule($report));

        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * Насколько последнее значение далеко от порога: «На 7 500 ниже порога». Null — если значения нет.
     * Считается по разности, а не по оператору: так фраза верна для любого условия и не выдаёт больше, чем известно.
     */
    public static function distanceFromThreshold(AlertRule $rule): ?string
    {
        if ($rule->last_value === null) {
            return null;
        }

        $difference = (float) $rule->last_value - (float) $rule->threshold;

        if (abs($difference) < 0.005) {
            return 'Значение равно порогу';
        }

        return 'На '.ResultTable::formatValue($rule->measure, abs($difference)).($difference < 0 ? ' ниже порога' : ' выше порога');
    }

    /**
     * Одинаковые события правила сводятся в одну строку: то же правило, состояние и текст — это повтор, а не новое событие.
     * Внутри группы события идут от новых к старым; сами группы — по самому новому событию.
     *
     * @param  Collection<int, AlertEvent>  $events
     * @return Collection<int, array{latest: AlertEvent, events: Collection<int, AlertEvent>, count: int}>
     */
    public static function groupEvents(Collection $events): Collection
    {
        return $events
            ->groupBy(fn (AlertEvent $event): string => $event->rule_id.'|'.$event->state.'|'.$event->message.'|'.(int) $event->data_stale)
            ->map(function (Collection $group): array {
                /** @var Collection<int, AlertEvent> $sorted */
                $sorted = $group->sortByDesc(fn (AlertEvent $event): string => $event->triggered_at->format('Y-m-d H:i:s').str_pad((string) $event->id, 12, '0', STR_PAD_LEFT))->values();

                return ['latest' => $sorted->first(), 'events' => $sorted, 'count' => $sorted->count()];
            })
            ->sortByDesc(fn (array $group): string => $group['latest']->triggered_at->format('Y-m-d H:i:s').str_pad((string) $group['latest']->id, 12, '0', STR_PAD_LEFT))
            ->values();
    }

    /**
     * Каналы словами.
     *
     * @param  list<string>  $channels
     */
    public static function channels(array $channels): string
    {
        $words = [];

        if (in_array(AlertRule::CHANNEL_IN_APP, $channels, true)) {
            $words[] = 'в приложении';
        }

        if (in_array(AlertRule::CHANNEL_MAIL, $channels, true)) {
            $words[] = 'на почту';
        }

        return $words === [] ? '—' : implode(', ', $words);
    }
}
