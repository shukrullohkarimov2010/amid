<?php

namespace Tests\Unit\Services\Agent;

use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Названное в реплике продолжения («теперь только <магазин>», «а по категории X?») находится так же, как в полном вопросе.
 *
 * Слова названия магазина дублировались отбором по товару (сумма магазина превращалась в сумму товаров с этими словами),
 * а категория без названного периода плана не получала, и диалог отвечал «не получилось применить все условия».
 */
class FollowUpDeltaEntitiesTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(''));
    }

    public function test_the_words_of_a_named_store_are_not_a_product_filter(): void
    {
        $planner = $this->plannerOn(warehouses: ['Магазин Амид-10 (Ф3 Истаравшан1)', 'Магазин Амид- 4 (Шелкокомбинат)']);
        $method = new \ReflectionMethod($planner, 'withoutStoreWordsAsProducts');
        $method->setAccessible(true);

        $kept = $method->invoke($planner, [
            ['column' => 'product_name', 'operator' => 'words_start', 'value' => ['истаравшан', 'амид']],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид-10 (Ф3 Истаравшан1)'],
        ]);

        $this->assertSame([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид-10 (Ф3 Истаравшан1)']], $kept);
    }

    public function test_a_real_product_word_next_to_a_store_is_kept(): void
    {
        $planner = $this->plannerOn(warehouses: ['Магазин Амид- 4 (Шелкокомбинат)']);
        $method = new \ReflectionMethod($planner, 'withoutStoreWordsAsProducts');
        $method->setAccessible(true);

        $kept = $method->invoke($planner, [
            ['column' => 'product_name', 'operator' => 'word_starts', 'value' => 'молок'],
            ['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 4 (Шелкокомбинат)'],
        ]);

        $this->assertCount(2, $kept);
    }
}
