<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class UserRoleController extends Controller
{
    public function index(): View
    {
        return view('admin.users', [
            'roles' => WorkspaceRole::cases(),
            'users' => User::query()->with(['department', 'roles'])->orderBy('name')->paginate(20),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $role = $request->validate([
            'role' => ['required', 'string', Rule::in(array_map(fn (WorkspaceRole $role): string => $role->value, WorkspaceRole::cases()))],
        ])['role'];

        if ($user->is($request->user()) && $role !== WorkspaceRole::Admin->value) {
            return back()->withErrors(['role' => 'Нельзя снять с себя права администратора.']);
        }

        if ($user->hasRole(WorkspaceRole::Admin->value) && $role !== WorkspaceRole::Admin->value && User::role(WorkspaceRole::Admin->value)->count() <= 1) {
            return back()->withErrors(['role' => 'В системе должен остаться хотя бы один администратор.']);
        }

        $user->syncRoles($role);

        if ($role === WorkspaceRole::Admin->value) {
            $user->update(['department_id' => null]);
        }

        return back()->with('status', 'Роль пользователя обновлена.');
    }
}
