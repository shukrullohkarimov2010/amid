<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use RuntimeException;

/** Ответ планировщика не разобран: не JSON или нет обязательных полей. Текст возвращается модели для исправления. */
final class PlanFormatException extends RuntimeException {}
