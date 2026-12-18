<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Data\ClickHouseService;

/**
 * Витрина, которая ничего не знает и ни к чему не подключается.
 *
 * Сборщик виджетов при сборке ходит за границами данных (`DataFreshnessProbe`); тест дашбордов подставляет сюда
 * эту заглушку, чтобы случайно не обратиться к настоящему ClickHouse. Читающий запрос возвращает пустой ответ,
 * запись закрыта, запросы запоминаются.
 */
final class SilentWarehouse extends ClickHouseService
{
    /** @var list<string> */
    public array $queries = [];

    public function __construct() {}

    public function readQuery(string $query): array
    {
        $this->queries[] = $query;

        return [];
    }
}
