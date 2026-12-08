<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\CategoryScope;
use App\Services\Data\ClickHouseService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Tests\TestCase;

/**
 * Закрепление категорий за пользователем на страницах администратора.
 */
final class UserCategoriesAdminTest extends TestCase
{
    use RefreshDatabase;

    /** Категории «витрины» в тесте. */
    public const MARTLIST = ['Игрушки для мальчиков' => 4035, 'Книга' => 1506, 'Молочка' => 300];

    public bool $martDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        $this->martDown = false;

        $test = $this;

        $this->app->instance(ClickHouseService::class, new class($test) extends ClickHouseService
        {
            public function __construct(private readonly UserCategoriesAdminTest $test) {}

            public function readQuery(string $query): array
            {
                if ($this->test->martDown) {
                    throw DataSourceUnavailableException::clickHouse();
                }

                $names = array_keys(UserCategoriesAdminTest::MARTLIST);

                if (str_contains($query, 'category IN (')) {
                    return array_values(array_map(
                        static fn (string $name): array => ['name' => $name],
                        array_filter($names, static fn (string $name): bool => str_contains($query, "'".$name."'")),
                    ));
                }

                if (preg_match("/positionCaseInsensitiveUTF8\(category, '([^']*)'\)/u", $query, $m) === 1) {
                    $names = array_filter($names, static fn (string $name): bool => mb_stripos($name, $m[1]) !== false);
                }

                return array_values(array_map(
                    static fn (string $name): array => ['name' => $name, 'products' => UserCategoriesAdminTest::MARTLIST[$name]],
                    $names,
                ));
            }
        });
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function manager(string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole('category-manager');

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    /**
     * @param  list<string>  $categories
     * @return array<string, mixed>
     */
    private function form(User $user, array $categories, string $role = 'category-manager'): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role,
            'categories' => $categories,
        ];
    }

    public function test_categories_are_pinned_when_a_user_is_created(): void
    {
        $this->actingAs($this->admin())->post(route('admin.users.store'), [
            'name' => 'Менеджер',
            'email' => 'manager@example.com',
            'password' => 'password-123',
            'password_confirmation' => 'password-123',
            'role' => 'category-manager',
            'categories' => ['Книга', 'Молочка'],
        ])->assertRedirect(route('admin.users.index'));

        $created = User::where('email', 'manager@example.com')->firstOrFail();
        $this->assertSame(['Книга', 'Молочка'], CategoryScope::forUser($created));
    }

    public function test_an_unknown_category_is_refused_and_nothing_is_written(): void
    {
        $this->actingAs($this->admin())->post(route('admin.users.store'), [
            'name' => 'Менеджер',
            'email' => 'manager@example.com',
            'password' => 'password-123',
            'password_confirmation' => 'password-123',
            'role' => 'category-manager',
            'categories' => ['Книга', 'Выдуманная категория'],
        ])->assertSessionHasErrors('categories');

        $this->assertNull(User::where('email', 'manager@example.com')->first());
        $this->assertSame(0, UserCategory::count());
    }

    public function test_the_list_can_be_changed_and_emptied(): void
    {
        $admin = $this->admin();
        $manager = $this->manager('Книга');

        $this->actingAs($admin)->put(route('admin.users.update', $manager), $this->form($manager, ['Молочка', 'Игрушки для мальчиков']))->assertRedirect();
        $this->assertSame(['Игрушки для мальчиков', 'Молочка'], CategoryScope::forUser($manager->fresh()));

        $this->actingAs($admin)->put(route('admin.users.update', $manager), $this->form($manager, []))->assertRedirect();
        $this->assertSame([], CategoryScope::forUser($manager->fresh()));
    }

    public function test_a_refused_save_changes_nothing(): void
    {
        $admin = $this->admin();
        $manager = $this->manager('Книга');

        $this->actingAs($admin)->put(route('admin.users.update', $manager), array_merge($this->form($manager, ['Нет такой']), ['name' => 'Новое имя']))->assertSessionHasErrors('categories');

        $this->assertSame(['Книга'], CategoryScope::forUser($manager->fresh()));
        $this->assertNotSame('Новое имя', $manager->fresh()->name);
    }

    public function test_when_the_mart_is_down_new_names_cannot_be_checked_but_an_unchanged_list_is_saved(): void
    {
        $admin = $this->admin();
        $manager = $this->manager('Книга');
        $this->martDown = true;

        $this->actingAs($admin)->put(route('admin.users.update', $manager), $this->form($manager, ['Книга', 'Молочка']))->assertSessionHasErrors('categories');
        $this->assertSame(['Книга'], CategoryScope::forUser($manager->fresh()));

        $this->actingAs($admin)->put(route('admin.users.update', $manager), array_merge($this->form($manager, ['Книга']), ['name' => 'Новое имя']))->assertRedirect();
        $this->assertSame('Новое имя', $manager->fresh()->name);
    }

    public function test_the_administrator_role_clears_pinned_categories(): void
    {
        $admin = $this->admin();
        $manager = $this->manager('Книга');

        $this->actingAs($admin)->put(route('admin.users.update', $manager), $this->form($manager, ['Книга'], 'admin'))->assertRedirect();

        $this->assertSame(0, UserCategory::where('user_id', $manager->id)->count());
        $this->assertNull(CategoryScope::forUser($manager->fresh()));
    }

    public function test_the_search_lists_categories_and_filters_by_text(): void
    {
        $admin = $this->admin();

        $all = $this->actingAs($admin)->getJson(route('admin.categories.search'))->assertOk()->json('categories');
        $this->assertCount(3, $all);
        $this->assertSame('Игрушки для мальчиков', $all[0]['name']);

        $found = $this->actingAs($admin)->getJson(route('admin.categories.search', ['q' => 'книг']))->assertOk()->json('categories');
        $this->assertSame([['name' => 'Книга', 'products' => 1506]], $found);
    }

    public function test_the_search_reports_an_unavailable_mart(): void
    {
        $this->martDown = true;

        $this->actingAs($this->admin())->getJson(route('admin.categories.search'))->assertStatus(503);
    }

    public function test_the_edit_page_shows_the_pinned_categories(): void
    {
        $manager = $this->manager('Книга');

        $this->actingAs($this->admin())->get(route('admin.users.edit', $manager))->assertOk()
            ->assertSee('Закреплённые категории')
            ->assertSee(Js::from(['Книга'])->toHtml(), false);
    }

    public function test_the_profile_page_shows_what_the_user_can_see(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.users.show', $this->manager('Книга')))->assertOk()->assertSee('Книга');
        $this->actingAs($admin)->get(route('admin.users.show', $this->manager()))->assertOk()->assertSee('данных пользователь не видит');
    }
}
