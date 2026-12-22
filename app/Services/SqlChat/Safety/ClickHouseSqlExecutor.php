<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Safety;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\UnsafeQueryException;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlExecutionException;
use JsonException;

final class ClickHouseSqlExecutor implements SqlExecutor
{
    public function __construct(
        private readonly SemanticCatalog $catalog,
        private readonly SqlValidator $validator,
        private readonly ClickHouseService $warehouse,
    ) {}

    public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
    {
        $user = auth()->user();
        if ($user !== null && ! $user->hasRole('admin') && ! $user->can('module.analytics')) {
            throw SqlAccessDeniedException::noAnalytics();
        }

        $sql = $this->validator->validate($sql->sql);
        $with = AccessScope::runFor($user, fn (): string => AccessScope::run(
            $scope ?? AccessScope::unrestricted(),
            fn (): string => $this->catalog->withClause($sql->views, AccessScope::active()),
        ));
        $query = preg_match('/^with /i', $sql->sql)
            ? $with.', '.substr($sql->sql, 5)
            : $with.' '.$sql->sql;

        try {
            $payload = $this->warehouse->readChatResult($query);
        } catch (DataSourceUnavailableException $e) {
            if ($e->reason() === DataSourceUnavailableException::REASON_NETWORK) {
                throw $e;
            }
            throw new SqlExecutionException(match ($e->reason()) {
                DataSourceUnavailableException::REASON_MEMORY, DataSourceUnavailableException::REASON_LIMIT_EXCEEDED,
                DataSourceUnavailableException::REASON_TIMEOUT => 'Превышен лимит ресурсов. Упрости запрос без изменения периода.',
                DataSourceUnavailableException::REASON_SCHEMA_MISSING => 'ClickHouse не нашёл колонку или таблицу. Используй только колонки представлений из каталога, без имён баз.',
                DataSourceUnavailableException::REASON_SYNTAX => 'ClickHouse отклонил запрос по синтаксису или типам. Проверь GROUP BY (каждая невычисляемая колонка в нём), типы в сравнениях и псевдонимы агрегатов.',
                default => 'ClickHouse отклонил запрос. Проверь имена колонок, группировку, типы и псевдонимы агрегатов.',
            }, previous: $e);
        } catch (UnsafeQueryException|JsonException $e) {
            throw new SqlExecutionException('Витрина не смогла вернуть проверяемый результат.', previous: $e);
        }

        if (! isset($payload['meta'], $payload['data']) || ! is_array($payload['data']) || ! is_array($payload['meta'])) {
            throw new SqlExecutionException('Неверная структура результата.');
        }

        $columns = array_column($payload['meta'], 'name');
        $types = array_column($payload['meta'], 'type');
        if ($columns === [] || count(array_unique($columns)) !== count($types) || count($types) !== count($payload['meta'])) {
            throw new SqlExecutionException('Дай каждому столбцу уникальный псевдоним.');
        }
        $rows = array_slice($payload['data'], 0, $sql->limit);
        foreach ($rows as $row) {
            if (! is_array($row) || array_keys($row) !== $columns || array_filter($row, 'is_array')) {
                throw new SqlExecutionException('Нужны скалярные значения и разные имена колонок.');
            }
        }

        // Обрезан только результат, дошедший до предела: у свёртки в одну строку rows_before_limit_at_least считает входные строки.
        return new SqlResult($columns, $types, $rows, (float) ($payload['statistics']['elapsed'] ?? 0),
            count($rows) >= $sql->limit && ($payload['rows_before_limit_at_least'] ?? count($payload['data'])) > count($rows));
    }
}
