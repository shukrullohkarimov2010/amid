<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\MeaningMismatch;
use App\DTO\ToolCall;
use App\Services\Agent\MeaningRepair;
use App\Services\Agent\QueryMeaningGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Единица счёта и номер магазина, названные в вопросе, обязаны дойти до выполненного запроса.
 *
 * «Сколько мы закупили у каждого поставщика» отвечалось одним итогом без разреза, а «выручка магазина 3» при разрезе
 * по магазинам — списком всех магазинов: условие терялось без единого слова.
 */
class NamedUnitsReachTheQueryTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $dimensions
     */
    private function executed(string $table, array $dimensions, array $arguments = []): ToolCall
    {
        return new ToolCall('1', 'run_pivot_query', $arguments + ['table' => $table, 'dimensions' => $dimensions], ['success' => true, 'data' => [
            'table' => $table,
            'measures' => $table === 'purchases' ? ['purchase_amount'] : ['revenue'],
            'dimensions' => $dimensions,
            'rows' => [['revenue' => 100.0, 'purchase_amount' => 100.0]],
        ]]);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function eachPhrases(): array
    {
        return [
            'у каждого поставщика' => ['сколько мы закупили у каждого поставщика за ноябрь', 'purchases', 'supplier', 'по поставщикам'],
            'по каждому магазину' => ['выручка по каждому магазину за ноябрь', 'sales', 'warehouse', 'по магазинам'],
            'для каждого магазина' => ['выручка для каждого магазина за ноябрь', 'sales', 'warehouse', 'по магазинам'],
            'в каждой категории' => ['выручка в каждой категории за ноябрь', 'sales', 'category', 'по категориям'],
            'каждый месяц' => ['выручка за каждый месяц 2026 года', 'sales', 'month', 'по месяцам'],
            'каждую неделю' => ['выручка за каждую неделю ноября', 'sales', 'week', 'по неделям'],
            'каждый день' => ['выручка за каждый день ноября', 'sales', 'day', 'по дням'],
        ];
    }

    #[DataProvider('eachPhrases')]
    public function test_a_unit_named_with_each_must_be_a_dimension_of_the_query(string $question, string $table, string $dimension, string $label): void
    {
        $guard = new QueryMeaningGuard;

        $missing = $guard->findings($question, [$this->executed($table, [])]);
        $this->assertCount(1, $missing, $question);
        $this->assertSame(MeaningMismatch::Breakdown, $missing[0]['findings'][0]->kind, $question);
        $this->assertSame('разбивку '.$label, $missing[0]['findings'][0]->reason, $question);
        $this->assertNotNull($guard->clarification($question, [$this->executed($table, [])]), $question);

        $this->assertSame([], $guard->findings($question, [$this->executed($table, [$dimension])]), $question.': разрез есть, условие выполнено');
        $this->assertNull($guard->clarification($question, [$this->executed($table, [$dimension])]), $question);
    }

    #[DataProvider('eachPhrases')]
    public function test_the_missing_dimension_is_added_by_the_repair_and_nothing_else_changes(string $question, string $table, string $dimension): void
    {
        $guard = new QueryMeaningGuard;
        $call = $this->executed($table, [], ['measures' => $table === 'purchases' ? ['purchase_amount'] : ['revenue'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);

        $repaired = (new MeaningRepair)->repair($call->arguments, $guard->findings($question, [$call])[0]['findings']);

        $this->assertNotNull($repaired, $question);
        $this->assertSame([$dimension], $repaired['arguments']['dimensions'], $question);
        $this->assertSame('2026-11-01', $repaired['arguments']['period_start'], $question);
    }

    public function test_a_store_number_cannot_vanish_even_under_a_breakdown_by_stores(): void
    {
        $guard = new QueryMeaningGuard;

        foreach (['выручка магазина 3 за ноябрь', 'выручка в магазине №3 за ноябрь', 'выручка точки 3 за ноябрь', 'выручка магазина номер 3 за ноябрь'] as $question) {
            foreach ([[], ['warehouse']] as $dimensions) {
                $findings = $guard->findings($question, [$this->executed('sales', $dimensions)]);

                $this->assertCount(1, $findings, $question);
                $this->assertSame(MeaningMismatch::StoreName, $findings[0]['findings'][0]->kind, $question);
                $this->assertStringContainsString('3', $findings[0]['findings'][0]->expected['store_phrase'], $question);
            }

            $filtered = $this->executed('sales', ['warehouse'], ['filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 3 (13 мкр.)']]]);
            $this->assertSame([], $guard->findings($question, [$filtered]), $question.': отбор есть');
        }
    }

    public function test_numbers_that_are_not_store_numbers_are_left_alone(): void
    {
        $guard = new QueryMeaningGuard;

        foreach ([
            'выручка по магазинам за 7 дней',
            'сколько магазинов 5 лет работают',
            'выручка по магазинам кроме магазина 5 за ноябрь',
            'топ 5 магазинов по выручке за ноябрь',
        ] as $question) {
            $this->assertSame([], $guard->findings($question, [$this->executed('sales', ['warehouse'])]), $question);
        }
    }
}
