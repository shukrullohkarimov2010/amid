<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WarehouseResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Полностью названный магазин не отдаёт свои слова на поиск других магазинов.
 *
 * Найдено сгенерированной проверкой: в «выручка кроме Магазин Амид-19 (Ф5 ДушанбеЦУМ) и Магазин Амид-17 (8мкр-Миёна)»
 * числа «19», «5» и «мкр» из названий складывались в третий магазин «Магазин Амид- 5 (19 мкр.)», он тоже выпадал из итога,
 * и ответ был на 8,4 млн меньше настоящего.
 */
class FullStoreNamesTest extends TestCase
{
    private const STORES = [
        'Магазин Амид-19 (Ф5 ДушанбеЦУМ)',
        'Магазин Амид- 5 (19 мкр.)',
        'Магазин Амид-17 (8мкр-Миёна)',
        'Магазин Амид-13 (8 мкр.)',
    ];

    private function resolver(): WarehouseResolver
    {
        return new WarehouseResolver(new FakeAssortment(warehouses: self::STORES));
    }

    public function test_two_stores_named_in_full_are_exactly_those_two(): void
    {
        $found = $this->resolver()->namedIn('выручка всех магазинов за ноябрь, кроме Магазин Амид-19 (Ф5 ДушанбеЦУМ) и Магазин Амид-17 (8мкр-Миёна)');

        $this->assertSame(['Магазин Амид-19 (Ф5 ДушанбеЦУМ)', 'Магазин Амид-17 (8мкр-Миёна)'], $found);
    }

    public function test_one_store_in_full_is_still_one_store(): void
    {
        $this->assertSame(['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'], $this->resolver()->namedIn('выручка магазина Магазин Амид-19 (Ф5 ДушанбеЦУМ) за ноябрь'));
    }

    public function test_a_short_form_beside_a_full_name_is_still_found(): void
    {
        $found = $this->resolver()->namedIn('сравни Магазин Амид-19 (Ф5 ДушанбеЦУМ) и Амид-5 за ноябрь');

        $this->assertContains('Магазин Амид-19 (Ф5 ДушанбеЦУМ)', $found);
        $this->assertContains('Магазин Амид- 5 (19 мкр.)', $found);
    }
}
