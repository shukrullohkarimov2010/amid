<?php

declare(strict_types=1);

namespace App\DTO\Agent;

/**
 * Одно расхождение между вопросом и посчитанным: что не так и каким оно должно быть.
 *
 * `reason` — те же слова, которыми прежнее уточнение просит пользователя («разбивку по магазинам»), поэтому текст
 * уточнения не зависит от того, чинится ли расхождение. `expected` — только то, что явно названо в вопросе
 * (показатель, разрез, даты, название в кавычках, число позиций, направление): догадок в нём нет.
 */
final readonly class MeaningFinding
{
    /**
     * @param  array<string, mixed>  $expected  ожидаемое значение; ключи зависят от вида расхождения (см. QueryMeaningGuard)
     */
    public function __construct(
        public MeaningMismatch $kind,
        public string $reason,
        public array $expected = [],
    ) {}
}
