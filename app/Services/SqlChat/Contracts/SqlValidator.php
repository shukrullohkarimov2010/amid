<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Contracts;

use App\Services\SqlChat\UnsafeSqlException;

/**
 * Проверка SQL, который написала модель. Ничего не исполняет.
 */
interface SqlValidator
{
    /**
     * @throws UnsafeSqlException с понятным по-русски объяснением, что не так (оно возвращается модели для исправления)
     */
    public function validate(string $sql): ValidatedSql;
}
