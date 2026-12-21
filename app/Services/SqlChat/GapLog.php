<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Журнал пробелов SQL-чата: отказ после проверки, уточнение, исчерпанные попытки исправить SQL, пустой результат после диагностики.
 *
 * Одна строка JSON на случай в `storage/logs/sqlchat-gaps.jsonl`: вопрос, интерпретация, класс сбоя и что проверено. Данных пользователя
 * сверх вопроса, паролей и результатов запросов здесь нет. Файл ограничен ротацией: при превышении размера он переименовывается в
 * `.1` (прежние копии сдвигаются), лишние удаляются. Журнал — входной поток для разбора новыми вопросами: из него делают общие механизмы.
 */
final class GapLog
{
    public const REFUSAL_AFTER_CHECK = 'refusal_after_check';

    public const CLARIFICATION = 'clarification';

    public const FIX_BUDGET_EXHAUSTED = 'sql_fix_budget_exhausted';

    public const EMPTY_AFTER_DIAGNOSTICS = 'empty_after_diagnostics';

    public const JOIN_FAILED = 'join_failed';

    public const UNRESOLVED_WORD = 'unresolved_word';

    public const MISSING_DIMENSION = 'missing_dimension';

    /**
     * @param  array<string, mixed>  $checked  что проверено: представления, колонки, ошибки; без данных пользователя
     */
    public static function record(string $class, string $question, ?string $interpretation, array $checked = []): void
    {
        if (! config('sqlchat.gaps.enabled', true)) {
            return;
        }

        $path = (string) config('sqlchat.gaps.path');

        try {
            $directory = dirname($path);

            if (! is_dir($directory)) {
                mkdir($directory, 0775, true);
            }

            self::rotate($path);

            $line = json_encode([
                'at' => now()->toIso8601String(),
                'class' => $class,
                'question' => mb_substr($question, 0, 300),
                'interpretation' => $interpretation === null ? null : mb_substr($interpretation, 0, 300),
                'checked' => self::clean($checked),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Журнал не должен ломать ответ.
        }
    }

    /**
     * Короткие строки и списки: длинные тексты обрезаются, секретов в них не бывает (пароли и токены вычищаются на всякий случай).
     *
     * @param  array<string, mixed>  $checked
     * @return array<string, mixed>
     */
    private static function clean(array $checked): array
    {
        array_walk_recursive($checked, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = (string) preg_replace('/(password|passwd|token|secret|api[_-]?key)\s*[=:]\s*\S+/iu', '$1=***', mb_substr($value, 0, 600));
            }
        });

        return $checked;
    }

    private static function rotate(string $path): void
    {
        $limit = max(1024, (int) config('sqlchat.gaps.max_bytes', 2097152));

        if (! is_file($path) || filesize($path) < $limit) {
            return;
        }

        $keep = max(1, (int) config('sqlchat.gaps.keep', 2));

        if (is_file("{$path}.{$keep}")) {
            unlink("{$path}.{$keep}");
        }

        for ($index = $keep - 1; $index >= 1; $index--) {
            if (is_file("{$path}.{$index}")) {
                rename("{$path}.{$index}", $path.'.'.($index + 1));
            }
        }

        rename($path, "{$path}.1");
    }
}
