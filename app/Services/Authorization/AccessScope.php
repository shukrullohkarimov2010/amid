<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Exceptions\CategoryScopeViolationException;
use App\Models\User;
use App\Models\UserStoreScope;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlServerSupplyLoader;
use App\Services\Analytics\StoreHierarchy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Единая область доступа пользователя к витрине: категории и магазины (контракт C2).
 *
 * Значение неизменяемо: `categories` — закреплённые категории, `stores` — названия магазинов после раскрытия
 * иерархии (регион, город, группа, магазин); `null` в любом из измерений — без ограничения. `hash` стабилен и входит
 * в ключ любого кэша, чьё содержимое зависит от прав.
 *
 * Применяется в одном месте — `QueryCompiler::compileWhere` (условие ставится прямо в SQL), а перед отправкой
 * `assertScoped` проверяет, что оно стоит в каждом обращении к таблице витрины по обоим измерениям.
 *
 * Обратная совместимость: у пользователя нет строк в `user_store_scopes` (или таблицы ещё нет) — `stores = null`,
 * то есть поведение прежнее; ограничение по магазинам включается только явной записью.
 */
final class AccessScope
{
    public readonly string $hash;

    private static bool $storeScopesTableKnown = false;

    /**
     * @param  list<string>|null  $categories
     * @param  list<string>|null  $stores
     */
    public function __construct(
        public readonly ?array $categories = null,
        public readonly ?array $stores = null,
    ) {
        $this->hash = $categories === null && $stores === null
            ? 'all'
            : substr(sha1(CategoryScope::fingerprint($categories).'|'.StoreScope::fingerprint($stores)), 0, 16);
    }

    public static function unrestricted(): self
    {
        return new self;
    }

    /**
     * Область пользователя. Пользователь null — внутренний вызов без человека (консоль, очередь): ограничения нет.
     */
    public static function forUser(?User $user): self
    {
        return new self(CategoryScope::forUser($user), self::storesFor($user));
    }

    /**
     * Область пользователя с категориями, которые инструмент вычислил сам (выбор для права «Номенклатура» или «Остатки
     * и склады» поверх закреплённых). Магазины — те же, что у пользователя.
     *
     * @param  list<string>|null  $categories
     */
    public static function of(?User $user, ?array $categories): self
    {
        return new self($categories, self::storesFor($user));
    }

    /**
     * Область для кода, который не получает пользователя параметром (справочники планировщика).
     *
     * Действующая `run()` главнее; иначе — область вошедшего пользователя запроса; без пользователя ограничения нет.
     * Магазины пользователя учитываются и тогда, когда действует «категорийный» `CategoryScope::run` без магазинов:
     * справочник не должен показать больше, чем видит сам пользователь.
     */
    public static function forCurrentRequest(): self
    {
        return new self(CategoryScope::forCurrentRequest(), StoreScope::active() ?? self::storesFor(self::currentUser()));
    }

    /**
     * Область, действующая в этот момент внутри `run()`; null в обоих измерениях — ограничения нет.
     */
    public static function active(): self
    {
        return new self(CategoryScope::active(), StoreScope::active());
    }

    /**
     * Выполнить действие под областью. Вложенная область только сужает действующую.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    public static function run(self $scope, callable $action): mixed
    {
        return CategoryScope::run($scope->categories, fn (): mixed => StoreScope::run($scope->stores, $action));
    }

    /**
     * Выполнить действие под областью пользователя.
     *
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    public static function runFor(?User $user, callable $action): mixed
    {
        return self::run(self::forUser($user), $action);
    }

    /**
     * Ограничен ли пользователь хоть в одном измерении.
     */
    public static function restricts(?User $user): bool
    {
        return self::forUser($user)->isRestricted();
    }

    public function isRestricted(): bool
    {
        return $this->categories !== null || $this->stores !== null;
    }

    public function limitsStores(): bool
    {
        return $this->stores !== null;
    }

    /**
     * Та же ли это область (категории и магазины целиком). Порядок названий значения не имеет.
     */
    public function equals(self $other): bool
    {
        return $this->hash === $other->hash;
    }

    /**
     * @return array{categories: list<string>|null, stores: list<string>|null, hash: string}
     */
    public function toArray(): array
    {
        return ['categories' => $this->categories, 'stores' => $this->stores, 'hash' => $this->hash];
    }

    /**
     * Условия области для таблицы в сыром запросе: « AND …» по категории и по магазину либо пустая строка.
     *
     * Условие по категории ставится, как раньше, только при действующем ограничении по категориям. Условие по магазину —
     * при ограничении по магазинам и только у таблицы со столбцом магазина.
     */
    public static function andCondition(string $table, string $categoryColumn = 'category'): string
    {
        $columns = self::storeColumns($table);

        return self::categoryConditionFor($table, $categoryColumn, ' AND ').($columns === [] ? '' : StoreScope::andCondition($columns));
    }

    /**
     * Условие по категории, если у таблицы есть такая колонка. Таблица без неё в сыром запросе условия по категории
     * не получает (как и раньше): обращение без метки отклонит проверка перед отправкой.
     */
    private static function categoryConditionFor(string $table, string $column, string $prefix): string
    {
        $schema = app(AnalyticsSchema::class);

        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column)) {
            return '';
        }

        $condition = CategoryScope::condition($column);

        return $condition === '' ? '' : $prefix.$condition;
    }

    /**
     * Те же условия без ведущего « AND »: для подстановки в подзапрос, где своё « WHERE ».
     */
    public static function condition(string $table, string $categoryColumn = 'category'): string
    {
        $columns = self::storeColumns($table);

        return implode(' AND ', array_filter([
            self::categoryConditionFor($table, $categoryColumn, ''),
            $columns === [] ? '' : StoreScope::condition($columns),
        ], static fn (string $condition): bool => $condition !== ''));
    }

    /**
     * Столбцы магазина таблицы витрины; пусто — таблица по магазинам не делится.
     *
     * @return list<string>
     */
    public static function storeColumns(string $table, ?AnalyticsSchema $schema = null): array
    {
        $schema ??= app(AnalyticsSchema::class);
        $configured = config('semantic-layer.access.store_columns_by_table.'.$table);

        if (is_array($configured) && $configured !== []) {
            return array_values(array_map('strval', $configured));
        }

        $columns = [];

        foreach ((array) config('semantic-layer.access.store_columns', ['warehouse']) as $column) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, (string) $column)) {
                $columns[] = (string) $column;
            }
        }

        return $columns;
    }

    /**
     * Справочник сетевого уровня: таблица без столбца магазина, которую можно читать при любом ограничении по магазинам.
     */
    public static function isNetworkLevel(string $table): bool
    {
        return in_array($table, (array) config('semantic-layer.access.network_level_tables', []), true);
    }

    /**
     * Проверка перед отправкой запроса: условие по категории (`CategoryScope`) и по магазину стоит в каждом обращении
     * к таблице витрины; таблица без столбца магазина, не признанная справочником сетевого уровня, при ограничении
     * по магазинам недоступна.
     *
     * @throws CategoryScopeViolationException
     */
    public static function assertScoped(string $query): void
    {
        CategoryScope::assertScoped($query);

        if (StoreScope::active() === null) {
            return;
        }

        $schema = app(AnalyticsSchema::class);
        $tables = implode('|', array_map('preg_quote', array_unique([...$schema->tables(), ...SqlServerSupplyLoader::ENTITIES])));

        if (preg_match_all('/\b(?:from|join)\s+[`"]?(?:\w+[`"]?\.[`"]?)?('.$tables.')\b/i', $query, $found) === 0) {
            return;
        }

        $withStoreColumn = 0;

        foreach ($found[1] as $table) {
            $table = strtolower($table);

            if (self::storeColumns($table, $schema) !== []) {
                $withStoreColumn++;
            } elseif (! self::isNetworkLevel($table)) {
                throw CategoryScopeViolationException::tableHasNoStore($table);
            }
        }

        if ($withStoreColumn > substr_count($query, StoreScope::marker())) {
            throw CategoryScopeViolationException::unscopedStores();
        }
    }

    /**
     * Магазины пользователя: раскрытие записей `user_store_scopes` через иерархию магазинов. null — без ограничения.
     *
     * @return list<string>|null
     */
    private static function storesFor(?User $user): ?array
    {
        if ($user === null || $user->hasRole('admin') || ! self::storeScopesExist()) {
            return null;
        }

        $rows = $user->storeScopes()->get(['scope_type', 'scope_ref']);

        if ($rows->isEmpty()) {
            return null;
        }

        $hierarchy = app(StoreHierarchy::class);
        $stores = [];

        foreach ($rows as $row) {
            if ($row->scope_type === UserStoreScope::TYPE_NETWORK) {
                return null;
            }

            $stores = array_merge($stores, $hierarchy->expand((string) $row->scope_type, (string) $row->scope_ref));
        }

        $unique = array_values(array_unique($stores));
        sort($unique);

        return $unique;
    }

    /**
     * Есть ли таблица областей по магазинам. Миграция добавляется файлом и применяется отдельным решением: пока её нет,
     * ограничения по магазинам нет ни у кого. Найденная таблица запоминается; отсутствие — нет, и проверяется заново.
     */
    private static function storeScopesExist(): bool
    {
        if (self::$storeScopesTableKnown) {
            return true;
        }

        return self::$storeScopesTableKnown = Schema::hasTable('user_store_scopes');
    }

    private static function currentUser(): ?User
    {
        $user = Auth::user() ?? (app()->bound('request') ? request()->user() : null);

        return $user instanceof User ? $user : null;
    }
}
