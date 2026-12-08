<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Вопросы о самих магазинах идут в справочник, остальные вопросы со словом
 * «магазин» — туда, куда шли раньше.
 *
 * Ветка справочника стоит выше счёта значений разреза и берёт слово
 * «магазин», которое в других вопросах называет только разрез. Поэтому
 * проверяются обе стороны: что она берёт своё и что не берёт чужое.
 * Проверка идёт без языковой модели — маршрут детерминирован.
 */
final class StoreQuestionsRoutingTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $assortment = new FakeAssortment;

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
        );
    }

    /** @return array<string, array{string}> */
    public static function aboutTheStoresThemselves(): array
    {
        return [
            'сколько магазинов' => ['сколько у нас магазинов'],
            'сколько в городе' => ['сколько магазинов в Москве'],
            'перечень по городу' => ['покажи магазины в Омске'],
            'без глагола' => ['магазины в Москве'],
            'сколько гипермаркетов' => ['сколько гипермаркетов'],
            'средняя площадь' => ['какая средняя площадь магазина'],
            'самый большой' => ['какой магазин самый большой'],
            'самый маленький' => ['какой магазин самый маленький'],
            'самые большие' => ['какие самые большие магазины'],
            'самый старый' => ['какой магазин самый старый'],
            'открыт позже всех' => ['какой магазин открыт позже всех'],
            'формат' => ['какие форматы магазинов у нас есть'],
            'города' => ['в каких городах есть магазины'],
            'центры' => ['сколько распределительных центров'],
            'площадь названного магазина' => ['какая площадь у гипермаркета Омск Северный'],
            'когда открыт названный магазин' => ['когда открыт магазин Гипермаркет Омск Северный'],
        ];
    }

    #[DataProvider('aboutTheStoresThemselves')]
    public function test_a_question_about_the_stores_reaches_the_directory(string $question): void
    {
        $plan = $this->planner->plan($question);

        $this->assertNotNull($plan, "«{$question}» не получил плана");
        $this->assertSame('store_directory', $plan->tool, "«{$question}» ушёл в {$plan->tool}");
        $this->assertSame('list', $plan->arguments['action']);
    }

    /** @return array<string, array{string}> */
    public static function perSquareMetre(): array
    {
        return [
            'на квадратный метр' => ['выручка на квадратный метр по магазинам'],
            'с метра' => ['у какого магазина выручка с метра выше всего'],
            'по городам' => ['выручка на метр по городам'],
            'эффективность' => ['эффективность магазинов на квадратный метр'],
        ];
    }

    #[DataProvider('perSquareMetre')]
    public function test_sales_per_square_metre_use_the_directory_and_its_areas(string $question): void
    {
        $plan = $this->planner->plan($question);

        $this->assertNotNull($plan, "«{$question}» не получил плана");
        $this->assertSame('store_directory', $plan->tool);
        $this->assertSame('performance', $plan->arguments['action']);
        $this->assertSame('revenue_per_m2', $plan->arguments['order_by']);
    }

    public function test_the_worst_per_metre_is_sorted_from_the_bottom(): void
    {
        $plan = $this->planner->plan('у какого магазина самая низкая выручка на метр');

        $this->assertSame('asc', $plan?->arguments['order_direction']);
    }

    public function test_grouping_follows_the_question(): void
    {
        $this->assertSame('city', $this->planner->plan('выручка на метр по городам')?->arguments['group_by']);
        $this->assertSame('format', $this->planner->plan('выручка на метр по форматам магазинов')?->arguments['group_by']);
        $this->assertSame('store', $this->planner->plan('выручка на метр по магазинам')?->arguments['group_by']);
    }

    public function test_the_superlatives_ask_for_the_right_end_and_size(): void
    {
        $biggest = $this->planner->plan('какой магазин самый большой');
        $smallest = $this->planner->plan('какой магазин самый маленький');
        $oldest = $this->planner->plan('какой магазин самый старый');
        $newest = $this->planner->plan('какой магазин самый новый');

        $this->assertSame(['area', 'desc', 1], [$biggest->arguments['order_by'], $biggest->arguments['order_direction'], $biggest->arguments['limit']]);
        $this->assertSame(['area', 'asc'], [$smallest->arguments['order_by'], $smallest->arguments['order_direction']]);
        $this->assertSame(['opened', 'asc'], [$oldest->arguments['order_by'], $oldest->arguments['order_direction']]);
        $this->assertSame(['opened', 'desc'], [$newest->arguments['order_by'], $newest->arguments['order_direction']]);
    }

    public function test_department_codes_come_from_the_department_directory(): void
    {
        $plan = $this->planner->plan('покажи коды отделов');

        $this->assertSame('store_directory', $plan?->tool);
        $this->assertSame('departments', $plan->arguments['action']);
    }

    /** @return array<string, array{string, string}> */
    public static function notAboutTheDirectory(): array
    {
        return [
            'выручка по магазинам' => ['выручка по магазинам за прошлый месяц', 'run_pivot_query'],
            'топ магазинов' => ['топ 5 магазинов по выручке', 'run_pivot_query'],
            'какой магазин продал больше всего' => ['какой магазин продал больше всего', 'run_pivot_query'],
            'недобор' => ['какие магазины недобирают', 'analyze_underperformance'],
            'склад' => ['сколько складов', 'describe_data'],
            'отделы' => ['какие отделы есть', 'get_inventory'],
            'остатки на складе' => ['что лежит на складе РЦ Центральный', 'get_inventory'],
            'товар в магазинах' => ['сколько молока в магазинах', 'run_pivot_query'],
        ];
    }

    #[DataProvider('notAboutTheDirectory')]
    public function test_other_questions_with_the_word_store_keep_their_route(string $question, string $expected): void
    {
        $plan = $this->planner->plan($question);

        $this->assertNotNull($plan, "«{$question}» потерял план");
        $this->assertSame($expected, $plan->tool, "«{$question}» ушёл в {$plan->tool} вместо {$expected}");
    }
}
