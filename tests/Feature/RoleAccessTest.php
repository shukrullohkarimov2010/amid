<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a user cannot register as an administrator', function () {
    $response = $this->post('/register', [
        'name' => 'Untrusted User',
        'email' => 'untrusted@example.com',
        'role' => 'admin',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasErrors('role');
    $this->assertGuest();
});

test('a client can only access the client workspace', function () {
    $user = User::factory()->create();
    $user->assignRole('client');

    $this->actingAs($user)
        ->get(route('workspace.client'))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('workspace.marketer'))
        ->assertForbidden();

    $this->actingAs($user)
        ->get(route('analytics'))
        ->assertForbidden();
});

test('an administrator can access the dashboard and analytics', function () {
    $user = User::factory()->create();
    $user->assignRole('admin');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('analytics'))
        ->assertOk();
});
