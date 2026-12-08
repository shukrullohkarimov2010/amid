<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Адрес сервера базы данных: имя хоста или IP, и ничего больше.
 *
 * Без схемы, пути, пробелов и порта — порт задаётся отдельным полем. Запрещены
 * адреса, по которым базы не бывает и которыми подменяют цель: link-local
 * (169.254.0.0/16, fe80::/10 — там живёт метаданные облака), «этот хост»
 * 0.0.0.0, мультикаст и широковещательные. Loopback и частные сети разрешены:
 * обменная база обычно стоит внутри сети.
 *
 * Если задан список ONE_C_SQL_ALLOWED_HOSTS (config one-c.sql_allowed_hosts),
 * адрес обязан в него входить: точное совпадение или маска «*.example.com».
 * Пустой список — без ограничения, кроме запретов выше.
 */
final class SafeDatabaseHost implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            $fail('Укажите адрес сервера базы данных.');

            return;
        }

        if (strlen($value) > 255 || preg_match('/[\s\x00-\x1F\x7F]/u', $value) === 1) {
            $fail('Адрес сервера не должен содержать пробелов и управляющих символов.');

            return;
        }

        if (preg_match('~[/\\\\@?#\[\]=;,]~', $value) === 1) {
            $fail('Укажите только имя сервера или IP-адрес: без схемы, пути, логина и порта.');

            return;
        }

        $host = strtolower($value);

        if (str_contains($host, ':')) {
            // Двоеточие в адресе допустимо только у IPv6; «host:3306» — это порт.
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                $fail('Укажите только имя сервера или IP-адрес: порт вводится в отдельном поле.');

                return;
            }

            if ($this->isForbiddenIpv6($host)) {
                $fail('Этот адрес запрещён: link-local, неопределённые и мультикаст-адреса не подходят.');

                return;
            }
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if ($this->isForbiddenIpv4($host)) {
                $fail('Этот адрес запрещён: link-local, 0.0.0.0, мультикаст и широковещательные адреса не подходят.');

                return;
            }
        } elseif (! $this->isValidHostname($host)) {
            $fail('Укажите корректное имя сервера или IP-адрес.');

            return;
        }

        if (! $this->isAllowedByList($host)) {
            $fail('Этот сервер не входит в список разрешённых администратором.');
        }
    }

    private function isValidHostname(string $host): bool
    {
        if (strlen($host) > 253) {
            return false;
        }

        $labels = explode('.', rtrim($host, '.'));

        foreach ($labels as $label) {
            if (preg_match('/^[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?$/', $label) !== 1) {
                return false;
            }
        }

        // «2852039166», «0xa9fea9fe», «169.254.43518» — сокращённые записи IPv4,
        // которые системный resolver разбирает как адрес. Настоящее имя
        // заканчивается меткой, не похожей на число.
        $last = (string) end($labels);

        return preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $last) !== 1;
    }

    private function isForbiddenIpv4(string $address): bool
    {
        $ip = ip2long($address);

        if ($ip === false) {
            return true;
        }

        $ip = (int) sprintf('%u', $ip);

        // [от, до]: 0.0.0.0/8, 169.254.0.0/16, 224.0.0.0/4 (мультикаст),
        // 240.0.0.0/4 (зарезервировано, включая 255.255.255.255).
        $forbidden = [
            [0, 16777215],
            [2851995648, 2852061183],
            [3758096384, 4294967295],
        ];

        foreach ($forbidden as [$start, $end]) {
            if ($ip >= $start && $ip <= $end) {
                return true;
            }
        }

        return false;
    }

    private function isForbiddenIpv6(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }

        if ($packed === str_repeat("\0", 16)) {
            return true;
        }

        // IPv4 внутри IPv6 («::ffff:169.254.169.254») проверяется как IPv4.
        if (substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            return $this->isForbiddenIpv4((string) inet_ntop(substr($packed, 12)));
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);

        // fe80::/10 — link-local; ff00::/8 — мультикаст.
        return ($first === 0xFE && ($second & 0xC0) === 0x80) || $first === 0xFF;
    }

    private function isAllowedByList(string $host): bool
    {
        $allowed = $this->allowedHosts();

        if ($allowed === []) {
            return true;
        }

        foreach ($allowed as $entry) {
            if ($entry === $host) {
                return true;
            }

            if (str_starts_with($entry, '*.') && strlen($entry) > 2) {
                $suffix = substr($entry, 1);

                if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function allowedHosts(): array
    {
        $configured = config('one-c.sql_allowed_hosts', []);

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $entry): string => strtolower(trim((string) $entry)),
            $configured,
        ), static fn (string $entry): bool => $entry !== ''));
    }
}
