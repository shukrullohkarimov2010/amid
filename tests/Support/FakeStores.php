<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\KnowsTheStores;

/**
 * Справочник магазинов для тестов разбора вопроса.
 *
 * Названия повторяют устройство настоящих: формат, город и район в одном
 * слове за другим. Распределительный центр заведён намеренно — у него есть
 * остатки и нет продаж, и отбор по городу не должен его цеплять.
 */
final class FakeStores implements KnowsTheStores
{
    /** @param  list<array{name: string, city: string, format: string, is_distribution_center: bool}>|null  $stores */
    public function __construct(private readonly ?array $stores = null) {}

    public function stores(): array
    {
        return $this->stores ?? [
            ['name' => 'Гипермаркет Москва Северный', 'city' => 'Москва', 'format' => 'Гипермаркет', 'is_distribution_center' => false],
            ['name' => 'Супермаркет Москва Заречный', 'city' => 'Москва', 'format' => 'Супермаркет', 'is_distribution_center' => false],
            ['name' => 'Экспресс Москва Парковый', 'city' => 'Москва', 'format' => 'Экспресс', 'is_distribution_center' => false],
            ['name' => 'Гипермаркет Омск Северный', 'city' => 'Омск', 'format' => 'Гипермаркет', 'is_distribution_center' => false],
            ['name' => 'Супермаркет Нижний Новгород Заречный', 'city' => 'Нижний Новгород', 'format' => 'Супермаркет', 'is_distribution_center' => false],
            ['name' => 'Супермаркет Химки Заречный', 'city' => 'Химки', 'format' => 'Супермаркет', 'is_distribution_center' => false],
            ['name' => 'РЦ Центральный', 'city' => 'Домодедово', 'format' => 'Распределительный центр', 'is_distribution_center' => true],
        ];
    }
}
