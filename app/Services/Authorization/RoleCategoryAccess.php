<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\RolePermissionCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ограничение права роли категориями витрины.
 *
 * Администратор для роли и права выбирает категории, на которые право действует. Нет выбора — право действует
 * на все категории. С закреплением в карточке пользователя ограничения пересекаются: пользователь видит
 * категорию, только если её разрешают оба.
 */
final class RoleCategoryAccess
{
    /** Права, к которым категории привязываются; для остальных (чат, база знаний, разделы) категория не имеет смысла. */
    public const SCOPABLE = ['module.analytics', 'module.nomenclature', 'module.warehouse'];

    private static ?bool $tableExists = null;

    /**
     * Забыть запомненный ответ о наличии таблицы (после миграции в том же процессе и в тестах).
     */
    public static function forgetTableCheck(): void
    {
        self::$tableExists = null;
    }

    /**
     * Есть ли таблица выбора. Пока миграция не применена, ограничений ролей быть не может, и проверка доступа
     * (она идёт на каждый запрос чата) не должна падать из-за этого.
     */
    public static function available(): bool
    {
        // Положительный ответ запоминается на запрос: проверка идёт на каждый вызов инструмента.
        if (self::$tableExists === true) {
            return true;
        }

        // Отрицательный ответ не запоминается: после миграции таблица должна подхватиться без перезапуска.
        $exists = Schema::hasTable('role_permission_categories');
        self::$tableExists = $exists ?: null;

        return $exists;
    }

    /**
     * Категории роли по праву; null — ограничения нет.
     *
     * @return list<string>|null
     */
    public static function forRole(string $role, string $permission): ?array
    {
        if (! in_array($permission, self::SCOPABLE, true) || ! self::available()) {
            return null;
        }

        /** @var list<string> $categories */
        $categories = RolePermissionCategory::query()
            ->where('role_name', $role)
            ->where('permission', $permission)
            ->orderBy('category')
            ->pluck('category')
            ->all();

        return $categories === [] ? null : $categories;
    }

    /**
     * Категории пользователя по праву: у нескольких ролей объединяются, а роль без ограничения снимает его.
     * Администратор не ограничен.
     *
     * @return list<string>|null null — ограничения нет
     */
    public static function forUser(?User $user, string $permission): ?array
    {
        if ($user === null || $user->hasRole('admin')) {
            return null;
        }

        $roles = $user->getRoleNames()->all();
        $union = [];

        foreach ($roles as $role) {
            $categories = self::forRole((string) $role, $permission);

            if ($categories === null) {
                return null;
            }

            $union = [...$union, ...$categories];
        }

        // Пользователь без роли ограничения от ролей не получает: его права и так пусты.
        return $roles === [] ? null : array_values(array_unique($union));
    }

    /**
     * Ограничено ли право пользователя категориями.
     */
    public static function limits(?User $user, string $permission): bool
    {
        return self::forUser($user, $permission) !== null;
    }

    /**
     * Сохранить выбор: пустой список снимает ограничение.
     *
     * @param  list<string>  $categories
     */
    public static function sync(string $role, string $permission, array $categories): void
    {
        // Без обрезки пробелов: ограничение сравнивает название с витриной точно.
        $categories = array_values(array_unique(array_filter($categories, static fn (string $name): bool => trim($name) !== '')));

        DB::transaction(function () use ($role, $permission, $categories): void {
            RolePermissionCategory::query()
                ->where('role_name', $role)
                ->where('permission', $permission)
                ->delete();

            foreach ($categories as $category) {
                RolePermissionCategory::query()->create([
                    'role_name' => $role,
                    'permission' => $permission,
                    'category' => $category,
                ]);
            }
        });
    }

    /**
     * Сколько категорий выбрано у каждой пары «роль — право»; пары без ограничения в списке нет.
     *
     * @return array<string, array<string, int>> право => роль => число категорий
     */
    public static function counts(): array
    {
        $result = [];

        if (! self::available()) {
            return $result;
        }

        foreach (RolePermissionCategory::query()->selectRaw('permission, role_name, count(*) as total')->groupBy('permission', 'role_name')->get() as $row) {
            $result[(string) $row->getAttribute('permission')][(string) $row->getAttribute('role_name')] = (int) $row->getAttribute('total');
        }

        return $result;
    }
}
