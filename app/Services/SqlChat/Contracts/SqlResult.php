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

    /** Общий итог до LIMIT выносится из рейтинга только при совпадении во всех строках. */
    public function matchesTotal(): ?int
    {
        $total = $this->rows[0]['matches_total'] ?? null;
        if (count($this->columns) < 2 || ! is_scalar($total) || ! ctype_digit((string) $total)) {
            return null;
        }
        foreach ($this->rows as $row) {
            if (($row['matches_total'] ?? null) !== $total) {
                return null;
            }
        }

        return (int) $total;
    }
}
