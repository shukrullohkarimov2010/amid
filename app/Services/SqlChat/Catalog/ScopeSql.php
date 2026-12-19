<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Services\Analytics\SqlEscaper;

/**
 * Условия прав роли в SQL: список разрешённых значений колонки. Пустой список — не разрешено ничего.
 */
final class ScopeSql
{
    /**
     * @param  list<string>  $allowed
     */
    public static function inList(string $column, array $allowed): string
    {
        if ($allowed === []) {
            return '(1 = 0)';
        }

        return sprintf('%s IN (%s)', $column, implode(', ', array_map(SqlEscaper::literal(...), $allowed)));
    }
}
