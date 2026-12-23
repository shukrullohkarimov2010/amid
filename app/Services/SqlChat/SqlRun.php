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
     * @param  list<string>  $reviews  проверки отказа и уточнения кодом, которые сработали (для журнала пробелов)
     * @param  list<array{kind: string, error: string, sql?: string}>  $problems  что возвращалось модели на исправление (и, для журнала, сам запрос)
     * @param  list<string>  $dropped  условия, которые код снял с запроса (слово формы, незаземлённое слово), с причиной — первой строкой ответа
     * @param  list<string>  $probes  оговорки, посчитанные кодом вторым запросом (доля выручки без себестоимости и т. п.)
     * @param  list<string>  $unresolved  слова отбора по названию, которые не подтверждены, а исправить запрос не удалось
     * @param  int|null  $totalRows  сколько строк в результате всего (полный COUNT до предела строк); null — как вернулось
     * @param  list<string>  $notes  пояснения кода к составу ответа: что попало в отбор, какие ещё единицы есть
     * @param  string|null  $joinFailure  соединение размножило строки и исправить его не удалось: чисел нет, есть объяснение
     * @param  list<array{column: string, exists: bool}>  $missingDimensions  условия вопроса, которых нет в выполненном запросе (exists — колонка в данных есть)
     * @param  list<string>  $headlines  то, без чего ответ поймут неверно (расчёт не прошёл проверку, считано не по всему): первыми строками
     */
    public function __construct(
        public SqlPlan $plan,
        public ?ValidatedSql $validated = null,
        public ?SqlResult $result = null,
        public array $diagnostics = [],
        public ?string $failure = null,
        public ?array $absent = null,
        public array $problems = [],
        public array $dropped = [],
        public array $probes = [],
        public array $unresolved = [],
        public ?int $totalRows = null,
        public array $notes = [],
        public array $missingDimensions = [],
        public ?string $joinFailure = null,
        public array $reviews = [],
        public array $headlines = [],
    ) {}

    public function hasResult(): bool
    {
        return $this->result !== null;
    }
}
