<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\KnowsAllStores;
use App\Services\Authorization\StoreScope;

/**
 * Полный справочник магазинов для тестов области доступа: его можно дополнять на лету, как выгрузка из 1С.
 *
 * Названия выдуманы и повторяют только устройство настоящих: номер филиала и город в скобках. Город в справочнике
 * пуст, пока тест не задаст его явно, — так же, как в витрине, где он выводится из названия.
 */
final class FakeAllStores implements KnowsAllStores
{
    /** @var list<array{name: string, city: string, format: string, is_distribution_center: bool}> */
    private array $stores;

    /**
     * @param  list<array{name: string, city: string, format: string, is_distribution_center: bool}>|null  $stores
     */
    public function __construct(?array $stores = null)
    {
        $this->stores = $stores ?? [
            self::store('Лавка Север- 1 (Ф1 Берёзовка1)'),
            self::store('Лавка Север- 2 (Ф2 Берёзовка2)'),
            self::store('Лавка Юг- 3 (Ф3 Липовка1)'),
            self::store('Лавка Юг- 4'),
            self::store('Лавка Запад- 5', city: 'Осиновка'),
            self::store('РЦ Центральный', distributionCenter: true),
        ];
    }

    /**
     * @return array{name: string, city: string, format: string, is_distribution_center: bool}
     */
    public static function store(string $name, string $city = '', string $format = '', bool $distributionCenter = false): array
    {
        return ['name' => $name, 'city' => $city, 'format' => $format, 'is_distribution_center' => $distributionCenter];
    }

    /**
     * Магазин появился в справочнике: выгрузка добавила строку, кода никто не менял.
     */
    public function add(string $name, string $city = '', string $format = ''): void
    {
        $this->stores[] = self::store($name, $city, $format);
    }

    public function stores(): array
    {
        return array_values(array_filter($this->stores, static fn (array $store): bool => StoreScope::allows($store['name'])));
    }

    public function allStores(): array
    {
        return $this->stores;
    }
}
