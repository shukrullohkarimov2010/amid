<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Читатель витрины для оценки: только чтение, без инструментов приложения.
 */
interface WarehouseReader
{
    public function database(): string;

    public function queryCount(): int;

    /**
     * @return list<array<string, mixed>>
     */
    public function select(string $sql): array;

    public function scalar(string $sql): mixed;
}
