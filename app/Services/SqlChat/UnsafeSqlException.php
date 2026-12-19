<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use RuntimeException;

/** Запрос модели не прошёл проверку безопасности или допустимых представлений. */
final class UnsafeSqlException extends RuntimeException {}
