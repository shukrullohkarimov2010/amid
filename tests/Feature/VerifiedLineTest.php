<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\VerifiedLine;
use PHPUnit\Framework\Attributes\DataProvider;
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
            .'формула — выручка = сумма по строкам чеков, возвраты покупателей учтены отдельно и не вычтены.',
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

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function accessScopes(): array
    {
        return [
            'только категории' => [['limited' => true, 'categories_count' => 3, 'stores_count' => null], 'в пределах ваших категорий (3)'],
            'только магазины' => [['limited' => true, 'categories_count' => 0, 'stores_count' => 2], 'в пределах ваших магазинов (2)'],
            'и то и другое' => [['limited' => true, 'categories_count' => 4, 'stores_count' => 5], 'в пределах ваших категорий (4) и ваших магазинов (5)'],
            'ограничен без чисел' => [['limited' => true, 'categories_count' => 0, 'stores_count' => null], 'в пределах вашего доступа'],
        ];
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    #[DataProvider('accessScopes')]
    public function test_a_limited_access_scope_from_the_provenance_is_said_in_the_line(array $scope, string $expected): void
    {
        $call = $this->pivot();
        $call = new ToolCall($call->id, $call->name, $call->arguments, $call->result + ['provenance' => ['scope' => $scope]]);

        $line = app(VerifiedLine::class)->for([$call]);

        $this->assertStringContainsString('отбор — '.$expected, $line);
        $this->assertStringNotContainsString('закреплённые за вами категории', $line, 'область названа один раз');
    }

    public function test_an_unlimited_scope_says_nothing_about_limits(): void
    {
        $call = $this->pivot();
        $call = new ToolCall($call->id, $call->name, $call->arguments, $call->result + ['provenance' => ['scope' => ['limited' => false, 'categories_count' => 0, 'stores_count' => null]]]);

        $this->assertStringNotContainsString('в пределах', app(VerifiedLine::class)->for([$call]));
    }

    public function test_a_partly_loaded_day_inside_the_period_is_said_in_the_line(): void
    {
        $call = $this->pivot();

        foreach ([true => true, false => false] as $partial => $said) {
            $with = new ToolCall($call->id, $call->name, $call->arguments, $call->result + ['provenance' => ['period' => ['is_partial' => (bool) $partial]]]);
            $line = app(VerifiedLine::class)->for([$with]);

            $this->assertSame($said, str_contains($line, 'неполно загруженный день'), $line);
        }
    }

    /**
     * @param  array<string, mixed>  $provenance
     */
    private function withProvenance(array $provenance, array $data = []): ToolCall
    {
        $call = $this->pivot(data: $data);

        return new ToolCall($call->id, $call->name, $call->arguments, $call->result + ['provenance' => $provenance]);
    }

    public function test_layer_caveats_are_printed_word_for_word_in_the_language_of_the_answer(): void
    {
        $call = $this->withProvenance(['metrics' => [[
            'id' => 'margin',
            'caveat_texts' => ['zero_cost' => ['ru' => 'У части товаров себестоимость нулевая, маржа по ним завышена.', 'tg' => 'Барои қисми маҳсулот арзиши аслӣ сифр аст.', 'en' => 'Some products have zero cost, so their margin is overstated.']],
        ]]], ['measures' => ['margin' => ['label' => 'Маржа']]]);
        $lines = app(VerifiedLine::class);

        $this->assertStringContainsString('оговорка — У части товаров себестоимость нулевая, маржа по ним завышена.', $lines->for([$call]));
        $this->assertStringContainsString('Барои қисми маҳсулот арзиши аслӣ сифр аст.', $lines->forLanguage('tg')->for([$call]));
        $this->assertStringContainsString('Some products have zero cost', $lines->forLanguage('en')->for([$call]));
        $this->assertStringContainsString('себестоимость нулевая', $lines->forLanguage('de')->for([$call]), 'неизвестный язык — русский');
    }

    public function test_a_caveat_of_a_measure_the_answer_does_not_speak_of_is_not_printed(): void
    {
        $call = $this->withProvenance(['metrics' => [
            ['id' => 'margin', 'caveat_texts' => ['zero_cost' => ['ru' => 'Оговорка про маржу.']]],
            ['id' => 'revenue', 'caveat_texts' => []],
        ]], ['measures' => ['margin' => ['label' => 'Маржа'], 'revenue' => ['label' => 'Выручка']]]);
        $lines = app(VerifiedLine::class);

        $this->assertStringContainsString('Оговорка про маржу.', $lines->for([$call], 'Маржа за ноябрь — 120.'));
        $this->assertStringNotContainsString('Оговорка про маржу.', $lines->for([$call], 'Выручка за ноябрь — 500.'));
    }

    public function test_a_failed_data_check_and_the_blocked_conclusion_are_said_in_the_line(): void
    {
        $call = $this->withProvenance([
            'checks' => [
                ['id' => 'reconciliation', 'status' => 'fail', 'detail' => 'сумма по строкам не сходится с итогом'],
                ['id' => 'partial_day', 'status' => 'warn', 'detail' => 'день загружен не весь'],
                ['id' => 'ok_check', 'status' => 'pass', 'detail' => 'в порядке'],
            ],
            'conclusion_blocked_by' => ['reconciliation'],
        ]);

        $line = app(VerifiedLine::class)->for([$call]);

        $this->assertStringContainsString('проверка данных не пройдена — сумма по строкам не сходится с итогом', $line);
        $this->assertStringContainsString('вывод по этим данным нельзя считать установленным фактом (reconciliation)', $line);
        $this->assertStringNotContainsString('день загружен не весь', $line, 'предупреждение — не провал');
        $this->assertStringNotContainsString('в порядке', $line);
    }

    public function test_a_clean_provenance_adds_nothing_to_the_line(): void
    {
        $plain = app(VerifiedLine::class)->for([$this->pivot()]);
        $clean = app(VerifiedLine::class)->for([$this->withProvenance(['checks' => [['id' => 'x', 'status' => 'pass']], 'conclusion_blocked_by' => [], 'metrics' => []])]);

        $this->assertSame($plain, $clean);
    }
}
