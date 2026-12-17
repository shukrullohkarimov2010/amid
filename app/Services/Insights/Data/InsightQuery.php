<?php

declare(strict_types=1);

namespace App\Services\Insights\Data;

/**
 * Описание одного чтения для источника данных движка причин: какой показатель, по каким разрезам и за какие окна.
 *
 * Разрезы названы ролями (`store`, `category`, `item`), а не столбцами: роль в столбец превращает источник по слою
 * (`config/semantic-layer.php → insights.dimensions` и `access.store_columns`). Ограничение пользователя сюда не
 * входит: его ставит единственная точка сборки условий (`QueryCompiler::compileWhere`) под действующей областью доступа.
 */
final class InsightQuery
{
    /**
     * @param  list<string>  $groupBy  роли разрезов: `store`, `category`, `item`
     * @param  array{current: array{start: string, end: string}, basis: array{start: string, end: string}}  $windows
     * @param  array<string, list<string>>  $restrict  роль => допустимые значения (по всем ролям — «и»)
     * @param  list<array<string, string>>  $cells  ячейки «роль => значение»: строка подходит, если совпала с любой ячейкой целиком
     * @param  int  $limit  0 — без предела; иначе первые строки по убыванию модуля изменения
     */
    public function __construct(
        public readonly string $purpose,
        public readonly string $metric,
        public readonly array $groupBy,
        public readonly array $windows,
        public readonly array $restrict = [],
        public readonly array $cells = [],
        public readonly int $limit = 0,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'purpose' => $this->purpose,
            'metric' => $this->metric,
            'group_by' => $this->groupBy,
            'windows' => $this->windows,
            'restrict' => $this->restrict,
            'cells' => $this->cells,
            'limit' => $this->limit,
        ];
    }
}
