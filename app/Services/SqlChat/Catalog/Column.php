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

    public function promptLine(): string
    {
        $nullable = str_starts_with($this->type, 'Nullable(');
        $type = match ($nullable ? substr($this->type, 9, -1) : $this->type) {
            'String' => 'S',
            'Date' => 'D',
            'DateTime' => 'T',
            default => $this->isMoney ? 'M' : 'N',
        };

        return $this->name.':'.$type.($nullable ? '?' : '').($this->unit ?? '').' '.$this->description;
    }
}
