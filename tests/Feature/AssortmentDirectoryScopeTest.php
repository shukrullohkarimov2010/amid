<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCategory;
use App\Services\Analytics\ClickHouseAssortment;
use App\Services\Authorization\CategoryScope;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Справочники названий (категории, товары, артикулы) читаются в области доступа пользователя.
 *
 * Подсказка «похожие категории», число позиций с таким словом и «категория этого товара», посчитанные по всему
 * ассортименту, показывают ограниченному пользователю чужие названия: данные утекают через справочник,
 * а не через цифры. Проверяется класс: любой справочник, любая пара пользователей, холодный и тёплый кэш.
 */
final class AssortmentDirectoryScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        $this->sent = [];
    }

    private function user(string $role, string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    /**
     * Витрина отвечает по условию в запросе: с условием по категории — только закреплённая, без него — все.
     */
    private function fakeMart(): void
    {
        $all = ['Категория А', 'Категория Б', 'Категория В'];

        Http::fake(function (Request $request) use ($all) {
            $sql = $request->body();
            $this->sent[] = $sql;

            $scoped = str_contains($sql, 'category-scope:');
            $rows = [];

            if (str_contains($sql, 'SELECT DISTINCT category AS value')) {
                foreach ($all as $name) {
                    if (! $scoped || str_contains($sql, "'".$name."'")) {
                        $rows[] = ['value' => $name];
                    }
                }
            } elseif (str_contains($sql, 'GROUP BY category')) {
                foreach ($all as $position => $name) {
                    if (! $scoped || str_contains($sql, "'".$name."'")) {
                        $rows[] = ['category' => $name, 'n' => 10 - $position * 3];
                    }
                }
            } elseif (str_contains($sql, 'count() AS n')) {
                $rows[] = ['n' => $scoped ? 1 : 3];
            } elseif (str_contains($sql, 'countIf(')) {
                $rows[] = ['s0' => $scoped ? 1 : 3];
            }

            return Http::response(implode("\n", array_map(static fn (array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE), $rows)));
        });
    }

    public function test_a_restricted_user_sees_only_their_categories_in_the_directory(): void
    {
        $this->fakeMart();
        $this->actingAs($this->user('category-manager', 'Категория Б'));

        $this->assertSame(['Категория Б'], app(ClickHouseAssortment::class)->categories());
    }

    public function test_an_unrestricted_user_sees_all_categories(): void
    {
        $this->fakeMart();
        $this->actingAs($this->user('marketer'));

        $this->assertSame(['Категория А', 'Категория Б', 'Категория В'], app(ClickHouseAssortment::class)->categories());
    }

    public function test_the_warm_cache_of_one_user_is_not_served_to_another(): void
    {
        $this->fakeMart();
        $assortment = app(ClickHouseAssortment::class);

        $this->actingAs($this->user('marketer'));
        $this->assertCount(3, $assortment->categories());

        // Кэш уже тёплый — но для другой области. Ограниченный пользователь обязан получить свой список, а не общий.
        $this->actingAs($this->user('category-manager', 'Категория А'));
        $this->assertSame(['Категория А'], $assortment->categories());

        // И наоборот: чужой узкий список не достаётся тому, у кого области нет.
        $this->actingAs($this->user('marketer'));
        $this->assertCount(3, $assortment->categories());
    }

    public function test_two_restricted_users_with_different_categories_do_not_share_a_cache_entry(): void
    {
        $this->fakeMart();
        $assortment = app(ClickHouseAssortment::class);

        $this->actingAs($this->user('category-manager', 'Категория А'));
        $first = $assortment->categories();

        $this->actingAs($this->user('category-manager', 'Категория В'));
        $second = $assortment->categories();

        $this->assertSame(['Категория А'], $first);
        $this->assertSame(['Категория В'], $second);
    }

    public function test_the_category_of_a_product_word_does_not_reveal_a_category_outside_the_scope(): void
    {
        $this->fakeMart();
        $this->actingAs($this->user('category-manager', 'Категория В'));

        // Слово лежит в основном в «Категория А» (оно ведёт по числу позиций), но пользователю она не закреплена.
        $this->assertSame('Категория В', app(ClickHouseAssortment::class)->categoryOfNameStem('слово'));
        $this->assertStringContainsString("category IN ('Категория В')", $this->lastQuery('GROUP BY category'));
    }

    public function test_counts_of_names_are_taken_inside_the_scope(): void
    {
        $this->fakeMart();
        $this->actingAs($this->user('category-manager', 'Категория А'));
        $assortment = app(ClickHouseAssortment::class);

        $this->assertSame(['слово' => 1], $assortment->countInProductNames(['слово']));
        $this->assertStringContainsString("category IN ('Категория А')", $this->lastQuery('countIf('));

        $assortment->countNamesWithAllStems(['слово', 'ещё']);
        $this->assertStringContainsString("category IN ('Категория А')", $this->lastQuery('count() AS n'));
    }

    public function test_the_directory_works_under_an_explicit_scope_with_a_cold_cache(): void
    {
        $this->fakeMart();

        // Внутри `CategoryScope::run` запрос без условия по категории не отправляется вовсе; справочник его и не отправляет.
        $result = CategoryScope::run(['Категория А'], fn (): array => app(ClickHouseAssortment::class)->categories());

        $this->assertSame(['Категория А'], $result);
    }

    public function test_the_store_directory_is_a_network_level_reference_outside_the_category_scope(): void
    {
        Http::fake(fn (Request $request) => Http::response(implode("\n", [
            json_encode(['value' => 'Магазин 1']),
            json_encode(['value' => 'Магазин 2']),
        ])));

        $this->actingAs($this->user('category-manager', 'Категория А'));

        // Склады — справочник сети, а не ассортимента: названия магазинов видны всем с доступом к аналитике.
        $this->assertSame(['Магазин 1', 'Магазин 2'], app(ClickHouseAssortment::class)->warehouses());
    }

    public function test_without_a_user_there_is_no_restriction(): void
    {
        $this->fakeMart();

        $this->assertCount(3, app(ClickHouseAssortment::class)->categories());
    }

    private function lastQuery(string $needle): string
    {
        foreach (array_reverse($this->sent) as $sql) {
            if (str_contains($sql, $needle)) {
                return $sql;
            }
        }

        $this->fail('Запрос с «'.$needle.'» не отправлялся.');
    }
}
