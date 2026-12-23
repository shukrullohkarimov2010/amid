<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\WorkspaceRole;
use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\RolePermissionCategory;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Analytics\MartCategories;
use App\Services\Authorization\RoleCategoryAccess;
use App\Support\PermissionCatalog;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Страница «Роли и права»: администратор включает и выключает возможности ролям.
 *
 * Роль администратора не настраивается: у неё всегда полный перечень, иначе одним неверным флажком
 * можно закрыть себе доступ к самой этой странице. Права, которых нет в PermissionCatalog (manage_users),
 * не меняются.
 */
final class RolePermissionController extends Controller
{
    private const MIGRATION_PENDING = 'Выбор категорий ещё не подключён: примените миграцию базы (php artisan migrate).';

    private const CASE_COLLISION = 'Две выбранные категории отличаются только регистром букв (например, «Фен» и «ФЕН»), а база пока считает их одной. Примените обновление базы (php artisan migrate) или оставьте одну из них.';

    public function __construct(private readonly MartCategories $martCategories) {}

    public function index(): View
    {
        $roles = $this->roles();

        return view('admin.roles', [
            'roles' => $roles,
            'groups' => PermissionCatalog::groups(),
            'granted' => $roles->mapWithKeys(fn (Role $role): array => [$role->name => $role->permissions->pluck('name')->all()])->all(),
            'users' => User::query()
                ->with('roles')
                ->get()
                ->groupBy(fn (User $user): string => (string) $user->getRoleNames()->first())
                ->map(fn ($group): int => $group->count())
                ->all(),
            'withoutCategories' => $this->managersWithoutCategories(),
            'scopable' => RoleCategoryAccess::SCOPABLE,
            'categoryCounts' => RoleCategoryAccess::counts(),
            'staleCategories' => $this->martCategories->missing($this->chosenCategories()),
        ]);
    }

    /**
     * Выбор категорий для права: для каждой роли — все категории или только выбранные.
     */
    public function categories(string $permission): View|RedirectResponse
    {
        abort_unless(in_array($permission, RoleCategoryAccess::SCOPABLE, true), 404);

        if (! RoleCategoryAccess::available()) {
            return to_route('admin.roles.index')->withErrors(['permissions' => self::MIGRATION_PENDING]);
        }

        $roles = $this->roles()->reject(fn (Role $role): bool => $role->name === WorkspaceRole::Admin->value)->values();

        $chosen = $roles->mapWithKeys(fn (Role $role): array => [$role->name => array_values((array) old('categories.'.$role->name, RoleCategoryAccess::forRole($role->name, $permission) ?? []))])->all();

        return view('admin.role-categories', [
            'permission' => $permission,
            'permissionLabel' => PermissionCatalog::label($permission),
            'roles' => $roles,
            'holds' => $roles->mapWithKeys(fn (Role $role): array => [$role->name => $role->hasPermissionTo($permission)])->all(),
            'chosen' => $chosen,
            'missing' => $this->martCategories->missing(array_merge([], ...array_values($chosen))),
        ]);
    }

    public function updateCategories(Request $request, string $permission): RedirectResponse
    {
        abort_unless(in_array($permission, RoleCategoryAccess::SCOPABLE, true), 404);

        if (! RoleCategoryAccess::available()) {
            return back()->withErrors(['categories' => self::MIGRATION_PENDING]);
        }

        $roleNames = array_map(static fn (WorkspaceRole $role): string => $role->value, $this->editableRoles());

        $request->validate([
            'scope' => ['nullable', 'array'],
            'scope.*' => ['string', Rule::in(['all', 'selected'])],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['nullable', 'array'],
            'categories.*.*' => ['string', 'max:255'],
        ]);

        $scope = (array) $request->input('scope', []);
        $categories = (array) $request->input('categories', []);

        if (array_diff(array_keys($scope), $roleNames) !== [] || array_diff(array_keys($categories), $roleNames) !== []) {
            return back()->withInput()->withErrors(['categories' => 'Выбрана роль, которую нельзя настроить.']);
        }

        foreach ($roleNames as $roleName) {
            if (($scope[$roleName] ?? 'all') === 'selected' && array_filter((array) ($categories[$roleName] ?? [])) === []) {
                return back()->withInput()->withErrors(['categories' => 'Для роли «'.WorkspaceRole::from($roleName)->label().'» выберите хотя бы одну категорию или оставьте «Все категории».']);
            }
        }

        $before = [];
        $after = [];

        foreach ($roleNames as $roleName) {
            $before[$roleName] = RoleCategoryAccess::forRole($roleName, $permission) ?? [];
            $after[$roleName] = ($scope[$roleName] ?? 'all') === 'selected' ? array_values((array) ($categories[$roleName] ?? [])) : [];
        }

        // Добавляемые названия должны быть в витрине; уже сохранённые остаются, даже если из неё пропали.
        $added = array_merge([], ...array_values(array_map(static fn (array $new, array $old): array => array_values(array_diff($new, $old)), $after, $before)));
        $problem = $this->unknownCategories($added);

        if ($problem !== null) {
            return back()->withInput()->withErrors(['categories' => $problem]);
        }

        try {
            DB::transaction(static function () use ($roleNames, $permission, $after): void {
                foreach ($roleNames as $roleName) {
                    RoleCategoryAccess::sync($roleName, $permission, $after[$roleName]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['categories' => self::CASE_COLLISION]);
        }

        foreach ($roleNames as $roleName) {
            if ($before[$roleName] !== (RoleCategoryAccess::forRole($roleName, $permission) ?? [])) {
                Log::info('Role permission categories changed', [
                    'admin_id' => $request->user()?->id,
                    'role' => $roleName,
                    'permission' => $permission,
                    'categories' => $after[$roleName],
                ]);
            }
        }

        return to_route('admin.roles.categories', $permission)->with('status', 'Категории для права «'.PermissionCatalog::label($permission).'» сохранены.');
    }

    public function update(Request $request): RedirectResponse
    {
        $editable = PermissionCatalog::editable();
        $roleNames = array_map(static fn (WorkspaceRole $role): string => $role->value, $this->editableRoles());

        $request->validate([
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['nullable', 'array'],
            'permissions.*.*' => ['string', Rule::in($editable)],
        ], [
            'permissions.*.*.in' => 'Выбрано право, которого нет в списке.',
        ]);

        $submitted = (array) $request->input('permissions', []);
        $unknown = array_diff(array_keys($submitted), $roleNames);

        if ($unknown !== []) {
            return back()->withErrors(['permissions' => 'Выбрана роль, которую нельзя настроить.']);
        }

        foreach ($roleNames as $roleName) {
            $role = Role::findOrCreate($roleName);
            $before = $role->permissions->pluck('name')->all();

            // Права вне каталога роль сохраняет как были; каталожные заменяются присланным списком.
            $outside = array_values(array_diff($before, $editable));
            $chosen = array_values(array_intersect($editable, (array) ($submitted[$roleName] ?? [])));

            $role->syncPermissions([...$outside, ...$chosen]);

            $this->logChange($request, $roleName, $before, [...$outside, ...$chosen]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return to_route('admin.roles.index')->with('status', 'Права ролей сохранены.');
    }

    /**
     * Вернуть роли права по умолчанию.
     */
    public function reset(Request $request, string $role): RedirectResponse
    {
        $roleNames = array_map(static fn (WorkspaceRole $r): string => $r->value, $this->editableRoles());
        abort_unless(in_array($role, $roleNames, true), 404);

        $model = Role::findOrCreate($role);
        $before = $model->permissions->pluck('name')->all();
        $defaults = RoleAndPermissionSeeder::defaults()[$role];

        $model->syncPermissions($defaults);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->logChange($request, $role, $before, $defaults);

        return to_route('admin.roles.index')->with('status', 'Роли «'.WorkspaceRole::from($role)->label().'» возвращены права по умолчанию.');
    }

    /**
     * Роли в порядке перечня, администратор первым; недостающие создаются, чтобы страница не падала.
     *
     * @return Collection<int, Role>
     */
    private function roles(): Collection
    {
        foreach (WorkspaceRole::cases() as $role) {
            Role::findOrCreate($role->value);
        }

        return Role::query()
            ->with('permissions')
            ->whereIn('name', array_map(static fn (WorkspaceRole $role): string => $role->value, WorkspaceRole::cases()))
            ->get()
            ->sortBy(fn (Role $role): int => (int) array_search($role->name, array_map(static fn (WorkspaceRole $r): string => $r->value, WorkspaceRole::cases()), true))
            ->values();
    }

    /**
     * @return list<WorkspaceRole>
     */
    private function editableRoles(): array
    {
        return array_values(array_filter(WorkspaceRole::cases(), static fn (WorkspaceRole $role): bool => $role !== WorkspaceRole::Admin));
    }

    /**
     * @param  list<string>  $names
     */
    private function unknownCategories(array $names): ?string
    {
        if ($names === []) {
            return null;
        }

        try {
            $missing = array_values(array_diff(array_unique($names), $this->martCategories->existing($names)));
        } catch (DataSourceUnavailableException) {
            return 'Витрина сейчас недоступна, названия категорий проверить нельзя. Повторите позже.';
        }

        return $missing === [] ? null : 'Таких категорий нет в витрине: '.implode(', ', $missing).'.';
    }

    /**
     * Все категории, выбранные для ролей и закреплённые за пользователями.
     *
     * @return list<string>
     */
    private function chosenCategories(): array
    {
        $names = UserCategory::query()->distinct()->pluck('category')->all();

        if (RoleCategoryAccess::available()) {
            $names = [...$names, ...RolePermissionCategory::query()->distinct()->pluck('category')->all()];
        }

        return array_values(array_unique(array_map('strval', $names)));
    }

    /**
     * Пользователи ролей, у которых данные ограничены категориями, но ни одна категория не закреплена: они ничего не увидят.
     *
     * @return array<string, int>
     */
    private function managersWithoutCategories(): array
    {
        $result = [];

        foreach ($this->roles() as $role) {
            $readsData = $role->hasAnyPermission(['module.analytics', 'module.nomenclature', 'module.warehouse']);

            if ($role->name === WorkspaceRole::Admin->value || ! $readsData || $role->hasPermissionTo('view_all_categories')) {
                continue;
            }

            $result[$role->name] = User::query()
                ->role($role->name)
                ->whereDoesntHave('assignedCategories')
                ->count();
        }

        return $result;
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function logChange(Request $request, string $role, array $before, array $after): void
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));

        if ($added === [] && $removed === []) {
            return;
        }

        Log::info('Role permissions changed', [
            'admin_id' => $request->user()?->id,
            'role' => $role,
            'added' => $added,
            'removed' => $removed,
        ]);
    }
}
