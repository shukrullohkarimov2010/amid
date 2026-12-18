<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Charts\RequestedChartType;
use App\Services\Charts\WidgetBuilder;
use Illuminate\Support\Facades\Log;

/**
 * Карточка виджета дашборда: спецификация, пересчитанная под правами смотрящего.
 *
 * Пересчёт идёт тем же инструментом, что в чате, а диаграммы собирает тот же WidgetBuilder. Права — смотрящего, а не
 * владельца: если ему часть данных не открыта, карточка показывает честный отказ или урезанный результат с пометкой,
 * а не данные владельца. Сбой источника — карточка «проверить не удалось», без нулей.
 */
final class DashboardWidgetRenderer
{
    /** Сколько строк уходит в таблицу карточки. */
    private const TABLE_ROWS = 50;

    public function __construct(
        private readonly WidgetSpecRunner $runner,
        private readonly WidgetBuilder $builder,
    ) {}

    /**
     * @param  array<string, mixed>  $spec  нормализованная спецификация виджета
     * @return array{
     *     index: int, title: string, status: string, status_label: string, message: string, chart_type: string,
     *     widgets: list<array<string, mixed>>, table: array<string, mixed>|null, notes: list<string>, stale: bool,
     *     scope_limited: bool, period: string, fixed_period: bool, data_last_date: string|null, method: string|null, checked_at: string
     * }
     */
    public function render(array $spec, User $viewer, int $index = 0): array
    {
        $arguments = is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [];
        $outcome = $this->runner->run($spec, $viewer);
        $chartType = is_string($spec['chart_type'] ?? null) ? $spec['chart_type'] : WidgetSpec::CHART_AUTO;
        $data = $outcome->data();
        $notes = ResultNotes::describe($data);

        $card = [
            'index' => $index,
            'title' => is_string($spec['title'] ?? null) && $spec['title'] !== '' ? $spec['title'] : 'Виджет '.($index + 1),
            'status' => $outcome->status,
            'status_label' => $outcome->label(),
            'message' => $outcome->message,
            'chart_type' => $chartType,
            'widgets' => [],
            'table' => null,
            'notes' => $notes['notes'],
            'stale' => $notes['stale'],
            'scope_limited' => $notes['scope_limited'],
            'period' => WidgetSpec::periodLabel($arguments),
            'fixed_period' => WidgetSpec::hasFixedPeriod($arguments),
            'data_last_date' => $notes['last_date'],
            'method' => null,
            'checked_at' => now()->toIso8601String(),
        ];

        if ($outcome->status !== SpecOutcome::OK) {
            return $card;
        }

        $card['table'] = ResultTable::fromData($data, self::TABLE_ROWS);
        $card['method'] = ResultNotes::method($arguments, $data, 'под вашими правами доступа');
        $card['widgets'] = $this->widgetsFor($spec, $outcome, $chartType);

        return $card;
    }

    /**
     * Диаграммы карточки: те же, что строит чат, но один главный виджет, а не вся панель.
     *
     * @param  array<string, mixed>  $spec
     * @return list<array<string, mixed>>
     */
    private function widgetsFor(array $spec, SpecOutcome $outcome, string $chartType): array
    {
        if ($chartType === 'table') {
            return [];
        }

        $arguments = is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [];
        $question = WidgetSpec::CHART_TYPES[$chartType] ?? null;

        try {
            $widgets = $this->builder->build(
                [new ToolCall(uniqid('dash_', true), WidgetSpec::TOOL, $arguments, $outcome->result)],
                $question,
            );
        } catch (\Throwable $e) {
            // Таблица под карточкой остаётся: сборка диаграммы не повод скрывать числа.
            Log::warning('Dashboard widget: chart assembly failed', ['error' => $e->getMessage()]);

            return [];
        }

        $widgets = array_values(array_filter($widgets, static fn (array $widget): bool => ($widget['type'] ?? null) !== 'empty'));

        if ($widgets === []) {
            return [];
        }

        $kpi = array_values(array_filter($widgets, static fn (array $widget): bool => str_starts_with((string) ($widget['type'] ?? ''), 'kpi')));

        if ($chartType === 'kpi') {
            return [$kpi[0] ?? $widgets[0]];
        }

        $charts = array_values(array_filter($widgets, static fn (array $widget): bool => isset($widget['labels'], $widget['datasets'])
            && RequestedChartType::isChart((string) ($widget['type'] ?? ''))));

        return [$charts[0] ?? $kpi[0] ?? $widgets[0]];
    }
}
