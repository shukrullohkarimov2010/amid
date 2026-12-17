<?php

declare(strict_types=1);

namespace App\Services\Insights;

use RuntimeException;

/**
 * Бюджет анализа исчерпан: очередной запрос не выполняется.
 *
 * Это не сбой, а штатный исход: шаг ловит исключение, записывает «что не проверено» и отдаёт частичный результат.
 */
final class BudgetExhaustedException extends RuntimeException
{
    public const QUERIES = 'queries';

    public const TIME = 'time';

    public function __construct(private readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::TIME => 'Исчерпано время анализа.',
            default => 'Исчерпан лимит запросов анализа.',
        });
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
