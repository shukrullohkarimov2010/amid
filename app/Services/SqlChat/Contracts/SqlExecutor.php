<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Contracts;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\SqlExecutionException;

/**
 * Выполнение проверенного запроса в витрине: только чтение, таймаут, предел строк, права роли вшиты в представления.
 */
interface SqlExecutor
{
    /**
     * @throws SqlExecutionException ошибка витрины с текстом, понятным модели для исправления запроса
     * @throws DataSourceUnavailableException витрина недоступна
     */
    public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult;
}
