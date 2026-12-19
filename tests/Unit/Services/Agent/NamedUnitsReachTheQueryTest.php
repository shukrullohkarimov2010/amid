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

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function storeLists(): array
    {
        return [
            'чем отличаются' => ['чем отличаются магазины 3 и 4 за ноябрь: выручка, чеки, маржа', ['3', '4']],
            'сравни' => ['сравни магазин 3 и 4 за ноябрь', ['3', '4']],
            'против' => ['магазин 3 против магазина 4 за ноябрь', ['3', '4']],
            'номера перед словом' => ['3 и 4 магазины — что лучше за ноябрь', ['3', '4']],
            'через запятую' => ['выручка по магазинам 3, 4 и 5 за ноябрь', ['3', '4', '5']],
            'порядковые' => ['выручка 3-го и 4-го магазинов за ноябрь', ['3', '4']],
        ];
    }

    /**
     * @param  list<string>  $numbers
     */
    #[DataProvider('storeLists')]
    public function test_a_list_of_store_numbers_is_covered_when_the_result_has_those_stores(string $question, array $numbers): void
    {
        $guard = new QueryMeaningGuard;
        $stores = [
            '3' => 'Магазин Амид- 3 (13 мкр.)',
            '4' => 'Магазин Амид- 4 (Шелкокомбинат)',
            '5' => 'Магазин Амид- 5 (19 мкр.)',
            '10' => 'Магазин Амид-10 (Ф3 Истаравшан1)',
            '13' => 'Магазин Амид-13 (8 мкр.)',
        ];
        $withRows = static fn (array $names): ToolCall => new ToolCall('1', 'run_pivot_query', ['table' => 'sales', 'dimensions' => ['warehouse']], ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['warehouse'],
            'rows' => array_map(static fn (string $name): array => ['warehouse' => $name, 'revenue' => 10.0], $names),
        ]]);

        // Расхождения по другим условиям вопроса (показатели) здесь не предмет: смотрим только на названные магазины.
        $storeFindings = static function (array $verdict): array {
            $found = [];

            foreach ($verdict as $item) {
                foreach ($item['findings'] as $finding) {
                    if ($finding->kind === MeaningMismatch::StoreName) {
                        $found[] = $finding;
                    }
                }
            }

            return $found;
        };

        // Все названные магазины есть среди строк: условие дошло до результата, сравнение не теряется.
        $this->assertSame([], $storeFindings($guard->findings($question, [$withRows(array_map(static fn (string $number): string => $stores[$number], $numbers))])), $question);

        // Одного названного магазина среди строк нет: условие потеряно, и называется именно он.
        $without = array_values(array_diff_key($stores, [$numbers[0] => true]));
        $findings = $storeFindings($guard->findings($question, [$withRows($without)]));

        // Сравнения («сравни», «против») сторож не проверяет вовсе: они делятся на части, и проверка по одной из них ошиблась бы.
        if (preg_match('/сравн|против/u', $question) === 1) {
            $this->assertSame([], $findings, $question);

            return;
        }

        $this->assertCount(1, $findings, $question);
        $this->assertSame($numbers[0], $findings[0]->expected['store_phrase'], $question);

        // Номер 3 не принимается за «Ф3» в названии десятого магазина и за «13 мкр.» в скобках.
        $this->assertCount(1, $storeFindings($guard->findings($question, [$withRows([$stores['10'], $stores['13']])])), $question);

        // Отбор по магазинам есть — этого достаточно, и строки не проверяются.
        $filtered = new ToolCall('1', 'run_pivot_query', ['table' => 'sales', 'filters' => [['column' => 'warehouse', 'operator' => 'in', 'value' => array_values($stores)]]], ['success' => true, 'data' => [
            'table' => 'sales', 'measures' => ['revenue'], 'dimensions' => ['warehouse'], 'rows' => [['warehouse' => $stores['3'], 'revenue' => 1.0]],
        ]]);
        $this->assertSame([], $storeFindings($guard->findings($question, [$filtered])), $question);
    }

    public function test_an_excluded_list_of_stores_is_not_a_store_to_look_for(): void
    {
        $guard = new QueryMeaningGuard;

        foreach (['выручка по магазинам кроме 3 и 4 за ноябрь', 'выручка по магазинам без магазинов 3 и 4 за ноябрь', 'выручка по магазинам, не считая магазина 3 и 4'] as $question) {
            $this->assertSame([], $guard->findings($question, [$this->executed('sales', ['warehouse'])]), $question);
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
