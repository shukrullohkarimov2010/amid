<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WarehouseResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Магазины с номером в названии района различаются числом, а слово района называет магазин.
 *
 * «Магазин Амид-20 (Ф1 Исфара2)» и «Магазин Амид- 7 (Ф1 Исфара1)» по буквам одинаковы. Вопрос про «Ф1 Исфара2» не находил
 * ни одного, фильтр по магазину молча пропадал, и ответ о категории в магазине приходил итогом по всей сети.
 */
class NumberedDistrictStoreTest extends TestCase
{
    private const STORES = ['Магазин Амид- 7 (Ф1 Исфара1)', 'Магазин Амид-20 (Ф1 Исфара2)', 'Магазин Амид- 8 (Спутник)', 'Магазин Амид- 4 (Шелкокомбинат)'];

    private function resolver(): WarehouseResolver
    {
        return new WarehouseResolver(new FakeAssortment(warehouses: self::STORES));
    }

    public function test_the_number_after_the_district_chooses_the_store(): void
    {
        $this->assertSame(['Магазин Амид-20 (Ф1 Исфара2)'], $this->resolver()->namedIn('сумма продаж по категории «Мука» в магазине Ф1 Исфара2 за октябрь'));
        $this->assertSame(['Магазин Амид- 7 (Ф1 Исфара1)'], $this->resolver()->namedIn('выручка магазина Ф1 Исфара1 за октябрь'));
    }

    public function test_a_district_without_its_number_is_not_guessed(): void
    {
        $this->assertSame([], $this->resolver()->namedIn('выручка магазина Исфара за октябрь'));
    }

    public function test_a_district_word_finds_the_store_that_carries_it(): void
    {
        $this->assertSame(['Магазин Амид- 8 (Спутник)'], $this->resolver()->storesNicknamed('Спутник'));
        $this->assertSame([], $this->resolver()->storesNicknamed('Молоко'));
    }

    public function test_stores_come_in_the_order_they_are_named_whatever_way_each_was_found(): void
    {
        // Первый назван полным названием, второй — районом: порядок обязан быть вопросным, иначе «во сколько раз X к Y» считает Y к X.
        $this->assertSame(
            ['Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид- 8 (Спутник)'],
            $this->resolver()->namedIn('во сколько раз выручка Магазин Амид- 4 (Шелкокомбинат) отличается от выручки магазина Спутник за октябрь'),
        );
        $this->assertSame(
            ['Магазин Амид- 8 (Спутник)', 'Магазин Амид- 4 (Шелкокомбинат)'],
            $this->resolver()->namedIn('во сколько раз выручка магазина Спутник отличается от выручки Магазин Амид- 4 (Шелкокомбинат) за октябрь'),
        );
    }
}
