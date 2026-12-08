<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Models\Department;

final class OneCEntityResolver
{
    private const LIMIT = 50;

    public function __construct(private readonly OneCService $oneC) {}

    public function detectEntity(string $question): string
    {
        $question = mb_strtolower($question);

        return match (true) {
            str_contains($question, 'сотруд') || str_contains($question, 'персонал') => 'employees',
            str_contains($question, 'счет') || str_contains($question, 'накладн') || str_contains($question, 'документ') => 'documents',
            str_contains($question, 'продаж') || str_contains($question, 'заказ') => 'sales',
            default => 'stock',
        };
    }

    /**
     * @return array{entity: string, context: string, records_count: int}
     */
    public function resolve(string $entity, Department $department): array
    {
        $records = $this->oneC->getDepartmentEntity($entity, $department->external_1c_id, self::LIMIT);

        if ($records === []) {
            return [
                'entity' => $entity,
                'context' => "Сущность: {$entity}\nОтдел: {$department->name}\nДанные отсутствуют.",
                'records_count' => 0,
            ];
        }

        $lines = collect($records)->take(self::LIMIT)->map(function (array $record): string {
            return collect($record)
                ->filter(fn (mixed $value): bool => is_scalar($value) || $value === null)
                ->take(12)
                ->map(fn (mixed $value, string|int $key): string => "{$key}: ".($value ?? '—'))
                ->implode('; ');
        })->filter()->values();

        return [
            'entity' => $entity,
            'context' => "Сущность: {$entity}\nОтдел: {$department->name}\nЗаписей: ".count($records)."\n".$lines->implode("\n"),
            'records_count' => count($records),
        ];
    }
}
