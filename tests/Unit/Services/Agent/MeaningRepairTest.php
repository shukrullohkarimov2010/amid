<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\MeaningFinding;
use App\DTO\Agent\MeaningMismatch;
use App\Services\Agent\MeaningRepair;
use PHPUnit\Framework\TestCase;

/**
 * Вызов перестраивается только по названному в вопросе; всё, что исправить нельзя однозначно, остаётся прежним уточнением.
 */
class MeaningRepairTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $expected
     */
    private function finding(MeaningMismatch $kind, array $expected = [], string $reason = 'причина'): MeaningFinding
    {
        return new MeaningFinding($kind, $reason, $expected);
    }

    public function test_a_named_breakdown_is_added_and_the_rest_of_the_call_is_kept(): void
    {
        $arguments = ['measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_month', 'limit' => 20];

        $repaired = (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['warehouse']], 'разбивку по магазинам')]);

        $this->assertSame(['category', 'warehouse'], $repaired['arguments']['dimensions']);
        $this->assertSame('last_month', $repaired['arguments']['period']);
        $this->assertSame(20, $repaired['arguments']['limit']);
        $this->assertSame(['добавлена разбивка по магазинам'], $repaired['changes']);
    }

    public function test_the_first_available_dimension_of_the_named_breakdown_is_taken(): void
    {
        $repaired = (new MeaningRepair)->repair(['measures' => ['revenue']], [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['product_name', 'sku']], 'разбивку по товарам')]);

        $this->assertSame(['product_name'], $repaired['arguments']['dimensions']);
    }

    public function test_a_second_time_grain_is_never_guessed(): void
    {
        $repair = new MeaningRepair;
        $arguments = ['measures' => ['revenue'], 'dimensions' => ['month']];

        $this->assertNull($repair->repair($arguments, [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['day', 'date']], 'разбивку по дням')]));
    }

    public function test_too_many_dimensions_are_not_repaired(): void
    {
        $arguments = ['measures' => ['revenue'], 'dimensions' => ['category', 'warehouse', 'product_name']];

        $this->assertNull((new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['year']], 'разбивку по годам')]));
    }

    public function test_a_named_measure_leads_when_the_ranking_measure_was_not_named(): void
    {
        $arguments = ['measures' => ['margin'], 'dimensions' => ['category'], 'order_by' => 'margin'];

        $repaired = (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Measure, ['measure' => 'revenue', 'named' => ['revenue']], 'показатель для расчёта')]);

        $this->assertSame(['revenue', 'margin'], $repaired['arguments']['measures']);
        $this->assertSame('revenue', $repaired['arguments']['order_by']);
        $this->assertSame(['показатель «Выручка»'], $repaired['changes']);
    }

    public function test_a_named_measure_is_appended_when_the_ranking_measure_was_named_too(): void
    {
        $arguments = ['measures' => ['revenue']];

        $repaired = (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Measure, ['measure' => 'margin', 'named' => ['revenue', 'margin']], 'показатель для расчёта')]);

        $this->assertSame(['revenue', 'margin'], $repaired['arguments']['measures']);
    }

    public function test_the_size_and_the_direction_of_a_ranking_come_from_the_question(): void
    {
        $repaired = (new MeaningRepair)->repair(
            ['measures' => ['revenue'], 'dimensions' => ['product_name'], 'limit' => 5, 'order_direction' => 'desc'],
            [
                $this->finding(MeaningMismatch::TopSize, ['limit' => 10]),
                $this->finding(MeaningMismatch::SortDirection, ['order_direction' => 'asc']),
            ],
        );

        $this->assertSame(10, $repaired['arguments']['limit']);
        $this->assertSame('asc', $repaired['arguments']['order_direction']);
        $this->assertSame(['число позиций — 10', 'сортировка по возрастанию'], $repaired['changes']);
    }

    /**
     * Найдено живой проверкой с моделью: на «выручка и маржа по категориям и по магазинам, только топ 3» правила построили
     * вторым вызовом рейтинг по количеству, починка добавила разбивки, и «топ 3» вышел не по тому показателю.
     */
    public function test_a_repair_is_refused_when_the_ranking_runs_on_a_measure_the_question_did_not_name(): void
    {
        $finding = $this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['category']], 'разбивку по категориям');
        $arguments = ['measures' => ['quantity', 'revenue'], 'dimensions' => ['warehouse'], 'order_by' => 'quantity', 'order_direction' => 'desc', 'limit' => 3];

        $this->assertNull((new MeaningRepair)->repair($arguments, [$finding], questionMetrics: ['revenue', 'margin']));
        $this->assertNull((new MeaningRepair)->repair(['measures' => ['quantity', 'revenue'], 'dimensions' => ['warehouse'], 'limit' => 3], [$finding], questionMetrics: ['revenue']), 'без order_by рейтинг идёт по первому показателю');
    }

    public function test_a_repair_is_kept_when_the_ranking_measure_is_named_or_nothing_is_ranked(): void
    {
        $finding = $this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['category']], 'разбивку по категориям');

        $named = (new MeaningRepair)->repair(['measures' => ['revenue', 'margin'], 'dimensions' => ['warehouse'], 'order_by' => 'revenue', 'limit' => 3], [$finding], questionMetrics: ['revenue', 'margin']);
        $unranked = (new MeaningRepair)->repair(['measures' => ['quantity'], 'dimensions' => ['warehouse']], [$finding], questionMetrics: ['revenue']);
        $none = (new MeaningRepair)->repair(['measures' => ['quantity'], 'dimensions' => ['warehouse'], 'order_by' => 'quantity', 'limit' => 5], [$finding], questionMetrics: []);

        $this->assertNotNull($named);
        $this->assertNotNull($unranked, 'без лимита рейтинга нет');
        $this->assertNotNull($none, 'вопрос не называет показателей продаж — проверять нечего');
    }

    public function test_the_window_of_the_question_replaces_a_named_period(): void
    {
        $arguments = ['measures' => ['revenue'], 'period' => 'last_30_days'];

        $repaired = (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Period, ['period' => ['start' => '2026-10-01', 'end' => '2026-10-31']])]);

        $this->assertArrayNotHasKey('period', $repaired['arguments']);
        $this->assertSame('2026-10-01', $repaired['arguments']['period_start']);
        $this->assertSame('2026-10-31', $repaired['arguments']['period_end']);
        $this->assertSame(['период — с 2026-10-01 по 2026-10-31'], $repaired['changes']);
    }

    public function test_a_period_chosen_on_the_panel_is_not_replaced(): void
    {
        $finding = $this->finding(MeaningMismatch::Period, ['period' => ['start' => '2026-10-01', 'end' => '2026-10-31']]);

        $this->assertNull((new MeaningRepair)->repair(['measures' => ['revenue']], [$finding], periodIsChosen: true));
    }

    public function test_a_broken_window_is_not_accepted(): void
    {
        $repair = new MeaningRepair;

        $this->assertNull($repair->repair(['measures' => ['revenue']], [$this->finding(MeaningMismatch::Period, ['period' => ['start' => '2026-10-31', 'end' => '2026-10-01']])]));
        $this->assertNull($repair->repair(['measures' => ['revenue']], [$this->finding(MeaningMismatch::Period, ['period' => ['start' => 'вчера', 'end' => 'сегодня']])]));
    }

    public function test_a_quoted_name_becomes_a_filter_only_when_the_resolver_confirms_it(): void
    {
        $repair = new MeaningRepair;
        $finding = $this->finding(MeaningMismatch::FilterName, ['column' => 'category', 'value' => 'Мука', 'negative' => false]);

        $repaired = $repair->repair(['measures' => ['revenue']], [$finding], resolveName: static fn (string $column, string $name): ?string => $name === 'Мука' ? 'Мука и крупы' : null);

        $this->assertSame([['column' => 'category', 'operator' => 'eq', 'value' => 'Мука и крупы']], $repaired['arguments']['filters']);
        $this->assertSame(['добавлен отбор: категория «Мука и крупы»'], $repaired['changes']);

        $this->assertNull($repair->repair(['measures' => ['revenue']], [$finding], resolveName: static fn (): ?string => null));
    }

    public function test_an_exclusion_flips_a_filter_that_was_applied_the_other_way(): void
    {
        $arguments = ['measures' => ['revenue'], 'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Мука']]];

        $repaired = (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::FilterExclusion, ['column' => 'category', 'value' => 'мука', 'negative' => true])]);

        $this->assertSame('ne', $repaired['arguments']['filters'][0]['operator']);
        $this->assertCount(1, $repaired['arguments']['filters']);
        $this->assertSame(['исключено: категория «мука»'], $repaired['changes']);
    }

    public function test_a_name_already_applied_the_same_way_is_not_guessed_about(): void
    {
        $arguments = ['measures' => ['revenue'], 'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Мука']]];

        $this->assertNull((new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::FilterName, ['column' => 'category', 'value' => 'мука', 'negative' => false])]));
    }

    public function test_a_store_without_quotes_needs_exactly_one_store_from_the_directory(): void
    {
        $repair = new MeaningRepair;
        $finding = $this->finding(MeaningMismatch::StoreName, ['store_phrase' => 'ф1 исфара2']);

        $one = $repair->repair(['measures' => ['revenue']], [$finding], resolveName: static fn (string $column, string $name): ?string => $column === 'warehouse' ? 'Магазин Амид-20 (Ф1 Исфара2)' : null);

        $this->assertSame('Магазин Амид-20 (Ф1 Исфара2)', $one['arguments']['filters'][0]['value']);
        $this->assertNull($repair->repair(['measures' => ['revenue']], [$finding]), 'без справочника магазинов название не угадывается как отбор в данных');
    }

    public function test_the_register_named_in_the_question_replaces_the_table_when_everything_else_fits(): void
    {
        $repaired = (new MeaningRepair)->repair(
            ['table' => 'sales', 'measures' => ['revenue']],
            [$this->finding(MeaningMismatch::Source, ['table' => 'card_payments', 'measure' => 'sales_amount'], 'источник и показатель')],
        );

        $this->assertSame('card_payments', $repaired['arguments']['table']);
        $this->assertSame(['sales_amount'], $repaired['arguments']['measures']);
        $this->assertStringStartsWith('источник — «', $repaired['changes'][0]);
    }

    public function test_the_table_is_not_replaced_when_a_dimension_has_no_place_in_the_new_one(): void
    {
        $arguments = ['table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['product_name']];

        $this->assertNull((new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Source, ['table' => 'card_payments', 'measure' => 'sales_amount'])]));
    }

    public function test_a_special_calculation_is_never_rebuilt(): void
    {
        foreach (['share_of_whole' => true, 'rank_among' => true, 'within_top' => ['dimension' => 'category'], 'materiality' => [['measure' => 'revenue', 'min_value' => 1]], 'catalog_request' => ['name' => 'x']] as $key => $value) {
            $arguments = ['measures' => ['revenue'], $key => $value];

            $this->assertNull(
                (new MeaningRepair)->repair($arguments, [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['warehouse']], 'разбивку по магазинам')]),
                $key,
            );
        }
    }

    public function test_a_measure_or_dimension_outside_the_schema_gives_no_repair(): void
    {
        $repair = new MeaningRepair;

        $this->assertNull($repair->repair(['measures' => ['revenue']], [$this->finding(MeaningMismatch::Measure, ['measure' => 'net_profit', 'named' => []])]));
        $this->assertNull($repair->repair(['measures' => ['revenue']], [$this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['nonexistent']], 'разбивку по магазинам')]));
        $this->assertNull($repair->repair(['measures' => ['revenue']], []));
    }

    public function test_one_finding_that_cannot_be_repaired_spoils_the_whole_repair(): void
    {
        $findings = [
            $this->finding(MeaningMismatch::Breakdown, ['dimensions' => ['warehouse']], 'разбивку по магазинам'),
            $this->finding(MeaningMismatch::FilterName, ['column' => 'category', 'value' => 'Мука', 'negative' => false]),
        ];

        $this->assertNull((new MeaningRepair)->repair(['measures' => ['revenue']], $findings, resolveName: static fn (): ?string => null));
    }

    public function test_the_note_names_every_change_once_and_promises_a_check(): void
    {
        $note = MeaningRepair::note(['добавлена разбивка по магазинам', 'добавлена разбивка по магазинам', 'число позиций — 10']);

        $this->assertStringContainsString('уточнён автоматически', $note);
        $this->assertSame(1, substr_count($note, 'добавлена разбивка по магазинам'));
        $this->assertStringContainsString('число позиций — 10', $note);
        $this->assertStringContainsString('проверен по данным', $note);
    }
}
