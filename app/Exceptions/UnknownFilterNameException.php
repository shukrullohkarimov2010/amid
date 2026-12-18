<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * Название магазина или категории из формы не найдено в данных или подходит нескольким записям.
 *
 * Наследует InvalidArgumentException, чтобы прежние обработчики ошибок формы продолжали работать; поле нужно, чтобы
 * сообщение встало под тем полем формы, где название введено.
 */
final class UnknownFilterNameException extends InvalidArgumentException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }
}
