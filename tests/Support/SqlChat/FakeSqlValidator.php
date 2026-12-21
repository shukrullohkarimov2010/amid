<?php

declare(strict_types=1);

namespace Tests\Support\SqlChat;

use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\UnsafeSqlException;

/**
 * Проверка SQL для тестов: отвергает запросы, где есть слово из списка, остальные пропускает с LIMIT.
 */
final class FakeSqlValidator implements SqlValidator
{
    /** @var list<string> */
    public array $seen = [];

    /**
     * @param  list<string>  $forbidden
     */
    public function __construct(private readonly array $forbidden = ['DROP', 'secret_table'], private readonly array $views = ['sales']) {}

    public function validate(string $sql): ValidatedSql
    {
        $this->seen[] = $sql;

        foreach ($this->forbidden as $word) {
            if (stripos($sql, $word) !== false) {
                throw new UnsafeSqlException("Запрос использует недопустимое: {$word}.");
            }
        }

        $columns = [];

        foreach ($this->views as $view) {
            $columns[$view] = array_values(array_filter(
                ['revenue', 'margin', 'cost', 'quantity', 'quantity_pcs', 'quantity_kg', 'date', 'category', 'product_name', 'unit', 'store_number'],
                static fn (string $column): bool => preg_match('/\b'.$column.'\b/i', $sql) === 1,
            ));
        }

        return new ValidatedSql($sql.' LIMIT 200', $this->views, $columns, 200);
    }
}
