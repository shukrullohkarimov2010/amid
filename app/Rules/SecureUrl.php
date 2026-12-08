<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class SecureUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Укажите корректный адрес.');

            return;
        }

        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user'], $parts['pass'])) {
            $fail('Адрес должен использовать HTTP или HTTPS без учётных данных в URL.');

            return;
        }

        if (str_contains((string) ($parts['path'] ?? ''), '..')) {
            $fail('Путь адреса не может содержать «..».');

            return;
        }

        $isLocalhost = in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);
        $isAllowedPrivate = $this->isAllowedPrivateIp($host);
        if ($scheme === 'http' && (! $isLocalhost && ! $isAllowedPrivate || ! app()->environment(['local', 'testing']))) {
            $fail('В рабочем окружении требуется HTTPS. HTTP разрешён только для localhost в dev-окружении.');

            return;
        }

        if ($this->isBlockedHost($host, $isLocalhost)) {
            $fail('Адрес указывает на запрещённую внутреннюю сеть.');
        }
    }

    private function isBlockedHost(string $host, bool $isLocalhost): bool
    {
        // Квадратные скобки IPv6 в адресе — синтаксис URL, а не часть хоста:
        // с ними «[fd00::1]» не узнавался ни как IP, ни как имя и оставался
        // непроверенным вовсе.
        $host = trim($host, '[]');

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : (gethostbynamel($host) ?: []);

        foreach ($addresses as $address) {
            if ($this->isAllowedPrivateIp($address)) {
                continue;
            }

            if ($this->isBlockedIp($address, $isLocalhost)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedPrivateIp(string $address): bool
    {
        $allowed = config('one-c.allowed_private_ips', []);

        return in_array($address, $allowed, true);
    }

    private function isBlockedIp(string $address, bool $isLocalhost): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = ip2long($address);
            if ($ip === false) {
                return true;
            }

            $ip = (int) sprintf('%u', $ip);
            $ranges = [
                [167772160, 184549375],
                [2886729728, 2887778303],
                [3232235520, 3232301055],
                [2851995648, 2852061183],
                [0, 16777215],
                // 127.0.0.0/8: не только 127.0.0.1 — вся сеть петли.
                [2130706432, 2147483647],
                // 100.64.0.0/10: адреса операторской NAT, внутренние по смыслу.
                [1681915904, 1686110207],
            ];

            foreach ($ranges as [$start, $end]) {
                if ($ip >= $start && $ip <= $end) {
                    return ! ($isLocalhost && app()->environment(['local', 'testing']) && $address === '127.0.0.1');
                }
            }

            return false;
        }

        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        // IPv4 внутри IPv6 («::ffff:10.0.0.5») проверяется как обычный IPv4:
        // иначе любой внутренний адрес обходил правило в этой записи.
        if ($this->matchesIpv6Prefix($packed, str_repeat("\0", 10)."\xff\xff", 96)) {
            return $this->isBlockedIp(inet_ntop(substr($packed, 12)) ?: '0.0.0.0', $isLocalhost);
        }

        if ($packed === str_repeat("\0", 16)) {
            return true;
        }

        return $this->matchesIpv6Prefix($packed, hex2bin('fc00'), 7)
            || $this->matchesIpv6Prefix($packed, hex2bin('fe80'), 10)
            || ($isLocalhost && ! app()->environment(['local', 'testing']) && $address === '::1');
    }

    private function matchesIpv6Prefix(string $address, string $prefix, int $bits): bool
    {
        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($prefix, 0, $bytes)) {
            return false;
        }

        $remainingBits = $bits % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($prefix[$bytes]) & $mask);
    }
}
