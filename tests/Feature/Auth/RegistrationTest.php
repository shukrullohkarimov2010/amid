<?php

use App\Models\Department;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $department = Department::query()->create([
        'external_1c_id' => 'department-1c-id',
        'name' => 'Sales',
    ]);

    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'role' => 'client',
        'department_id' => $department->id,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    expect(auth()->user()->hasRole('client'))->toBeTrue();
    // Отдел при открытой регистрации не назначается из запроса: по нему решается,
    // чьи данные 1С (сотрудников, документы, остатки) пользователь читает в чате.
    expect(auth()->user()->department_id)->toBeNull();
    $response->assertRedirect(route('dashboard', absolute: false));
});
