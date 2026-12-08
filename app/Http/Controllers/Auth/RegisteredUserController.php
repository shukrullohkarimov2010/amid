<?php

namespace App\Http\Controllers\Auth;

use App\Enums\WorkspaceRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'role' => [
                'required',
                'string',
                'in:'.implode(',', array_map(fn (WorkspaceRole $role): string => $role->value, WorkspaceRole::publicRegistrationRoles())),
            ],
        ]);

        $uniqueId = $this->generateUniqueId();

        $user = User::create([
            'unique_id' => $uniqueId,
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            // Отдел при открытой регистрации не выбирается: доступ к чату отдела
            // и к данным 1С по его сотрудникам, документам и остаткам определяется
            // совпадением отдела, и посетитель, назвавший чужой отдел в запросе,
            // читал бы их. Отдел назначает администратор.
            'department_id' => null,
        ]);

        $user->assignRole(Role::findOrCreate($request->string('role')->toString()));

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }

    private function generateUniqueId(): string
    {
        do {
            $id = 'U-'.strtoupper(Str::random(8));
        } while (User::query()->where('unique_id', $id)->exists());

        return $id;
    }
}
