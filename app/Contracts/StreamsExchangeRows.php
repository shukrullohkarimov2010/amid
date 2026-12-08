<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\OneCSetting;
use Generator;

/**
 * Кто умеет читать строки обменной базы — целиком и потоком.
 *
 * Отдельный контракт нужен ради проверяемости, как и ReadsExchangeSchema:
 * правило «в витрине оказывается всё, что было в источнике» проверяется без
 * живой базы MySQL, на подставном источнике, который ведёт себя как настоящий.
 */
interface StreamsExchangeRows
{
    /**
     * Все строки запроса разом. Для небольших выборок: счётчики, итоги, справочники.
     *
     * @return list<array<string, mixed>>
     */
    public function select(OneCSetting $settings, string $sql): array;

    /**
     * Строки запроса потоком, пачками: без OFFSET, без буфера на стороне драйвера.
     *
     * Постраничное чтение через LIMIT/OFFSET заставляло базу сортировать таблицу
     * заново на каждой странице и читало вчетверо медленнее. Здесь запрос идёт
     * один раз, а строки забираются по мере готовности.
     *
     * @return Generator<int, list<array<string, mixed>>>
     */
    public function stream(OneCSetting $settings, string $sql, int $batch = 50000): Generator;
}
