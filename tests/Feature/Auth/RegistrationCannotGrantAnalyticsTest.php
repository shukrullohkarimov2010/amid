<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\Department;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;

/*
 * Регистрация без входа не выдаёт доступ к данным магазина.
 *
 * Форма позволяла любому посетителю выбрать роль «маркетолог», «финансовый
 * аналитик» или «менеджер категорий» — и сразу получить выручку, маржу,
 * клиентов и остатки. Подтверждения почты нет, входа для этого не нужно.
 * Расширенные роли выдаёт администратор; по умолчанию открытая регистрация
 * даёт только роль клиента, а прежний набор возвращается настройкой
 * PUBLIC_REGISTRATION_ROLES.
 */

beforeEach(function (): void {
    $this->seed(RoleAndPermissionSeeder::class);
});

function registrationPayload(string $role): array
{
    return [
        'name' => 'Посетитель',
        'email' => 'visitor-'.bin2hex(random_bytes(3)).'@example.com',
        'role' => $role,
        'password' => 'password',
        'password_confirmation' => 'password',
    ];
}

test('a visitor cannot register as an analyst by default', function (string $role): void {
    config(['auth.public_registration_roles' => ['client']]);

    $this->post('/register', registrationPayload($role))->assertSessionHasErrors('role');

    expect(User::query()->count())->toBe(0);
    $this->assertGuest();
})->with(['marketer', 'financial-analyst', 'category-manager', 'admin']);

test('a visitor can still register as a client', function (): void {
    config(['auth.public_registration_roles' => ['client']]);

    $this->post('/register', registrationPayload('client'))->assertRedirect();

    expect(auth()->user()->hasRole('client'))->toBeTrue();
    expect(auth()->user()->can('module.analytics'))->toBeFalse();
});

test('the operator can open the wider set of roles by configuration', function (): void {
    config(['auth.public_registration_roles' => ['client', 'marketer']]);

    $this->post('/register', registrationPayload('marketer'))->assertRedirect();

    expect(auth()->user()->hasRole('marketer'))->toBeTrue();
});

test('the registration form offers only the allowed roles', function (): void {
    config(['auth.public_registration_roles' => ['client']]);

    $html = $this->get('/register')->assertOk()->getContent();

    expect($html)->toContain('value="client"')
        ->and($html)->not->toContain('value="marketer"')
        ->and($html)->not->toContain('value="financial-analyst"');
});

test('an empty or unknown configuration falls back to the client role only', function (): void {
    config(['auth.public_registration_roles' => ['admin', 'nonsense']]);

    expect(array_map(fn ($role) => $role->value, WorkspaceRole::publicRegistrationRoles()))->toBe(['client']);
});

test('a visitor cannot join a department by naming it in the request', function (): void {
    $department = Department::query()->create([
        'external_1c_id' => 'dep-secret',
        'name' => 'Финансы',
    ]);

    config(['auth.public_registration_roles' => ['client']]);

    $this->post('/register', registrationPayload('client') + ['department_id' => $department->id])->assertRedirect();

    // По совпадению отдела решается, чьи данные 1С читает чат отдела, —
    // сотрудников, документы, остатки. Отдел назначает администратор.
    expect(auth()->user()->department_id)->toBeNull();

    $this->postJson('/api/v1/chat/department/ask', [
        'query' => 'Сотрудники',
        'entity' => 'employees',
        'department_id' => $department->id,
    ])->assertStatus(403);
});

test('without any configuration the open registration offers the client role only', function (): void {
    // Остальные проверки этого файла задают настройку сами и поэтому не видят,
    // что ВСТРОЕННОЕ значение по умолчанию открывало все четыре роли.
    expect(config('auth.public_registration_roles'))->toBe(['client'])
        ->and(array_map(fn ($role) => $role->value, WorkspaceRole::publicRegistrationRoles()))->toBe(['client']);
});

test('registration is rate limited per address', function (): void {
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post('/register', registrationPayload('client'));
        auth()->logout();
    }

    $this->post('/register', registrationPayload('client'))->assertStatus(429);
});
