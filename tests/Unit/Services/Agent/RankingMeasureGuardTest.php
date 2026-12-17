<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\RankingMeasureGuard;
use PHPUnit\Framework\TestCase;

/**
 * Рейтинг в ответе называет меру и период; мера по умолчанию сопровождается пометкой «если нужна выручка — скажите».
 */
class RankingMeasureGuardTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function call(array $arguments, string $name = 'run_pivot_query'): ToolCall
    {
        return new ToolCall(id: '1', name: $name, arguments: $arguments, result: [
            'success' => true,
            'data' => ['period' => ['label' => 'с 2026-11-02 по 2026-11-15'], 'rows' => []],
        ]);
    }

    private function units(string $direction = 'desc'): ToolCall
    {
        return $this->call([
            'measures' => ['quantity', 'revenue'],
            'dimensions' => ['product_name'],
            'order_by' => 'quantity',
            'order_direction' => $direction,
        ]);
    }

    public function test_a_ranking_without_the_measure_gets_a_first_line(): void
    {
        $text = (new RankingMeasureGuard)->ensure("Больше всего продано шоколада — 1 129.\n\n---\n*Источник данных:* база", [$this->units()], false);

        $this->assertStringStartsWith('Рейтинг по количеству проданных единиц за период с 02.11.2026 по 15.11.2026:', $text);
        $this->assertStringContainsString('шоколада — 1 129', $text);
    }

    public function test_an_anti_top_is_named_as_such(): void
    {
        $text = (new RankingMeasureGuard)->ensure('Меньше всего продано перчаток — 52.', [$this->units('asc')], false);

        $this->assertStringStartsWith('Антирейтинг (наименьшие значения) по количеству проданных единиц', $text);
    }

    public function test_a_named_measure_in_the_answer_is_left_alone(): void
    {
        $answer = "Рейтинг по количеству проданных единиц за 2–15 ноября:\n\n1. Шоколад — 1 129";

        $this->assertSame($answer, (new RankingMeasureGuard)->ensure($answer, [$this->units()], false));
    }

    public function test_the_line_goes_after_the_load_warning_not_before_it(): void
    {
        $text = (new RankingMeasureGuard)->ensure("⚠ **Данные обновляются.** Числа могут быть неполными.\n\nШоколад — 1 129.", [$this->units()], false);

        $this->assertStringStartsWith('⚠ **Данные обновляются.**', $text);
        $this->assertStringContainsString("неполными.\n\nРейтинг по количеству", $text);
    }

    public function test_an_assumed_measure_gets_the_revenue_hint_once(): void
    {
        $guard = new RankingMeasureGuard;
        $once = $guard->ensure("Рейтинг по количеству проданных единиц:\n\n1. Шоколад\n\n---\n*Источник данных:* база", [$this->units()], true);

        $this->assertStringContainsString('Если нужна выручка — скажите.', $once);
        $this->assertSame(1, substr_count($once, 'Если нужна выручка'));
        $this->assertLessThan(strpos($once, '*Источник данных:*'), strpos($once, 'Если нужна выручка'), 'Пометка стоит до подписи источника.');
        $this->assertSame($once, $guard->ensure($once, [$this->units()], true));
    }

    public function test_a_named_measure_gets_no_hint(): void
    {
        $text = (new RankingMeasureGuard)->ensure("Рейтинг по количеству проданных единиц:\n\n1. Шоколад", [$this->units()], false);

        $this->assertStringNotContainsString('Если нужна выручка', $text);
    }

    public function test_revenue_and_margin_rankings_are_named_too(): void
    {
        $guard = new RankingMeasureGuard;

        $revenue = $guard->ensure('Лидер — вино.', [$this->call(['measures' => ['revenue'], 'dimensions' => ['product_name'], 'order_by' => 'revenue'])], false);
        $margin = $guard->ensure('Лидер — ром.', [$this->call(['measures' => ['margin'], 'dimensions' => ['product_name'], 'order_by' => 'margin'])], false);

        $this->assertStringStartsWith('Рейтинг по выручке', $revenue);
        $this->assertStringStartsWith('Рейтинг по марже', $margin);
        $this->assertStringNotContainsString('Если нужна выручка', $revenue);
    }

    public function test_a_total_a_time_series_and_other_tools_are_not_touched(): void
    {
        $guard = new RankingMeasureGuard;

        $this->assertSame('Выручка 100.', $guard->ensure('Выручка 100.', [$this->call(['measures' => ['revenue']])], true));
        $this->assertSame('Ряд.', $guard->ensure('Ряд.', [$this->call(['measures' => ['revenue'], 'dimensions' => ['month'], 'order_by' => 'revenue'])], true));
        $this->assertSame('Тренд.', $guard->ensure('Тренд.', [$this->call(['order_by' => 'quantity', 'dimensions' => ['product_name']], 'analyze_trend')], true));
        $this->assertSame('Остаток.', $guard->ensure('Остаток.', [$this->call(['table' => 'stock', 'order_by' => 'quantity', 'dimensions' => ['category']])], true));
    }

    public function test_exact_selection_on_the_only_dimension_does_not_imply_a_ranking(): void
    {
        $call = $this->call(['measures' => ['margin'], 'dimensions' => ['warehouse'], 'order_by' => 'margin',
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Филиал']]]);
        $this->assertSame('Итого 400', (new RankingMeasureGuard)->ensure('Итого 400', [$call], false));
    }
}
