<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

/**
 * Колонка логического представления: имя, тип ClickHouse, смысл, единица и валюта.
 */
final readonly class Column
{
    public function __construct(
        public string $name,
        public string $type,
        public string $description,
        public ?string $unit = null,
        public bool $isMoney = false,
    ) {}

    /**
     * Валюта колонки: деньги в данных — только сомони.
     */
    public function currency(): ?string
    {
        return $this->isMoney ? (string) config('sqlchat.currency', 'сомони') : null;
    }

    /**
     * Строка для подсказки модели: «revenue (Float64, сомони) — выручка».
     */
    public function promptLine(): string
    {
        $facts = array_filter([$this->type, $this->currency(), $this->unit]);

        return sprintf('%s (%s) — %s', $this->name, implode(', ', $facts), $this->description);
    }
}
