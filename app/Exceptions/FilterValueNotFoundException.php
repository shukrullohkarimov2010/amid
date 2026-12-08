<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Значение отбора не найдено в данных: расчёт не выполняется.
 *
 * Не ошибка и не сбой: AnalyticsBaseTool::guarded() превращает её в успешный ответ
 * с filter_value_not_found, вариантами значений и указанием не называть ноль.
 */
final class FilterValueNotFoundException extends RuntimeException
{
    /**
     * @param  array{resolutions: list<array{column: string, requested: string, resolved: string}>, not_found: list<array<string, mixed>>}  $check
     * @param  callable(): array<string, mixed>|null  $extra  дополнительные поля ответа (период, действие и т. п.)
     */
    public function __construct(
        public readonly string $table,
        public readonly array $check,
        public readonly mixed $extra = null,
    ) {
        parent::__construct('Значение отбора не найдено в данных.');
    }
}
