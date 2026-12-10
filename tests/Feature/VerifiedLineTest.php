<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\VerifiedLine;
use Tests\TestCase;

/**
 * «Проверено: источник, период, фильтры, формула» составляется из выполненного запроса, а не моделью.
 */
final class VerifiedLineTest extends TestCase
{
    private function pivot(array $filters = [], array $data = [], bool $success = true): ToolCall
    {
        return new ToolCall('c1', 'run_pivot_query', ['filters' => $filters], [
            'success' => $success,
            'data' => $data + [
                'table' => 'sales',
                'measures' => ['revenue' => ['label' => 'Выручка']],
                'period' => ['start' => '2026-11-01', 'end' => '2026-11-30'],
                'data_last_available_date' => '2026-12-04',
            ],
        ]);
    }

    public function test_it_names_the_source_the_period_the_filter_and_the_formula(): void
    {
        $line = app(VerifiedLine::class)->for([$this->pivot([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Амид-4']])]);

        $this->assertSame(
            'Проверено: источник — Продажи; период — 01.11.2026–30.11.2026; отбор — магазин «Амид-4»; '
            .'формула — выручка = сумма по строкам чеков, возвраты вычтены.',
            $line,
        );
    }

    public function test_a_period_beyond_the_data_and_a_restricted_scope_are_said(): void
    {
        $line = app(VerifiedLine::class)->for([$this->pivot(data: [
            'period' => ['start' => '2026-12-01', 'end' => '2026-12-31'],
            'category_scope' => ['Напитки'],
        ])]);

        $this->assertStringContainsString('01.12.2026–31.12.2026 (данные по 04.12.2026)', $line);
        $this->assertStringContainsString('отбор — только закреплённые за вами категории', $line);
    }

    public function test_only_the_measures_the_answer_speaks_of_get_a_formula(): void
    {
        $call = $this->pivot(data: ['measures' => ['margin' => ['label' => 'Маржа'], 'orders_count' => ['label' => 'Количество чеков']]]);
        $lines = app(VerifiedLine::class);

        $answer = $lines->for([$call], '3 декабря было 60 чеков на сумму более 1 200.');

        $this->assertStringContainsString('чеки = число разных чеков', $answer);
        $this->assertStringNotContainsString('маржа', $answer);
        $this->assertStringContainsString('маржа = выручка − себестоимость', $lines->for([$call], 'Чеков 60, маржа 21 650.'));
    }

    public function test_a_period_starting_before_the_data_is_said(): void
    {
        $line = app(VerifiedLine::class)->for([$this->pivot(data: [
            'period' => ['start' => '2025-12-05', 'end' => '2026-12-04'],
            'period_warning' => 'Данные загружены только с 2026-09-06, поэтому начало запрошенного периода не покрыто — итоги неполные.',
        ])]);

        $this->assertStringContainsString('05.12.2025–04.12.2026 (данные с 06.09.2026)', $line);
    }

    public function test_a_failed_or_absent_calculation_gets_no_line(): void
    {
        $lines = app(VerifiedLine::class);

        $this->assertSame('', $lines->for([]));
        $this->assertSame('', $lines->for([$this->pivot(success: false)]));
        $this->assertSame('Привет', $lines->appendTo('Привет', []));
    }

    public function test_the_line_is_appended_once_and_removed_from_the_history(): void
    {
        $lines = app(VerifiedLine::class);
        $answer = $lines->appendTo('Выручка 10.', [$this->pivot()]);

        $this->assertStringStartsWith("Выручка 10.\n\nПроверено: источник — ", $answer);
        $this->assertSame($answer, $lines->appendTo($answer, [$this->pivot()]));
        $this->assertSame('Выручка 10.', VerifiedLine::strip($answer));
        $this->assertSame('Проверено: магазин есть в справочнике.', VerifiedLine::strip('Проверено: магазин есть в справочнике.'));
    }

    public function test_it_can_be_switched_off(): void
    {
        config(['chat.verified_line' => false]);

        $this->assertSame('Выручка 10.', app(VerifiedLine::class)->appendTo('Выручка 10.', [$this->pivot()]));
    }
}
