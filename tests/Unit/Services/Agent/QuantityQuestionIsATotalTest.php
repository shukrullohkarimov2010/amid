<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * «Сколько единиц товара продано» — это одно число, а не рейтинг товаров.
 *
 * Слово «товара» в обороте «единиц товара» называет то, что считают, но
 * читалось как просьба разбить по товарам: приходил список из двадцати
 * позиций вместо суммы — а без слова «единиц» и с глаголом «продано»
 * вопрос не получал плана вовсе и отвечался «нет товара с названием
 * „продано“».
 */
class QuantityQuestionIsATotalTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-13');

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function totals(): array
    {
        return [
            'единиц товара продано' => ['сколько единиц товара продано в июле 2026', 'quantity'],
            'единиц товара продали' => ['сколько единиц товара продали за месяц', 'quantity'],
            'штук товаров' => ['сколько штук товаров продали', 'quantity'],
            'разных товаров' => ['сколько разных товаров продавалось в июле 2026', 'sku_count'],
            'уникальных артикулов' => ['сколько уникальных артикулов продали за месяц', 'sku_count'],
        ];
    }

    #[DataProvider('totals')]
    public function test_a_count_of_goods_is_a_single_total(string $question, string $measure): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, "Нет плана для «{$question}».");
        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertSame($measure, $plan->arguments['measures'][0]);
        $this->assertArrayNotHasKey('dimensions', $plan->arguments, 'итог не должен раскладываться по товарам');
    }

    public function test_a_real_breakdown_by_product_is_still_a_breakdown(): void
    {
        $plan = $this->planner->planAll('сколько единиц продано по товарам за месяц')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertContains('product_name', $plan->arguments['dimensions'] ?? []);
    }
}
