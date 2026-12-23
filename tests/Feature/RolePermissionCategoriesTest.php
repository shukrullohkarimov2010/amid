<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\RolePermissionCategory;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Services\Tools\LiveProductSearchTool;
use App\Services\Tools\NomenclatureTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Право роли, ограниченное категориями: выбор на странице «Роли и права» и его действие.
 */
final class RolePermissionCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RoleCategoryAccess::forgetTableCheck();

        $this->seed(RoleAndPermissionSeeder::class);

        // Категории «витрины»: страница принимает только названия, которые в ней есть.
        Cache::put('mart.categories', array_map(static fn (string $name): array => ['name' => $name, 'products' => 1], ['Молоко', 'Сыр', 'Лишнее']), 600);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_the_administrator_sees_the_category_choice_for_a_data_permission(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.roles.categories', 'module.nomenclature'))
            ->assertOk()
            ->assertSee('Категории: Номенклатура')
            ->assertSee('Категорийный менеджер');
    }

    public function test_the_roles_page_links_each_data_permission_to_its_categories(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.roles.index'))
            ->assertOk()
            ->assertSee(route('admin.roles.categories', 'module.nomenclature'), false)
            ->assertSee(route('admin.roles.categories', 'module.warehouse'), false)
            ->assertSee(route('admin.roles.categories', 'module.analytics'), false)
            ->assertDontSee(route('admin.roles.categories', 'module.knowledge_base'), false);
    }

    public function test_a_permission_without_a_meaning_for_categories_is_not_found(): void
    {
        $this->actingAs($this->userWithRole('admin'))
            ->get(route('admin.roles.categories', 'module.knowledge_base'))
            ->assertNotFound();
    }

    public function test_nobody_but_the_administrator_can_open_or_change_it(): void
    {
        foreach (['category-manager', 'marketer', 'financial-analyst', 'client'] as $role) {
            $user = $this->userWithRole($role);

            $this->actingAs($user)->get(route('admin.roles.categories', 'module.nomenclature'))->assertForbidden();
            $this->actingAs($user)->put(route('admin.roles.categories.update', 'module.nomenclature'), [
                'scope' => ['marketer' => 'selected'],
                'categories' => ['marketer' => ['Молоко']],
            ])->assertForbidden();
        }

        $this->assertSame(0, RolePermissionCategory::query()->count());
    }

    public function test_the_choice_is_saved_and_can_be_cleared(): void
    {
        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)->put(route('admin.roles.categories.update', 'module.nomenclature'), [
            'scope' => ['category-manager' => 'selected', 'marketer' => 'all'],
            'categories' => ['category-manager' => ['Молоко', 'Сыр', 'Молоко'], 'marketer' => ['Лишнее']],
        ])->assertRedirect(route('admin.roles.categories', 'module.nomenclature'));

        $this->assertSame(['Молоко', 'Сыр'], RoleCategoryAccess::forRole('category-manager', 'module.nomenclature'));
        $this->assertNull(RoleCategoryAccess::forRole('marketer', 'module.nomenclature'));

        $this->actingAs($admin)->put(route('admin.roles.categories.update', 'module.nomenclature'), [
            'scope' => ['category-manager' => 'all'],
        ])->assertRedirect();

        $this->assertNull(RoleCategoryAccess::forRole('category-manager', 'module.nomenclature'));
    }

    public function test_selected_only_without_any_category_is_refused_and_changes_nothing(): void
    {
        RoleCategoryAccess::sync('marketer', 'module.analytics', ['Молоко']);

        $this->actingAs($this->userWithRole('admin'))
            ->from(route('admin.roles.categories', 'module.analytics'))
            ->put(route('admin.roles.categories.update', 'module.analytics'), [
                'scope' => ['marketer' => 'selected'],
                'categories' => ['marketer' => []],
            ])
            ->assertSessionHasErrors('categories');

        $this->assertSame(['Молоко'], RoleCategoryAccess::forRole('marketer', 'module.analytics'));
    }

    public function test_the_administrator_role_cannot_be_limited(): void
    {
        $this->actingAs($this->userWithRole('admin'))->put(route('admin.roles.categories.update', 'module.analytics'), [
            'scope' => ['admin' => 'selected'],
            'categories' => ['admin' => ['Молоко']],
        ])->assertSessionHasErrors('categories');

        $this->assertSame(0, RolePermissionCategory::query()->count());
    }

    public function test_the_role_limit_narrows_analytics_for_a_role_that_sees_all_categories(): void
    {
        RoleCategoryAccess::sync('marketer', 'module.analytics', ['Молоко', 'Сыр']);

        $this->assertSame(['Молоко', 'Сыр'], CategoryScope::forUser($this->userWithRole('marketer')));
        $this->assertNull(CategoryScope::forUser($this->userWithRole('admin')));
        $this->assertNull(CategoryScope::forUser($this->userWithRole('financial-analyst')));
    }

    public function test_pinned_categories_and_the_role_limit_intersect(): void
    {
        RoleCategoryAccess::sync('category-manager', 'module.analytics', ['Молоко', 'Сыр']);

        $manager = $this->userWithRole('category-manager');
        UserCategory::factory()->create(['user_id' => $manager->id, 'category' => 'Сыр']);
        UserCategory::factory()->create(['user_id' => $manager->id, 'category' => 'Колбаса']);

        $this->assertSame(['Сыр'], CategoryScope::forUser($manager));

        $other = $this->userWithRole('category-manager');
        UserCategory::factory()->create(['user_id' => $other->id, 'category' => 'Колбаса']);

        $this->assertSame([], CategoryScope::forUser($other), 'пустое пересечение — ничего, а не всё');
    }

    public function test_a_limit_on_one_permission_does_not_leak_into_another(): void
    {
        RoleCategoryAccess::sync('marketer', 'module.nomenclature', ['Молоко']);

        $this->assertNull(CategoryScope::forUser($this->userWithRole('marketer')));
        $this->assertNull(RoleCategoryAccess::forRole('marketer', 'module.warehouse'));
    }

    public function test_a_limited_nomenclature_permission_closes_the_unscoped_tool_and_narrows_the_scoped_one(): void
    {
        $unscoped = app(LiveProductSearchTool::class);
        $scoped = app(NomenclatureTool::class);
        $manager = $this->userWithRole('category-manager');
        $manager->givePermissionTo('view_all_categories');

        $this->assertTrue($unscoped->authorized($manager));
        $this->assertNull($scoped->allowedCategories($manager));

        RoleCategoryAccess::sync('category-manager', 'module.nomenclature', ['Молоко']);

        $this->assertFalse($unscoped->authorized($manager));
        $this->assertTrue($scoped->authorized($manager));
        $this->assertSame(['Молоко'], $scoped->allowedCategories($manager));
        $this->assertTrue($unscoped->authorized($this->userWithRole('admin')));
    }

    public function test_a_role_without_a_limit_removes_it_for_a_user_with_two_roles(): void
    {
        RoleCategoryAccess::sync('marketer', 'module.analytics', ['Молоко']);

        $user = $this->userWithRole('marketer');
        $this->assertSame(['Молоко'], RoleCategoryAccess::forUser($user, 'module.analytics'));

        $user->assignRole('financial-analyst');
        $this->assertNull(RoleCategoryAccess::forUser($user->fresh(), 'module.analytics'));
    }

    public function test_without_the_table_the_pages_and_the_access_check_do_not_fail(): void
    {
        Schema::drop('role_permission_categories');
        RoleCategoryAccess::forgetTableCheck();

        $this->assertNull(CategoryScope::forUser($this->userWithRole('marketer')));
        $this->assertTrue(app(NomenclatureTool::class)->authorized($this->userWithRole('category-manager')));

        $admin = $this->userWithRole('admin');

        $this->actingAs($admin)->get(route('admin.roles.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.roles.categories', 'module.analytics'))->assertRedirect(route('admin.roles.index'));
    }
}
