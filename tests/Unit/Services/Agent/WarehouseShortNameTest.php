<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WarehouseResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Магазин, названный без района в скобках: «Амид-3» вместо «Магазин Амид- 3 (13 мкр.)».
 *
 * Живой случай: «Амид-3» магазином не находился, слово «амид» уходило в отбор по наименованию товара,
 * и ответ был выручкой товаров с «Амид» в названии, а не магазина.
 */
final class WarehouseShortNameTest extends TestCase
{
    private WarehouseResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $assortment = new FakeAssortment(warehouses: [
            'Магазин Амид- 3 (13 мкр.)',
            'Магазин Амид-11 (32 мкр.)',
            'Магазин Амид-31 (Центр)',
            'Магазин Амид-5 (Север)',
            'Магазин Амид-5 (Юг)',
        ]);

        $this->resolver = new WarehouseResolver($assortment, new FakeStores);
    }

    public function test_the_short_name_finds_the_store(): void
    {
        $this->assertSame(['Магазин Амид- 3 (13 мкр.)'], $this->resolver->namedIn('сколько заработал магазин Амид-3 за последние 7 дней'));
        $this->assertSame(['Магазин Амид-11 (32 мкр.)'], $this->resolver->namedIn('выручка Амид-11 за ноябрь'));
    }

    public function test_the_number_must_be_named_whole(): void
    {
        $this->assertSame(['Магазин Амид-31 (Центр)'], $this->resolver->namedIn('выручка Амид-31 за ноябрь'));
        $this->assertSame([], $this->resolver->namedIn('выручка Амид-1 за ноябрь'));
    }

    public function test_a_short_name_shared_by_two_stores_names_neither(): void
    {
        $this->assertSame([], $this->resolver->namedIn('выручка магазина Амид-5 за ноябрь'));
    }

    public function test_a_number_of_days_next_to_the_brand_is_not_a_store(): void
    {
        $this->assertSame([], $this->resolver->namedIn('товары Амид за 3 дня'));
    }
}
