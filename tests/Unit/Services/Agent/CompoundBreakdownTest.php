<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\QueryMeaningGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Составные вопросы «показатель по A и по B»: планировщик и сторож понимают их одинаково.
 *
 * Фраза с несколькими разрезами («по магазинам и по категориям») — один результат с обоими разрезами; «топ N» и
 * «по дням недели» её не ломают. «Показатель1 по разрезу1 и показатель2 по разрезу2» — две части, у каждой своё.
 * Найдено проверкой на сгенерированных вопросах: планировщик делил такие фразы на таблицы, а сторож требовал обе разбивки
 * в каждой, и вопрос кончался уточнением; «по дням недели» читалось как «по дням».
 */
class CompoundBreakdownTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    /**
     * @param  list<string>  $dimensions
     * @param  list<string>  $measures
     * @param  array<string, mixed>  $extra
     */
    private function pivot(array $dimensions, array $measures = ['revenue'], array $extra = [], array $arguments = []): ToolCall
    {
        $labels = array_fill_keys($measures, ['label' => 'Показатель']);

        return new ToolCall(uniqid('c', true), 'run_pivot_query', $arguments + ['measures' => $measures, 'dimensions' => $dimensions], [
            'success' => true,
            'data' => $extra + ['table' => 'sales', 'measures' => $labels, 'dimensions' => $dimensions, 'rows' => [['revenue' => 1.0]]],
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function jointQuestions(): array
    {
        return [
            'магазины и категории' => ['выручка по магазинам и по категориям за октябрь', ['warehouse', 'category']],
            'категории и магазины' => ['маржа по категориям и по магазинам за ноябрь', ['category', 'warehouse']],
            'магазины и дни недели' => ['выручка по магазинам и по дням недели за ноябрь', ['warehouse', 'weekday']],
        ];
    }

    /**
     * @param  list<string>  $dimensions
     */
    #[DataProvider('jointQuestions')]
    public function test_a_phrase_with_several_breakdowns_is_one_result_with_all_of_them(string $question, array $dimensions): void
    {
        $guard = new QueryMeaningGuard;

        $measures = [str_starts_with($question, 'маржа') ? 'margin' : 'revenue'];

        $this->assertNull($guard->clarification($question, [$this->pivot($dimensions, $measures)]));
        // Таблица на каждый разрез по отдельности — это не то, что просили: сторож по-прежнему отклоняет.
        $this->assertNotNull($guard->clarification($question, array_map(fn (string $d): ToolCall => $this->pivot([$d], $measures), $dimensions)));
    }

    /**
     * @param  list<string>  $dimensions
     */
    #[DataProvider('jointQuestions')]
    public function test_the_planner_builds_one_call_with_all_named_breakdowns(string $question, array $dimensions): void
    {
        $plans = $this->plannerOn()->planAll($question);

        $this->assertCount(1, $plans);
        $this->assertSame($dimensions, $plans[0]->arguments['dimensions']);
    }

    public function test_a_top_of_the_phrase_ranks_the_combinations_by_the_first_measure(): void
    {
        $plans = $this->plannerOn()->planAll('маржа по категориям и по магазинам за ноябрь, топ 5');

        $this->assertCount(1, $plans);
        $this->assertSame(['margin'], $plans[0]->arguments['measures']);
        $this->assertSame(['category', 'warehouse'], $plans[0]->arguments['dimensions']);
        $this->assertSame('margin', $plans[0]->arguments['order_by']);
        $this->assertSame('desc', $plans[0]->arguments['order_direction']);
        $this->assertSame(5, $plans[0]->arguments['limit']);

        $words = $this->plannerOn()->planAll('выручка по магазинам и по дням недели за ноябрь, 3 лучших');
        $this->assertSame(3, $words[0]->arguments['limit']);
        $this->assertSame(['warehouse', 'weekday'], $words[0]->arguments['dimensions']);
    }

    public function test_a_ranking_from_the_worst_is_not_taken_for_a_top_of_the_best(): void
    {
        $plans = $this->plannerOn()->planAll('выручка по магазинам и по категориям за ноябрь, 5 худших');

        foreach ($plans as $plan) {
            $this->assertNotSame(1, count($plan->arguments['dimensions'] ?? []) > 1 ? 1 : 0, 'общая группировка не берёт «худших»');
        }
    }

    public function test_worst_is_an_ascending_order_for_the_guard(): void
    {
        $call = $this->pivot(['warehouse'], ['revenue'], ['truncated' => true], ['order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 5]);

        $finding = collect((new QueryMeaningGuard)->findings('выручка по магазинам за ноябрь, 5 худших', [$call])[0]['findings'] ?? [])->first(fn ($f) => $f->kind->name === 'SortDirection');

        $this->assertNotNull($finding);
        $this->assertSame('asc', $finding->expected['order_direction']);
    }

    public function test_two_calculations_with_their_own_measure_and_breakdown_answer_a_paired_phrase(): void
    {
        $guard = new QueryMeaningGuard;
        $question = 'выручка по дням недели и себестоимость по магазинам за ноябрь';

        $this->assertNull($guard->clarification($question, [$this->pivot(['weekday'], ['revenue']), $this->pivot(['warehouse'], ['cost'])]));
        // Показатель, которого не посчитал никто, — по-прежнему расхождение.
        $this->assertNotNull($guard->clarification($question, [$this->pivot(['weekday'], ['revenue']), $this->pivot(['warehouse'], ['revenue'])]));
        // Расчёт целиком без названного показателя — тоже.
        $this->assertNotNull($guard->clarification($question, [$this->pivot(['weekday'], ['quantity']), $this->pivot(['warehouse'], ['cost'])]));
    }

    public function test_the_planner_splits_a_paired_phrase_into_two_calculations(): void
    {
        $plans = $this->plannerOn()->planAll('выручка по категориям и себестоимость по магазинам за ноябрь');

        $pairs = array_map(static fn ($plan): array => [$plan->arguments['measures'] ?? [], $plan->arguments['dimensions'] ?? []], $plans);

        $this->assertContains([['revenue'], ['category']], $pairs);
        $this->assertContains([['cost'], ['warehouse']], $pairs);
    }

    public function test_a_table_without_any_named_breakdown_is_still_a_mismatch(): void
    {
        $this->assertNotNull((new QueryMeaningGuard)->clarification('выручка по магазинам и по категориям за октябрь', [$this->pivot([]), $this->pivot(['category'])]));
    }

    public function test_by_weekdays_is_the_weekday_breakdown_not_the_date(): void
    {
        $guard = new QueryMeaningGuard;

        $this->assertNull($guard->clarification('выручка по дням недели за ноябрь', [$this->pivot(['weekday'])]));
        $this->assertNotNull($guard->clarification('выручка по дням недели за ноябрь', [$this->pivot(['category'])]));
        $this->assertNull($guard->clarification('выручка по дням за ноябрь', [$this->pivot(['day'])]));
    }
}
