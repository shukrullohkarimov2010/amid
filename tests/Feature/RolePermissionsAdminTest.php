<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\Authorization\CategoryScope;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Страница «Роли и права»: администратор настраивает возможности ролей.
 */
final class RolePermissionsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * Набор прав всех настраиваемых ролей, как он стоит сейчас.
     *
     * @return array<string, list<string>>
     */
    private function currentForm(): array
    {
        $form = [];

        foreach (WorkspaceRole::cases() as $role) {
            if ($role !== WorkspaceRole::Admin) {
                $form[$role->value] = Role::findByName($role->value)->permissions->pluck('name')->all();
            }
        }

        return $form;
    }

    public function test_the_administrator_sees_every_role_and_permission(): void
    {
        $response = $this->actingAs($this->userWithRole('admin'))->get(route('admin.roles.index'));

        $response->assertOk()
            ->assertSee('Роли и права')
            ->assertSee('Аналитика продаж')
            ->assertSee('Все категории')
            ->assertSee('Категорийный менеджер');
    }

    public function test_nobody_else_can_open_or_change_it(): void
    {
        foreach (['category-manager', 'marketer', 'financial-analyst', 'client'] as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)->get(route('admin.roles.index'))->assertForbidden();
            $this->actingAs($user)->put(route('admin.roles.update'), ['permissions' => ['client' => ['module.analytics']]])->assertForbidden();
            $this->actingAs($user)->post(route('admin.roles.reset', 'client'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.categories.search'))->assertForbidden();
        }

        $this->assertFalse(Role::findByName('client')->hasPermissionTo('module.analytics'));
    }

    public function test_the_changes_are_saved_and_take_effect(): void
    {
        $form = $this->currentForm();
        $form['client'][] = 'module.nomenclature';
        $form['category-manager'] = array_values(array_diff($form['category-manager'], ['module.nomenclature']));

        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => $form])
            ->assertRedirect(route('admin.roles.index'));

        $client = $this->userWithRole('client');
        $manager = $this->userWithRole('category-manager');

        $this->assertTrue($client->can('module.nomenclature'));
        $this->assertFalse($manager->can('module.nomenclature'));
        $this->assertTrue($manager->can('module.analytics'));
    }

    public function test_a_role_with_nothing_ticked_loses_the_catalogue_permissions(): void
    {
        $form = $this->currentForm();
        unset($form['client']);

        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => $form])
            ->assertRedirect();

        $this->assertSame([], Role::findByName('client')->permissions->pluck('name')->all());
    }

    public function test_an_unknown_permission_is_refused_and_nothing_changes(): void
    {
        $before = $this->currentForm();
        $form = $before;
        $form['client'][] = 'manage_users';

        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => $form])
            ->assertSessionHasErrors();

        $this->assertSame($before, $this->currentForm());
        $this->assertFalse(Role::findByName('client')->hasPermissionTo('manage_users'));
    }

    public function test_a_role_that_cannot_be_configured_is_refused(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => ['admin' => []]])
            ->assertSessionHasErrors('permissions');

        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('manage_users'));
    }

    public function test_permissions_outside_the_catalogue_are_kept(): void
    {
        Role::findByName('marketer')->givePermissionTo('manage_users');

        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => $this->currentForm()])
            ->assertRedirect();

        $this->assertTrue(Role::findByName('marketer')->hasPermissionTo('manage_users'));
    }

    public function test_the_administrator_always_keeps_every_permission(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->put(route('admin.roles.update'), ['permissions' => []])
            ->assertRedirect();

        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('view_all_categories'));
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('module.analytics'));
    }

    public function test_a_role_can_be_returned_to_its_defaults(): void
    {
        $role = Role::findByName('category-manager');
        $role->givePermissionTo('view_all_categories');
        $role->revokePermissionTo('module.warehouse');

        $this->actingAs($this->userWithRole('admin'))
            ->post(route('admin.roles.reset', 'category-manager'))
            ->assertRedirect(route('admin.roles.index'));

        $role = Role::findByName('category-manager')->refresh();
        $this->assertFalse($role->hasPermissionTo('view_all_categories'));
        $this->assertTrue($role->hasPermissionTo('module.warehouse'));
        $this->assertEqualsCanonicalizing(RoleAndPermissionSeeder::defaults()['category-manager'], $role->permissions->pluck('name')->all());
    }

    public function test_the_administrator_role_cannot_be_reset_or_unknown_roles_reset(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)->post(route('admin.roles.reset', 'admin'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.roles.reset', 'nobody'))->assertNotFound();
    }

    public function test_taking_away_all_categories_restricts_the_role_at_once(): void
    {
        $analyst = $this->userWithRole('marketer');
        $this->assertNull(CategoryScope::forUser($analyst));

        $form = $this->currentForm();
        $form['marketer'] = array_values(array_diff($form['marketer'], ['view_all_categories']));

        $this->actingAs($this->userWithRole('admin'))->put(route('admin.roles.update'), ['permissions' => $form])->assertRedirect();

        $this->assertSame([], CategoryScope::forUser($analyst->fresh()));
    }

    public function test_the_page_warns_about_users_left_without_categories(): void
    {
        $this->userWithRole('category-manager');

        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.roles.index'))
            ->assertSee('Пользователей этой роли без закреплённых категорий: 1');
    }

    public function test_the_analytics_page_follows_its_permission(): void
    {
        $client = $this->userWithRole('client');
        $this->actingAs($client)->get(route('analytics'))->assertForbidden();

        Role::findByName('client')->givePermissionTo('view_analytics');

        $this->actingAs($client->fresh())->get(route('analytics'))->assertOk();
        $this->actingAs($this->userWithRole('admin'))->get(route('analytics'))->assertOk();
    }
}
