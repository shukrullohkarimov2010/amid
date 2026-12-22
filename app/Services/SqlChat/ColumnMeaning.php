<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Что означает одна колонка результата: подпись, род величины, единица и валюта.
 *
 * Валюта и единица берутся из каталога по колонке представления, на которую указала модель; сама модель валюту не
 * называет. Колонка без источника в каталоге остаётся «числом без единицы» — ей ничего не приписывается.
 */
final readonly class ColumnMeaning
{
    public const MONEY = 'money';

    public const QUANTITY = 'quantity';

    public const PERCENT = 'percent';

    public const COUNT = 'count';

    public const NUMBER = 'number';

    public const DATE = 'date';

    public const LABEL = 'label';

    /** Колонка с часом суток: это разрез (ось), а не величина. */
    public const HOUR_NAME = '/^(hour|sale_hour|check_hour|hour_of_day)$/iu';

    public function __construct(
        public string $name,
        public string $title,
        public string $kind,
        public ?string $currency,
        public ?string $unit,
        public bool $mixedUnits = false,
    ) {}

    public function isNumeric(): bool
    {
        return in_array($this->kind, [self::MONEY, self::QUANTITY, self::PERCENT, self::COUNT, self::NUMBER], true);
    }

    /**
     * Единица для подписи: «сомони», «кг», «%».
     */
    public function unitLabel(): ?string
    {
        return match ($this->kind) {
            self::MONEY => $this->currency,
            self::PERCENT => '%',
            default => $this->unit,
        };
    }
}
