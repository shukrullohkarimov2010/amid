<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Contracts;

/**
 * SQL модели после проверки: один безопасный SELECT только по разрешённым логическим представлениям.
 */
final readonly class ValidatedSql
{
    /**
     * @param  string  $sql  проверенный запрос с принудительным LIMIT (без точки с запятой)
     * @param  list<string>  $views  какие логические представления он использует
     * @param  array<string, list<string>>  $columns  представление => использованные его колонки (для оговорок по колонкам)
     * @param  int  $joins  сколько соединений в самом внешнем SELECT
     * @param  list<array{alias: string, text: string, cols: list<string>, many: bool, type: string, keys: list<string>}>  $joinSources  источники соединения внешнего SELECT: текст, ключи ON, сторона «много»
     */
    public function __construct(
        public string $sql,
        public array $views,
        public array $columns,
        public int $limit,
        public int $joins = 0,
        public array $joinSources = [],
    ) {}
}
