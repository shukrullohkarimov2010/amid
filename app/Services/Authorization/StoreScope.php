<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Services\Analytics\SqlEscaper;

/**
 * Ограничение чтения витрины магазинами, доступными пользователю (D-005, контракт C2).
 *
 * Устроено так же, как `CategoryScope`, и применяется в тех же местах: `QueryCompiler` ставит условие по столбцу
 * магазина в каждое обращение к таблице, а `AccessScope::assertScoped` перед отправкой проверяет, что условие стоит
 * в каждом таком обращении. Состояние здесь — только действующее ограничение; кто чем ограничен, решает `AccessScope`.
 */
final class StoreScope
{
    /** @var list<string>|null */
    private static ?array $active = null;

    private static bool $on = false;

    private static ?string $nonce = null;

    /**
     * Выполнить действие под ограничением. null — без нового ограничения: уже действующее не снимается.
     *
     * @template T
     *
     * @param  list<string>|null  $stores
     * @param  callable(): T  $action
     * @return T
     */
    public static function run(?array $stores, callable $action): mixed
    {
        $previousOn = self::$on;
        $previous = self::$active;

        if ($stores !== null) {
            // Вложенное ограничение только сужает: пересечение с действующим.
            self::$active = $previousOn && $previous !== null
                ? array_values(array_intersect($previous, $stores))
                : array_values($stores);
            self::$on = true;
        }

        try {
            return $action();
        } finally {
            self::$on = $previousOn;
            self::$active = $previous;
        }
    }

    /**
     * Выполнить действие без ограничения: только для сведений о самой витрине (даты, число строк), не о магазинах.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    public static function withoutScope(callable $action): mixed
    {
        $previous = self::$on;
        self::$on = false;

        try {
            return $action();
        } finally {
            self::$on = $previous;
        }
    }

    /**
     * Действующее ограничение; null — нет. Пустой список — ничего не разрешено.
     *
     * @return list<string>|null
     */
    public static function active(): ?array
    {
        return self::$on ? (self::$active ?? []) : null;
    }

    /**
     * Метка в тексте запроса: по ней проверяется, что условие поставил компилятор. Строковый литерал, а не
     * комментарий (защита «только чтение» комментарии отклоняет); случайна на процесс.
     */
    public static function marker(): string
    {
        self::$nonce ??= bin2hex(random_bytes(8));

        return "'store-scope:".self::$nonce."'";
    }

    /**
     * Условие по столбцу (или столбцам) магазина; пустая строка — ограничения нет.
     *
     * Несколько столбцов (перемещение «откуда/куда») — разрешены должны быть все: чужой магазин не должен
     * попасть в ответ вторым столбцом.
     *
     * @param  string|list<string>  $columns
     */
    public static function condition(string|array $columns = 'warehouse'): string
    {
        $stores = self::active();

        if ($stores === null) {
            return '';
        }

        if ($stores === []) {
            return sprintf("(1 = 0 AND %s != '')", self::marker());
        }

        $list = implode(', ', array_map(SqlEscaper::literal(...), $stores));
        $parts = array_map(static fn (string $column): string => sprintf('%s IN (%s)', $column, $list), (array) $columns);

        return sprintf("(%s AND %s != '')", implode(' AND ', $parts), self::marker());
    }

    /**
     * То же для приписывания к существующему условию: « AND …» или пустая строка.
     *
     * @param  string|list<string>  $columns
     */
    public static function andCondition(string|array $columns = 'warehouse'): string
    {
        $condition = self::condition($columns);

        return $condition === '' ? '' : ' AND '.$condition;
    }

    /**
     * Разрешён ли магазин действующим ограничением. Без ограничения — да.
     */
    public static function allows(string $store): bool
    {
        $stores = self::active();

        return $stores === null || in_array($store, $stores, true);
    }

    /**
     * Оставить в списке названий только разрешённые магазины. Без ограничения список не меняется.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function filter(array $names): array
    {
        $stores = self::active();

        return $stores === null ? $names : array_values(array_filter($names, static fn (string $name): bool => in_array($name, $stores, true)));
    }

    /**
     * Стабильный отпечаток списка магазинов: входит в хэш области доступа и ключ любого кэша.
     *
     * @param  list<string>|null  $stores  null — без ограничения
     */
    public static function fingerprint(?array $stores): string
    {
        if ($stores === null) {
            return 'all';
        }

        $unique = array_values(array_unique(array_map('strval', $stores)));
        sort($unique);

        return substr(sha1((string) json_encode($unique, JSON_UNESCAPED_UNICODE)), 0, 16);
    }
}
