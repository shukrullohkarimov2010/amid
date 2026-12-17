<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Illuminate\Support\Facades\Http;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Исключение магазинов не обрывается точкой внутри названия, а существующая категория не «объект, которого нет».
 *
 * «Кроме Магазин Амид- 2 (31 мкр.) и Ф5 ДушанбеЦУМ» обрывалось на точке в «мкр.», остаток попадал в обычный отбор, и вопрос
 * отвечался выручкой одного магазина вместо всех остальных. Категория «Белье нижн дом женский» названа в кавычках из
 * нескольких слов и в наименованиях товаров не встречается, поэтому объявлялась отсутствующей.
 */
class ExclusionAndCategoryNamesTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    private const STORES = ['Магазин Амид- 2 (31 мкр.)', 'Магазин Амид-19 (Ф5 ДушанбеЦУМ)', 'Магазин Амид- 4 (Шелкокомбинат)'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(''));
    }

    public function test_a_period_inside_a_store_name_does_not_end_the_exclusion(): void
    {
        $planner = $this->plannerOn(warehouses: self::STORES);
        $method = new \ReflectionMethod($planner, 'splitExclusion');
        $method->setAccessible(true);

        $exclusion = $method->invoke($planner, 'выручка всех магазинов за октябрь, кроме магазин амид- 2 (31 мкр.) и ф5 душанбецум');

        $this->assertEqualsCanonicalizing(['Магазин Амид- 2 (31 мкр.)', 'Магазин Амид-19 (Ф5 ДушанбеЦУМ)'], $exclusion['warehouses']);
    }

    public function test_an_existing_multiword_category_is_not_an_unknown_object(): void
    {
        $planner = $this->plannerOn(categories: ['Белье нижн дом женский']);
        $method = new \ReflectionMethod($planner, 'unknownObjectNamed');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($planner, 'сколько продано товаров категории «Белье нижн дом женский» за ноябрь'));
    }

    public function test_a_quoted_name_that_is_neither_product_nor_category_is_still_unknown(): void
    {
        $planner = $this->plannerOn(categories: ['Белье нижн дом женский']);
        $method = new \ReflectionMethod($planner, 'unknownObjectNamed');
        $method->setAccessible(true);

        $this->assertSame('Лунный свет сказочный', $method->invoke($planner, 'выручка по товару «Лунный свет сказочный»'));
    }

    public function test_a_category_with_a_comma_is_found_in_a_text_without_commas(): void
    {
        // Разбор вопроса убирает запятые из текста, а в названии категории запятая есть.
        $subjects = new SubjectResolver(new FakeAssortment(categories: ['Сметана, жирность 25% и больше']));

        $this->assertSame('Сметана, жирность 25% и больше', $subjects->categoryAtStartOf('сметана жирность 25% и больше в магазине амид-18'));
        $this->assertNull($subjects->categoryAtStartOf('сметана жирностью 10%'));
    }

    public function test_a_quoted_name_with_a_connector_is_not_split_into_two_questions(): void
    {
        $planner = $this->plannerOn(categories: ['Сметана, жирность 25% и больше']);
        $method = new \ReflectionMethod($planner, 'splitByConnectors');
        $method->setAccessible(true);

        $this->assertCount(1, $method->invoke($planner, 'выручка по категории «сметана жирность 25% и больше» за ноябрь'));
        $this->assertCount(2, $method->invoke($planner, 'выручка за ноябрь, а также маржа за октябрь'));
        $this->assertCount(1, $method->invoke($planner, 'выручка по категории «чай, а также кофе» за ноябрь'), 'союз внутри названия в кавычках вопрос не делит');
    }
}
