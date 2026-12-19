<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;

/**
 * Итог цикла «спланировать — проверить — выполнить — исправить».
 */
final readonly class SqlRun
{
    /**
     * @param  list<string>  $diagnostics  факты о пустом или нулевом результате
     * @param  array{start: string, end: string, last: string}|null  $absent  запрошенное окно целиком за последним загруженным днём
     * @param  list<array{kind: string, error: string}>  $problems  что возвращалось модели на исправление
     */
    public function __construct(
        public SqlPlan $plan,
        public ?ValidatedSql $validated = null,
        public ?SqlResult $result = null,
        public array $diagnostics = [],
        public ?string $failure = null,
        public ?array $absent = null,
        public array $problems = [],
    ) {}

    public function hasResult(): bool
    {
        return $this->result !== null;
    }
}
