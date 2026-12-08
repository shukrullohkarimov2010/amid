<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class ValidCaBundlePath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)
            || str_contains($value, '..')
            || ! in_array(strtolower(pathinfo($value, PATHINFO_EXTENSION)), ['pem', 'crt', 'cer'], true)
            || is_link($value)
            || ! file_exists($value)
            || ! is_file($value)
            || ! is_readable($value)
            || ! $this->isAllowedPath($value)) {
            $fail('Укажите существующий доступный CA-файл .pem, .crt или .cer из разрешённого каталога.');
        }
    }

    private function isAllowedPath(string $path): bool
    {
        $realPath = realpath($path);
        if ($realPath === false) {
            return false;
        }

        foreach (config('one-c.ca_allowed_paths', []) as $directory) {
            $realDirectory = realpath((string) $directory);
            if ($realDirectory === false) {
                continue;
            }

            $prefix = rtrim($realDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            if (str_starts_with($realPath, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
