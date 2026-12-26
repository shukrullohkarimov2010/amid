<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Exceptions\CategoryScopeViolationException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Services\Analytics\SqlServerSupplyLoader;
use Illuminate\Support\Facades\Auth;

/**
 * Ограничение чтения витрины закреплёнными за пользователем категориями.
 *
 * Пользователь без права `view_all_categories` видит только закреплённые за ним категории; без закреплённых
 * категорий — ничего. Администратор и обладатели права ограничения не имеют.
 *
 * Ограничение держится на двух уровнях. QueryCompiler добавляет условие по категории в каждый WHERE, а
 * ClickHouseService перед отправкой проверяет, что каждое обращение к таблице витрины это условие содержит:
 * запрос, написанный в обход компилятора, получает исключение, а не чужие данные.
 */
final class CategoryScope
{
    /** @var list<string>|null */
    private static ?array $active = null;

    private static bool $on = false;

    private static ?string $nonce = null;

    /**
     * Категории, которыми ограничен пользователь; null — ограничения нет.
     *
     * Пользователь null — внутренний вызов без человека (консоль, очередь): ограничения нет, как и в проверке документов.
     *
     * @return list<string>|null
     */
    public static function forUser(?User $user): ?array
    {
        if ($user === null || $user->hasRole('admin')) {
            return null;
        }

        $pinned = null;

        if (! $user->can('view_all_categories')) {
            /** @var list<string> $pinned */
            $pinned = $user->assignedCategories()->orderBy('category')->pluck('category')->all();
        }

        // Категории, которыми администратор ограничил право «Аналитика продаж» для роли. С закреплённым — пересечение.
        $byRole = RoleCategoryAccess::forUser($user, 'module.analytics');

        if ($pinned === null) {
            return $byRole;
        }

        return $byRole === null ? $pinned : array_values(array_intersect($pinned, $byRole));
    }

    public static function restricts(?User $user): bool
    {
        return self::forUser($user) !== null;
    }

    /**
     * Выполнить действие под ограничением. null — без нового ограничения: уже действующее не снимается.
     *
     * @template T
     *
     * @param  list<string>|null  $categories
     * @param  callable(): T  $action
     * @return T
     */
    public static function run(?array $categories, callable $action): mixed
    {
        $previousOn = self::$on;
        $previous = self::$active;

        if ($categories !== null) {
            // Вложенное ограничение только сужает: пересечение с действующим.
            self::$active = $previousOn && $previous !== null
                ? array_values(array_intersect($previous, $categories))
                : array_values($categories);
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
     * Выполнить действие без ограничения.
     *
     * Только для сведений о самой витрине, не о товарах: даты первой и последней продажи, дата остатков,
     * общее число строк. Эти числа общие для всех пользователей, кэшируются на всех и не называют категорий.
     * Любое другое чтение под ограничением остаётся закрытым.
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
            // Сведения о самой витрине не принадлежат ни категории, ни магазину: снимается и ограничение по магазинам.
            return StoreScope::withoutScope($action);
        } finally {
            self::$on = $previous;
        }
    }

    /**
     * Область для кода, который не получает пользователя параметром (справочники планировщика).
     *
     * Действующая `run()` главнее; иначе — область вошедшего пользователя запроса; без пользователя
     * (консоль, очередь, проверки) ограничения нет.
     *
     * @return list<string>|null
     */
    public static function forCurrentRequest(): ?array
    {
        $active = self::active();

        if ($active !== null) {
            return $active;
        }

        // Защита, в которой вошёл пользователь, задана middleware запроса (`auth:*` делает её основной),
        // поэтому спрашивается именно основная; запрос — запасной путь.
        $user = Auth::user() ?? (app()->bound('request') ? request()->user() : null);

        return $user instanceof User ? self::forUser($user) : null;
    }

    /**
     * Стабильный отпечаток области: входит в ключ любого кэша, содержимое которого зависит от прав.
     *
     * @param  list<string>|null  $categories  null — без ограничения
     */
    public static function fingerprint(?array $categories): string
    {
        if ($categories === null) {
            return 'all';
        }

        $unique = array_values(array_unique(array_map('strval', $categories)));
        sort($unique);

        return substr(sha1((string) json_encode($unique, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * Действующее ограничение; null — нет.
     *
     * @return list<string>|null
     */
    public static function active(): ?array
    {
        return self::$on ? (self::$active ?? []) : null;
    }

    /**
     * Метка в тексте запроса: по ней проверяется, что условие поставил компилятор. Это строковый литерал,
     * а не комментарий: защита «только чтение» комментарии в запросах отклоняет. Случайна на процесс,
     * чтобы строка из вопроса пользователя не могла сойти за неё.
     */
    public static function marker(): string
    {
        self::$nonce ??= bin2hex(random_bytes(8));

        return "'category-scope:".self::$nonce."'";
    }

    /**
     * Условие по колонке категории; пустая строка — ограничения нет.
     */
    public static function condition(string $column = 'category'): string
    {
        $categories = self::active();

        if ($categories === null) {
            return '';
        }

        // Метка входит в условие самим выражением (она всегда не пуста), поэтому не меняет результата отбора.
        if ($categories === []) {
            return sprintf("(1 = 0 AND %s != '')", self::marker());
        }

        return sprintf(
            "(%s IN (%s) AND %s != '')",
            $column,
            implode(', ', array_map(SqlEscaper::literal(...), $categories)),
            self::marker(),
        );
    }

    /**
     * То же для приписывания к существующему условию: « AND …» или пустая строка.
     */
    public static function andCondition(string $column = 'category'): string
    {
        $condition = self::condition($column);

        return $condition === '' ? '' : ' AND '.$condition;
    }

    /**
     * Проверка перед отправкой: каждое обращение к таблице витрины сопровождено условием.
     *
     * @throws CategoryScopeViolationException
     */
    public static function assertScoped(string $query): void
    {
        if (self::active() === null) {
            return;
        }

        $tables = implode('|', array_map('preg_quote', array_unique([...app(AnalyticsSchema::class)->tables(), ...SqlServerSupplyLoader::ENTITIES])));
        $references = preg_match_all('/\b(?:from|join)\s+[`"]?(?:\w+[`"]?\.[`"]?)?(?:'.$tables.')\b/i', $query);
        $markers = substr_count($query, self::marker());

        if ($references > $markers) {
            throw CategoryScopeViolationException::unscopedQuery();
        }
    }
}
