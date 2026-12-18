<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

/**
 * Итог выполнения спецификации: одно из пяти честных состояний и, если данные есть, результат инструмента.
 *
 * Состояние решает, что увидит человек. Пустой результат и сбой источника — разные вещи, и ни один не превращается
 * в ноль: «нет строк» — это ответ витрины, «проверить не удалось» — отсутствие ответа.
 *
 * @phpstan-type ToolResult array<string, mixed>
 */
final readonly class SpecOutcome
{
    /** Результат получен, строки есть. */
    public const OK = 'ok';

    /** Результат получен, но строк за период нет: это ответ, а не сбой. */
    public const EMPTY = 'empty';

    /** Данные смотрящему не открыты: роль, категории или магазины. Не «нет продаж». */
    public const FORBIDDEN = 'forbidden';

    /** Проверить не удалось: источник недоступен, таймаут, сбой инструмента. Не ноль и не «ок». */
    public const UNVERIFIED = 'unverified';

    /** Спецификация больше не годится: показателя или значения отбора нет в данных. */
    public const INVALID = 'invalid';

    /**
     * @param  array<string, mixed>|null  $result  результат инструмента целиком (у ok и empty)
     */
    public function __construct(
        public string $status,
        public string $message,
        public ?array $result = null,
        public ?string $reason = null,
    ) {}

    public function isOk(): bool
    {
        return $this->status === self::OK;
    }

    /**
     * Данные результата инструмента.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $data = $this->result['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    /**
     * Название состояния для карточки.
     */
    public function label(): string
    {
        return self::labelOf($this->status);
    }

    public static function labelOf(string $status): string
    {
        return match ($status) {
            self::OK => 'Данные получены',
            self::EMPTY => 'За период строк нет',
            self::FORBIDDEN => 'Данные вам не открыты',
            self::INVALID => 'Запрос больше не подходит',
            default => 'Проверить не удалось',
        };
    }
}
