<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Contracts;

/**
 * Результат выполненного запроса: колонки, типы и строки (не больше предела), как их вернула витрина.
 */
final readonly class SqlResult
{
    /**
     * @param  list<string>  $columns
     * @param  list<string>  $types  типы ClickHouse в порядке колонок
     * @param  list<array<string, scalar|null>>  $rows  строки как ассоциативные массивы
     */
    public function __construct(
        public array $columns,
        public array $types,
        public array $rows,
        public float $seconds,
        public bool $truncated,
    ) {}

    public function isEmpty(): bool
    {
        return $this->rows === [];
    }
}
