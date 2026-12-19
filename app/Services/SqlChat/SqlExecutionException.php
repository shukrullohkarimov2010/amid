<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use RuntimeException;

/** Витрина отклонила запрос (синтаксис, неизвестная колонка, таймаут). Текст нужен модели, чтобы исправить запрос. */
final class SqlExecutionException extends RuntimeException {}
