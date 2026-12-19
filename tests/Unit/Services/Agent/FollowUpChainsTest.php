<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolution;
use App\Services\Agent\FollowUpResolver;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Цепочки уточнений: реплика меняет названные поля прошлого запроса, а ссылки («он», «они», «то же») привязываются к
 * полям прошлого результата.
 *
 * Разбирается устройство, а не список вопросов: ссылка × что переносится (показатель, окно, участники рейтинга), смена
 * предмета с сохранением периода и магазина, смена магазина у инструмента, который не сводная таблица. Названия товаров
 * и магазинов — подставные: механизм один для любых.
 */
class FollowUpChainsTest extends TestCase
{
    private QueryPlanner $planner;

    private FollowUpResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-19 12:00:00');

        $assortment = new FakeAssortment(
            names: ['Горошек зелёный Bonduelle 425 гр ж/б', 'Горошек зелёный Safa 425 гр', 'Майонез Calve 400 мл Классический', 'Майонез Calve 700 мл Классический', 'Лимонад «Бодрость» 5 л'],
            categories: ['Горошек консервированный', 'Майонез', 'Напитки безалкогольные'],
            categoryOfStem: ['горош' => 'Горошек консервированный', 'майонез' => 'Майонез', 'лимонад' => 'Напитки безалкогольные'],
            warehouses: ['Магазин Амид- 3 (13 мкр.)', 'Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид- 5 (19 мкр.)'],
        );

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );
        $this->resolver = new FollowUpResolver($this->planner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function frameOf(string $question): DialogueFrame
    {
        $plan = $this->planner->planAll($question)[0] ?? null;
        $this->assertNotNull($plan, 'Открывающий вопрос должен иметь план: '.$question);

        return DialogueFrame::fromPlan($plan, $question, 'ru', 'ok', '');
    }

    private function resolve(string $question, string $utterance): FollowUpResolution
    {
        return $this->resolver->resolve($utterance, $this->frameOf($question), '');
    }

    /**
     * @return list<QueryPlan>
     */
    private function plansOf(string $question, string $utterance): array
    {
        $resolution = $this->resolve($question, $utterance);

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance.' — '.($resolution->question ?? ''));

        return $resolution->plans;
    }

    // ---------------------------------------------------------------- «они»: участники прошлого рейтинга

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function rankings(): array
    {
        return [
            'категории' => ['Топ-5 категорий по выручке за ноябрь', 'category', 'revenue'],
            'магазины' => ['Топ-3 магазина по выручке за октябрь', 'warehouse', 'revenue'],
            'товары по марже' => ['Топ-10 товаров по марже за ноябрь', 'product_name', 'margin'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function shareReplies(): array
    {
        return [
            'какую долю вместе дают' => ['а какую долю от всей выручки сети они вместе дают?'],
            'доля в процентах' => ['а какой процент от всей выручки они составляют вместе?'],
            'без связки' => ['какую долю выручки они дают в сумме?'],
            'про их долю' => ['а какова их доля в общей выручке суммарно?'],
            'сколько вместе от всей' => ['а сколько они дают вместе от всей выручки?'],
        ];
    }

    #[DataProvider('rankings')]
    public function test_the_share_of_the_previous_rows_is_taken_from_the_ranking_the_person_saw(string $question, string $dimension, string $measure): void
    {
        foreach (self::shareReplies() as $name => [$utterance]) {
            $plan = $this->plansOf($question, $utterance)[0];

            $this->assertSame('run_pivot_query', $plan->tool, $name);
            $this->assertTrue($plan->arguments['share_of_whole'], $name);
            $this->assertSame($dimension, $plan->arguments['within_top']['dimension'], $name.': участники — строки прошлого рейтинга');
            $this->assertSame($measure, $plan->arguments['within_top']['measure'], $name);
            $this->assertArrayNotHasKey('dimensions', $plan->arguments, $name.': строки складываются в одно число');
            $this->assertArrayNotHasKey('limit', $plan->arguments, $name);
        }
    }

    public function test_the_members_keep_the_window_of_the_ranking_and_the_share_keeps_it_too(): void
    {
        $plan = $this->plansOf('Топ-5 категорий по выручке за ноябрь', 'а какую долю от всей выручки сети они вместе дают?')[0];

        $this->assertSame('2026-11-01', $plan->arguments['period_start']);
        $this->assertSame('2026-11-01', $plan->arguments['within_top']['period_start']);
        $this->assertSame('2026-11-30', $plan->arguments['within_top']['period_end']);
        $this->assertSame(5, $plan->arguments['within_top']['limit']);
        $this->assertSame(['revenue'], $plan->arguments['measures']);
    }

    public function test_a_share_over_a_single_selection_keeps_its_filter(): void
    {
        $plan = $this->plansOf('Выручка магазина 5 за ноябрь', 'а какую долю от сети он составляет?')[0];

        $this->assertTrue($plan->arguments['share_of_whole']);
        $this->assertSame('warehouse', $plan->arguments['filters'][0]['column']);
        $this->assertArrayNotHasKey('within_top', $plan->arguments);
    }

    public function test_a_share_with_nothing_to_take_it_of_is_clarified_not_guessed(): void
    {
        $resolution = $this->resolve('Какая выручка за ноябрь', 'а какую долю они вместе дают?');

        $this->assertSame(FollowUpResolution::CLARIFY, $resolution->kind);
        $this->assertStringContainsString('Долю чего посчитать', (string) $resolution->question);
    }

    public function test_a_measure_asked_about_them_keeps_the_same_rows(): void
    {
        foreach (['а какая у них маржа?', 'а что с маржой у них?', 'покажи их маржу'] as $utterance) {
            $plan = $this->plansOf('Топ-5 категорий по выручке за ноябрь', $utterance)[0];

            $this->assertSame(['margin'], $plan->arguments['measures'], $utterance);
            $this->assertSame('category', $plan->arguments['within_top']['dimension'], $utterance.': те же пять категорий, а не топ по марже');
            $this->assertSame('revenue', $plan->arguments['within_top']['measure'], $utterance);
        }
    }

    public function test_without_a_reference_a_new_measure_makes_a_new_ranking(): void
    {
        $plan = $this->plansOf('Топ-5 категорий по выручке за ноябрь', 'а по марже?')[0];

        $this->assertArrayNotHasKey('within_top', $plan->arguments);
        $this->assertSame('margin', $plan->arguments['order_by']);
    }

    public function test_the_rows_stay_the_same_when_the_window_changes(): void
    {
        $plan = $this->plansOf('Топ-5 категорий по выручке за ноябрь', 'а в октябре они?')[0];

        $this->assertSame('2026-10-01', $plan->arguments['period_start']);
        $this->assertSame('2026-11-01', $plan->arguments['within_top']['period_start'], 'участники — ноябрьские, период расчёта — октябрь');
    }

    // ---------------------------------------------------------------- «он»: показатель и окно прошлого ответа

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function comparisons(): array
    {
        return [
            'а в октябре и на сколько процентов он изменился' => ['а в октябре и на сколько процентов он изменился?', '2026-10-01', '2026-10-31', '2026-11-01'],
            'а в сентябре — насколько он вырос' => ['а в сентябре и насколько он вырос?', '2026-09-01', '2026-09-30', '2026-11-01'],
            'на сколько он изменился по сравнению с октябрём' => ['а на сколько он изменился по сравнению с октябрём?', '2026-11-01', '2026-11-30', '2026-10-01'],
            'как он изменился относительно сентября' => ['как он изменился относительно сентября?', '2026-11-01', '2026-11-30', '2026-09-01'],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_a_change_asked_about_the_previous_figure_compares_two_windows_of_the_same_measure(string $utterance, string $currentStart, string $currentEnd, string $againstStart): void
    {
        $plans = $this->plansOf('Какой средний чек по сети за ноябрь?', $utterance);

        $this->assertCount(2, $plans, $utterance);
        $this->assertSame('run_pivot_query', $plans[0]->tool);
        $this->assertSame(['average_check'], $plans[0]->arguments['measures'], 'показатель прошлого ответа унаследован');
        $this->assertSame($currentStart, $plans[0]->arguments['period_start']);
        $this->assertSame($currentEnd, $plans[0]->arguments['period_end']);
        $this->assertSame($againstStart, $plans[1]->arguments['period_start']);
        $this->assertSame(['average_check'], $plans[1]->arguments['measures']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function referencesToTheFigure(): array
    {
        return [
            'он — средний чек' => ['Какой средний чек по сети за ноябрь?', 'а в октябре и на сколько процентов он изменился?', 'average_check'],
            'она — выручка' => ['Выручка по сети за ноябрь', 'а в октябре и на сколько процентов она изменилась?', 'revenue'],
            'оно — число чеков' => ['Сколько было чеков за ноябрь по всей сети', 'а в октябре и насколько оно изменилось?', 'orders_count'],
            'это — маржа' => ['Маржа по сети за ноябрь', 'а в октябре и насколько это изменилось?', 'margin'],
            'такой же показатель' => ['Какой средний чек по сети за ноябрь?', 'а в октябре и насколько такой же показатель изменился?', 'average_check'],
        ];
    }

    #[DataProvider('referencesToTheFigure')]
    public function test_whatever_the_figure_is_called_the_reference_carries_its_measure_into_the_comparison(string $question, string $utterance, string $measure): void
    {
        $plans = $this->plansOf($question, $utterance);

        if (in_array($measure, ['revenue', 'margin'], true)) {
            // Выручка и маржа без разрезов идут инструментом сравнения: оба процента готовы.
            $this->assertSame('get_sales_analytics', $plans[0]->tool, $utterance);
            $this->assertSame('comparison', $plans[0]->arguments['metric'], $utterance);
        } else {
            $this->assertCount(2, $plans, $utterance);

            foreach ($plans as $plan) {
                $this->assertSame([$measure], $plan->arguments['measures'], $utterance);
            }
        }

        $this->assertSame('2026-10-01', $plans[0]->arguments['period_start'], $utterance.': названное окно — то, о чём спрашивают');
    }

    public function test_a_change_of_revenue_goes_to_the_comparison_tool_with_a_ready_percent(): void
    {
        $plans = $this->plansOf('Выручка по сети за ноябрь', 'а в октябре и на сколько процентов она изменилась?');

        $this->assertCount(1, $plans);
        $this->assertSame('get_sales_analytics', $plans[0]->tool);
        $this->assertSame('comparison', $plans[0]->arguments['metric']);
        $this->assertSame('2026-10-01', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-11-01', $plans[0]->arguments['compare_start']);
        $this->assertSame('2026-11-30', $plans[0]->arguments['compare_end']);
    }

    public function test_a_change_without_a_named_window_is_measured_against_the_previous_equal_window(): void
    {
        $plans = $this->plansOf('Какой средний чек по сети за ноябрь?', 'а на сколько он изменился?');

        $this->assertCount(2, $plans);
        $this->assertSame('2026-11-01', $plans[0]->arguments['period_start']);
        $this->assertSame('2026-10-01', $plans[1]->arguments['period_start']);
        $this->assertSame('2026-10-31', $plans[1]->arguments['period_end']);
    }

    public function test_the_change_keeps_the_store_of_the_previous_answer(): void
    {
        $plans = $this->plansOf('Какой средний чек магазина 5 за ноябрь?', 'а в октябре и на сколько процентов он изменился?');

        $this->assertCount(2, $plans);

        foreach ($plans as $plan) {
            $this->assertContains('warehouse', array_column($plan->arguments['filters'] ?? [], 'column'), 'отбор по магазину остаётся в обоих окнах');
        }
    }

    public function test_the_same_window_on_both_sides_is_not_a_comparison(): void
    {
        $resolution = $this->resolve('Какой средний чек по сети за ноябрь?', 'а на сколько он изменился по сравнению с ноябрём?');

        $this->assertSame(FollowUpResolution::CLARIFY, $resolution->kind);
    }

    public function test_a_question_of_its_own_about_growth_is_not_taken_for_a_change_of_the_previous_figure(): void
    {
        // Ссылки на прошлый ответ нет: «на сколько изменилась выручка в октябре» — самостоятельный вопрос, его разбирает общий путь.
        $resolution = $this->resolve('Какой средний чек по сети за ноябрь?', 'а на сколько изменилась выручка в октябре?');

        $this->assertNotSame(FollowUpResolution::CLARIFY, $resolution->kind);
        $this->assertNotSame(2, count($resolution->plans));
    }

    public function test_a_long_independent_question_is_not_an_edit_even_with_a_lead_and_a_word_about_change(): void
    {
        $resolution = $this->resolve('Какой средний чек по сети за ноябрь?', 'а как изменилась выручка по магазинам Худжанда за октябрь по сравнению с сентябрём и какая доля у Исфары');

        $this->assertSame(FollowUpResolution::NONE, $resolution->kind);
    }

    // ---------------------------------------------------------------- смена предмета

    public function test_a_new_subject_drops_the_ranking_that_was_built_for_the_old_one_and_keeps_period_and_measure(): void
    {
        $question = 'Сколько стоит 1 банка горошка на магазинах, покажи все бренды и сколько стоит';

        foreach (['а майонез Calve?', 'а майонез?', 'теперь майонез'] as $utterance) {
            $plan = $this->plansOf($question, $utterance)[0];
            $subject = array_values(array_filter($plan->arguments['filters'], static fn (array $filter): bool => in_array($filter['column'], ['category', 'product_name'], true)));

            $this->assertNotEmpty($subject, $utterance);
            $this->assertSame('last_30_days', $plan->arguments['period'], $utterance.': период остаётся');
            $this->assertSame(['average_price', 'quantity'], $plan->arguments['measures'], $utterance.': показатель остаётся');

            $within = $plan->arguments['within_top']['filters'] ?? [];
            $this->assertNotContains('Горошек консервированный', array_column($within, 'value'), $utterance.': участники старого предмета сняты');
        }
    }

    public function test_a_new_store_keeps_the_subject_and_its_ranking(): void
    {
        $plan = $this->plansOf('Сколько стоит 1 банка горошка на магазинах, покажи все бренды и сколько стоит', 'а в магазине 5?')[0];

        $this->assertSame('Горошек консервированный', $plan->arguments['within_top']['filters'][0]['value'], 'предмет прежний — участники прежние');
    }

    // ---------------------------------------------------------------- магазин у инструмента, который не сводная таблица

    /**
     * @return array<string, array{0: string}>
     */
    public static function storeSwitches(): array
    {
        return [
            'то же для магазина' => ['теперь то же самое для магазина 4'],
            'а по магазину' => ['а по магазину 4?'],
            'только магазин' => ['магазин 4'],
            'а в магазине' => ['а в магазине 4?'],
        ];
    }

    #[DataProvider('storeSwitches')]
    public function test_the_store_is_switched_for_a_tool_that_takes_it_as_an_argument(string $utterance): void
    {
        $previous = new QueryPlan('inventory_analytics', ['action' => 'overview', 'period' => 'last_90_days', 'warehouse' => 'Магазин Амид- 3 (13 мкр.)'], 'Считаю остаток', 'тест');
        $frame = DialogueFrame::fromPlan($previous, 'Покажи остаток в деньгах в магазине 3', 'ru', 'ok', '');

        $resolution = $this->resolver->resolve($utterance, $frame, '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);
        $plan = $resolution->plans[0];
        $this->assertSame('inventory_analytics', $plan->tool);
        $this->assertSame('Магазин Амид- 4 (Шелкокомбинат)', $plan->arguments['warehouse']);
        $this->assertSame('overview', $plan->arguments['action'], 'остальное — прежнее');
        $this->assertSame('last_90_days', $plan->arguments['period']);
    }

    public function test_the_store_is_switched_for_a_tool_that_takes_a_filter_list(): void
    {
        $previous = new QueryPlan('analyze_trend', ['measure' => 'revenue', 'grain' => 'month', 'period' => 'last_90_days', 'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 3 (13 мкр.)']]], 'Считаю', 'тест');
        $frame = DialogueFrame::fromPlan($previous, 'динамика выручки магазина 3', 'ru', 'ok', '');

        $resolution = $this->resolver->resolve('а для магазина 4?', $frame, '');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $this->assertSame([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 4 (Шелкокомбинат)']], $resolution->plans[0]->arguments['filters']);
        $this->assertSame('month', $resolution->plans[0]->arguments['grain']);
    }

    public function test_a_tool_that_cannot_take_a_store_is_not_pretended_to_switch(): void
    {
        $previous = new QueryPlan('customer_retention', ['period' => 'last_90_days'], 'Считаю', 'тест');
        $frame = DialogueFrame::fromPlan($previous, 'удержание клиентов', 'ru', 'ok', '');

        $this->assertSame(FollowUpResolution::NONE, $this->resolver->resolve('а для магазина 4?', $frame, '')->kind);
    }
}
