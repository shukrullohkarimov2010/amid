<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class ReadOnlyViolationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('1C read-only operation was rejected.');
    }
}
