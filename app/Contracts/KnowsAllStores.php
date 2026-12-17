<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Справочник магазинов без учёта области доступа пользователя.
 *
 * `KnowsTheStores::stores()` показывает пользователю только его магазины (названия чужих магазинов — тоже данные).
 * Полный справочник нужен иерархии магазинов, чтобы раскрыть запись «город Х» в названия, и только ей.
 */
interface KnowsAllStores extends KnowsTheStores
{
    /**
     * @return list<array{name: string, city: string, format: string, is_distribution_center: bool}>
     */
    public function allStores(): array;
}
