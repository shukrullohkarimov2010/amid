<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\DashboardVersion;

/**
 * Слова и вид карточки дашборда в списке: число виджетов, типы виджетов, подпись доступа и схематичная миниатюра.
 *
 * Миниатюра собирается из типов виджетов дашборда и ничего не считает: список не ходит в витрину, поэтому открывается
 * сразу и не создаёт нагрузки, сколько бы дашбордов ни было.
 */
final class DashboardPresenter
{
    /** Пометка первой версии дашборда, созданного кнопкой «В дашборд» в чате. По ней одиночные сохранения из чата сворачиваются в стопку. */
    public const CHAT_NOTE = 'Сохранён из чата';

    /** Разрезы по времени: по ним график — линия, а не столбцы. */
    private const TIME_DIMENSIONS = ['day', 'week', 'month', 'quarter', 'year', 'date'];

    /** Подписи типов виджетов для карточки: столбцы, линии и круги — все «график». */
    private const KIND_WORDS = ['kpi' => 'показатели', 'line' => 'график', 'bar' => 'график', 'hbar' => 'график', 'pie' => 'график', 'doughnut' => 'график', 'table' => 'таблица'];

    /**
     * «1 виджет», «3 виджета», «6 виджетов».
     */
    public static function widgetsLabel(int $count): string
    {
        return $count.' '.self::plural($count, 'виджет', 'виджета', 'виджетов');
    }

    /**
     * Кому открыт: «доступ: 2 чел.», «доступ: 1 роль», «доступ: 2 чел., 1 роль». Пусто, если не открыт никому.
     */
    public static function accessLabel(int $users, int $roles): string
    {
        $parts = [];

        if ($users > 0) {
            $parts[] = $users.' чел.';
        }

        if ($roles > 0) {
            $parts[] = $roles.' '.self::plural($roles, 'роль', 'роли', 'ролей');
        }

        return $parts === [] ? '' : 'доступ: '.implode(', ', $parts);
    }

    /**
     * Вид виджета для миниатюры: line, bar, hbar, pie, doughnut, kpi или table.
     * Автоподбор разбирается по запросу: без разреза — число, по времени — линия, иначе — столбцы.
     *
     * @param  array<string, mixed>  $widget
     */
    public static function widgetKind(array $widget): string
    {
        $chart = (string) ($widget['chart_type'] ?? WidgetSpec::CHART_AUTO);

        if ($chart !== WidgetSpec::CHART_AUTO && array_key_exists($chart, WidgetSpec::CHART_LABELS)) {
            return $chart;
        }

        $dimensions = array_values(array_filter((array) ($widget['arguments']['dimensions'] ?? []), 'is_string'));

        return match (true) {
            $dimensions === [] => 'kpi',
            in_array(strtolower($dimensions[0]), self::TIME_DIMENSIONS, true) => 'line',
            default => 'bar',
        };
    }

    /**
     * Состав миниатюры: сколько плиток-чисел сверху (не больше четырёх) и какие диаграммы под ними (не больше двух разных).
     *
     * @return array{kpis: int, panels: list<string>, empty: bool}
     */
    public static function thumbLayout(?DashboardVersion $version): array
    {
        $kinds = self::kinds($version);
        $others = array_values(array_unique(array_filter($kinds, static fn (string $kind): bool => $kind !== 'kpi')));

        return [
            'kpis' => min(4, count($kinds) - count(array_filter($kinds, static fn (string $kind): bool => $kind !== 'kpi'))),
            'panels' => array_slice($others, 0, 2),
            'empty' => $kinds === [],
        ];
    }

    /**
     * Что в дашборде словами: «KPI · график · таблица» — без повторов, в порядке появления.
     */
    public static function kindsLabel(?DashboardVersion $version): string
    {
        return implode(' · ', array_values(array_unique(array_map(static fn (string $kind): string => self::KIND_WORDS[$kind] ?? $kind, self::kinds($version)))));
    }

    /**
     * Одиночное сохранение из чата, которое ни разу не меняли: один виджет, первая версия, пометка чата.
     */
    public static function isSingleChatSave(?DashboardVersion $version): bool
    {
        return $version !== null
            && (int) $version->number === 1
            && $version->note === self::CHAT_NOTE
            && count((array) $version->widgets) === 1;
    }

    /**
     * @return list<string>
     */
    private static function kinds(?DashboardVersion $version): array
    {
        return array_values(array_map(
            static fn (array $widget): string => self::widgetKind($widget),
            array_values(array_filter((array) ($version?->widgets ?? []), 'is_array')),
        ));
    }

    private static function plural(int $count, string $one, string $few, string $many): string
    {
        $last = $count % 10;
        $tens = $count % 100;

        return $tens >= 11 && $tens <= 14 ? $many : match (true) {
            $last === 1 => $one,
            $last >= 2 && $last <= 4 => $few,
            default => $many,
        };
    }
}
