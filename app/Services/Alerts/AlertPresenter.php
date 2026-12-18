<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\AlertRule;
use App\Models\ScheduledReport;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Dashboards\ResultTable;
use App\Services\Dashboards\WidgetSpec;
use App\Support\Measures;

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
