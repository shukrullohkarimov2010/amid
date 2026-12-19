<?php

declare(strict_types=1);

namespace Tests\Support\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use Throwable;

/**
 * Исполнитель для тестов: отдаёт заготовленные результаты или исключения по очереди.
 */
final class FakeSqlExecutor implements SqlExecutor
{
    public int $runs = 0;

    /**
     * @param  list<SqlResult|Throwable>  $results
     */
    public function __construct(private array $results = []) {}

    public function push(SqlResult|Throwable $result): self
    {
        $this->results[] = $result;

        return $this;
    }

    public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
    {
        $this->runs++;
        $next = array_shift($this->results) ?? throw new \LogicException('Нет заготовленного результата.');

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $types
     * @param  list<array<string, scalar|null>>  $rows
     */
    public static function result(array $columns, array $types, array $rows): SqlResult
    {
        return new SqlResult($columns, $types, $rows, 0.01, false);
    }
}
