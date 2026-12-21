<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Safety;

use App\Services\SqlChat\UnsafeSqlException;

final class SqlTokens
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        if (strlen($sql) > config('sqlchat.max_query_length') || ! mb_check_encoding($sql, 'UTF-8')) {
            throw new UnsafeSqlException('Слишком длинный запрос или неверная кодировка.');
        }

        $tokens = [];
        $depth = 0;
        $pattern = <<<'REGEX'
        ~\G(?:[ \t\r\n]+|'(?:[^'\\\x00-\x1F]++|''|\\['\\])*+'|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?|[0-9]+(?:\.[0-9]+)?|!=|<>|<=|>=|[(),=<>+*%]|-(?!-)|/(?!\*))~
        REGEX;
        for ($offset = 0; $offset < strlen($sql); $offset += strlen($token)) {
            if (! preg_match($pattern, $sql, $match, 0, $offset)) {
                throw new UnsafeSqlException('Допустим только один SELECT без комментариев, имён баз и кавычек вокруг имён.');
            }
            $token = $match[0];
            if (trim($token) === '') {
                continue;
            }
            $tokens[] = $token;
            $depth += match ($token) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth < 0 || $depth > config('sqlchat.max_nesting') || count($tokens) > config('sqlchat.max_tokens')) {
                throw new UnsafeSqlException('Проверь скобки и упрости запрос.');
            }
        }
        if ($depth !== 0 || $tokens === []) {
            throw new UnsafeSqlException('Нужен полный запрос SELECT.');
        }

        return $tokens;
    }
}
