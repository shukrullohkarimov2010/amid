<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * «Какая цена у товара MILK-00001» отвергалось как «в данных нет такого товара» при том, что артикул
 * в справочнике есть: рубеж «название с цифрой — код или модель» искал его в наименованиях, а артикулы
 * лежат в отдельной колонке. Найдено сверкой планировщика с тестовой базой (distributor_warehouse_test).
 */
class ExistingArticleIsNotRefusedTest extends TestCase
{
    private function planner(): QueryPlanner
    {
        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment(skus: ['MILK-00001', 'CHEM-00001'])),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    public function test_an_existing_article_after_the_word_product_is_not_refused(): void
    {
        $this->assertNull($this->planner()->missingEntity('Какая цена у товара MILK-00001?'));
        $this->assertNull($this->planner()->missingEntity('Сколько товара CHEM-00001 на складе'));
    }

    public function test_an_unknown_article_is_still_refused(): void
    {
        $this->assertSame('MILK-99999', $this->planner()->missingEntity('Какая цена у товара MILK-99999?'));
    }

    public function test_a_model_name_with_a_digit_is_still_refused_when_it_is_not_in_the_names(): void
    {
        $this->assertNotNull($this->planner()->missingEntity('Какая выручка по товару Тест-1'));
    }

    /**
     * «Сколько товара MILK-00001 на складе X»: план читал остатки склада по категориям и артикул
     * молча терял — ответом был остаток всего склада, а не названного товара.
     */
    public function test_a_named_article_filters_the_warehouse_stock_plan(): void
    {
        $assortment = new FakeAssortment(skus: ['MILK-00001'], warehouses: ['Гипермаркет Север', 'РЦ Центральный']);
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static fn (): bool => true,
        );

        $plan = $planner->planAll('Сколько товара MILK-00001 на складе Гипермаркет Север?')[0] ?? null;

        $this->assertNotNull($plan);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertContains(
            ['column' => 'sku', 'operator' => 'eq', 'value' => 'MILK-00001'],
            $plan->arguments['filters'],
            'Артикул обязан попасть в отбор, иначе остаток товара подменяется остатком склада.',
        );
    }
}
