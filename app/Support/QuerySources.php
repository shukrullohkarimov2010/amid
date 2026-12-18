<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Откуда пришёл ответ из журнала запросов: понятная подпись, цвет и вид метки.
 *
 * Один справочник для кольца «Источники ответов» и таблицы «Последние обращения»: подпись и цвет одного источника
 * не должны расходиться. Неизвестный источник показывается как есть, нейтральным цветом.
 */
final class QuerySources
{
    /** @var array<string, array{0: string, 1: string, 2: string}> источник => [подпись, цвет, вид метки] */
    private const KNOWN = [
        'llm' => ['Ответ модели', '#2f7d24', ''],
        'structured_fallback' => ['Разбор моделью, проверено кодом', '#2f7d24', ''],
        'clickhouse' => ['Витрина данных', '#2f7d24', ''],
        'cache' => ['Из кэша', '#2a6fdb', 'cache'],
        'documents' => ['Документы', '#2a6fdb', 'cache'],
        'files' => ['Файлы', '#f2b200', 'policy'],
        'policy' => ['Правила доступа', '#f2b200', 'policy'],
        'clarification' => ['Уточнение', '#7a4de0', 'clarification'],
        'error' => ['Ошибка', '#e57373', 'error'],
    ];

    public static function label(string $source): string
    {
        return self::KNOWN[$source][0] ?? $source;
    }

    public static function color(string $source): string
    {
        return self::KNOWN[$source][1] ?? '#9aa59a';
    }

    /** Суффикс класса метки: пусто — зелёная, иначе cache | policy | clarification | error. */
    public static function badge(string $source): string
    {
        return self::KNOWN[$source][2] ?? 'policy';
    }
}
