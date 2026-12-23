<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\WorkspaceRole;
use App\Exceptions\DataSourceUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Services\Analytics\MartCategories;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

final class UserManagementController extends Controller
{
    /** Сколько категорий можно закрепить за одним пользователем. */
    private const MAX_CATEGORIES = 200;

    public function index(): View
    {
        return view('admin.users.index', [
            'users' => User::query()
                ->with(['department', 'roles'])
                ->orderBy('created_at', 'desc')
                ->paginate(20),
        ]);
    }

    public function create(): View
    {
        return view('admin.users.create', [
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'roles' => WorkspaceRole::cases(),
        ]);
    }

    public function store(Request $request, MartCategories $martCategories): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => ['required', 'string', 'in:'.implode(',', array_map(fn (WorkspaceRole $role): string => $role->value, WorkspaceRole::cases()))],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'categories' => ['nullable', 'array', 'max:'.self::MAX_CATEGORIES],
            'categories.*' => ['string', 'max:255'],
        ]);

        $categories = $this->categoriesFrom($request, null, $martCategories);

        $uniqueId = $this->generateUniqueId();

        // Пользователь не должен остаться заведённым без категорий, если их не удалось записать.
        DB::transaction(function () use ($request, $uniqueId, $categories): void {
            $user = User::create([
                'unique_id' => $uniqueId,
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'department_id' => $request->integer('department_id') ?: null,
            ]);

            $user->assignRole(Role::findOrCreate($request->string('role')->toString()));
            $this->syncCategories($user, $categories);
        });

        return to_route('admin.users.index')->with('status', 'Пользователь успешно создан.');
    }

    public function show(User $user): View
    {
        return view('admin.users.show', [
            'user' => $user->load(['department', 'roles']),
            'missingCategories' => app(MartCategories::class)->missing($user->assignedCategories()->pluck('category')->all()),
        ]);
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', [
            'user' => $user,
            'missingCategories' => app(MartCategories::class)->missing($user->assignedCategories()->pluck('category')->all()),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'roles' => WorkspaceRole::cases(),
        ]);
    }

    public function update(Request $request, User $user, MartCategories $martCategories): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class.',email,'.$user->id],
            'password' => ['nullable', 'confirmed', Rules\Password::defaults()],
            'role' => ['required', 'string', 'in:'.implode(',', array_map(fn (WorkspaceRole $role): string => $role->value, WorkspaceRole::cases()))],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'categories' => ['nullable', 'array', 'max:'.self::MAX_CATEGORIES],
            'categories.*' => ['string', 'max:255'],
        ]);

        $categories = $this->categoriesFrom($request, $user, $martCategories);

        $data = [
            'name' => $request->name,
            'email' => $request->email,
            'department_id' => $request->integer('department_id') ?: null,
        ];

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        // Не снимаем роль админа с самого себя
        if ($request->user()->is($user) && $request->string('role')->toString() !== WorkspaceRole::Admin->value) {
            return back()->withErrors(['role' => 'Вы не можете снять с себя роль администратора.'])->withInput();
        }

        $user->syncRoles($request->string('role')->toString());
        $this->syncCategories($user, $categories);

        if ($request->string('role')->toString() === WorkspaceRole::Admin->value) {
            $user->update(['department_id' => null]);
        }

        return to_route('admin.users.index')->with('status', 'Пользователь обновлён.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        if ($request->user()->is($user)) {
            return back()->withErrors(['delete' => 'Вы не можете удалить сами себя.']);
        }

        if ($user->hasRole(WorkspaceRole::Admin->value) && User::role(WorkspaceRole::Admin->value)->count() <= 1) {
            return back()->withErrors(['delete' => 'В системе должен остаться хотя бы один администратор.']);
        }

        $user->delete();

        return to_route('admin.users.index')->with('status', 'Пользователь удалён.');
    }

    /**
     * Закрепляемые категории из формы, проверенные по витрине.
     *
     * Названия сверяются с витриной до любой записи: опечатка в названии оставила бы менеджера
     * без данных, а выдуманного названия в витрине нет. Не изменившийся список витрину не спрашивает —
     * пользователя можно сохранить и пока она недоступна. Администратору категории не закрепляются.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function categoriesFrom(Request $request, ?User $user, MartCategories $martCategories): array
    {
        if ($request->string('role')->toString() === WorkspaceRole::Admin->value) {
            return [];
        }

        $submitted = array_values(array_unique(array_map(
            static fn (mixed $name): string => (string) $name,
            (array) $request->input('categories', []),
        )));
        $submitted = array_values(array_filter($submitted, static fn (string $name): bool => $name !== ''));

        $current = $user === null ? [] : $user->assignedCategories()->pluck('category')->all();
        $new = array_values(array_diff($submitted, $current));

        if ($new === []) {
            return $submitted;
        }

        try {
            $found = $martCategories->existing($new);
        } catch (DataSourceUnavailableException) {
            throw ValidationException::withMessages([
                'categories' => 'Витрина сейчас недоступна, названия категорий проверить нельзя. Повторите позже.',
            ]);
        }

        $missing = array_values(array_diff($new, $found));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'categories' => 'Таких категорий нет в витрине: '.implode(', ', $missing).'.',
            ]);
        }

        return $submitted;
    }

    /**
     * Привести закреплённые категории к присланному списку.
     *
     * @param  list<string>  $categories
     */
    private function syncCategories(User $user, array $categories): void
    {
        try {
            DB::transaction(static function () use ($user, $categories): void {
                $user->assignedCategories()->whereNotIn('category', $categories)->delete();

                $existing = $user->assignedCategories()->pluck('category')->all();

                foreach (array_diff($categories, $existing) as $category) {
                    $user->assignedCategories()->create(['category' => $category]);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'categories' => 'Две выбранные категории отличаются только регистром букв (например, «Фен» и «ФЕН»), а база пока считает их одной. Примените обновление базы (php artisan migrate) или оставьте одну из них.',
            ]);
        }
    }

    private function generateUniqueId(): string
    {
        do {
            $id = 'U-'.strtoupper(Str::random(8));
        } while (User::query()->where('unique_id', $id)->exists());

        return $id;
    }
}
