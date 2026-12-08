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
use Tests\TestCase;

/**
 * Остатки названного склада читаются с самого склада, как бы ни спросили.
 *
 * «Что лежит на складе РЦ Центральный» маршрут знал и однажды был починен;
 * «сколько единиц лежит на складе РЦ Центральный» — тот же вопрос иными
 * словами — уходил в аналитику запасов, у которой по устройству нет
 * распределительного центра (продаж у него нет), и ответ гласил:
 * «информация о складе РЦ Центральный отсутствует» при 167 217 единиц
 * на этом складе.
 */
class NamedWarehouseStockTest extends TestCase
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
            warehouses: new WarehouseResolver($assortment),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function phrasings(): array
    {
        return [
            'что лежит' => ['что лежит на складе РЦ Центральный'],
            'сколько единиц лежит' => ['сколько единиц лежит на складе РЦ Центральный'],
            'какой остаток' => ['какой остаток на складе РЦ Центральный'],
            'сколько товара' => ['сколько товара на складе Гипермаркет Юг'],
            'запас' => ['какой запас на складе Гипермаркет Север'],
        ];
    }

    #[DataProvider('phrasings')]
    public function test_a_stock_question_about_a_named_warehouse_reads_that_warehouse(string $question): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, "Нет плана для «{$question}».");
        $this->assertSame('get_inventory', $plan->tool);
        $this->assertSame('stock_by_warehouse', $plan->arguments['action']);
        $this->assertNotEmpty($plan->arguments['warehouse']);
    }

    public function test_a_sales_question_about_a_warehouse_is_not_taken_for_stock(): void
    {
        $plan = $this->planner->planAll('какая выручка на складе Гипермаркет Север за месяц')[0] ?? null;

        $this->assertTrue($plan === null || $plan->tool !== 'get_inventory');
    }
}
