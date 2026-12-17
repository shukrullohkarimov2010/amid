<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserCategory;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\PivotQueryTool;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Результат инструмента говорит, в какой области данных он посчитан (QA-004, QA-019).
 *
 * Пользователь с закреплёнными категориями получает подитог своей области. Доля от этого подитога в ответе
 * не должна выглядеть как доля в сети: на «долю в выручке сети» отвечали «100 %» при настоящих 0,69 %.
 */
final class ProvenanceScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        Cache::flush();
        Carbon::setTestNow('2026-12-04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function userWithRole(string $role, string ...$categories): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        foreach ($categories as $category) {
            UserCategory::factory()->create(['user_id' => $user->id, 'category' => $category]);
        }

        return $user;
    }

    private function pivot(): PivotQueryTool
    {
        $schema = new AnalyticsSchema;
        $warehouse = new class extends ClickHouseService
        {
            public function __construct() {}

            public function readQuery(string $query): array
            {
                return match (true) {
                    str_contains($query, 'min(date)') => [['first_date' => '2026-09-05', 'last_date' => '2026-12-03', 'rows' => 1000]],
                    str_contains($query, 'max(updated_at)') => [['updated_at' => '2026-12-03 03:00:00']],
                    str_contains($query, 'AS day, count() AS lines') => [],
                    str_contains($query, 'DISTINCT') => [['value' => 'Игрушки']],
                    str_contains($query, 'd_warehouse') && str_contains($query, "category = 'Игрушки'") => [['d_warehouse' => 'Большой', 'm_revenue' => 200.0], ['d_warehouse' => 'Малый', 'm_revenue' => 50.0]],
                    str_contains($query, 'd_warehouse') => [['d_warehouse' => 'Большой', 'm_revenue' => 400.0], ['d_warehouse' => 'Малый', 'm_revenue' => 100.0]],
                    str_contains($query, "category = 'Игрушки'") => [['m_revenue' => 250.0]],
                    default => [['m_revenue' => 500.0]],
                };
            }
        };

        return new PivotQueryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));
    }

    /**
     * @return array<string, mixed>
     */
    private function shareOfToys(?User $user): array
    {
        $result = $this->pivot()->execute([
            'table' => 'sales',
            'measures' => ['revenue'],
            'dimensions' => ['warehouse'],
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Игрушки']],
            'share_of_whole' => true,
        ], $user);

        $this->assertTrue($result['success'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result;
    }

    public function test_a_restricted_user_gets_the_scope_in_provenance(): void
    {
        $result = $this->shareOfToys($this->userWithRole('category-manager', 'Игрушки', 'Книга'));

        $this->assertTrue($result['provenance']['scope']['limited']);
        $this->assertSame(2, $result['provenance']['scope']['categories_count']);
        $this->assertStringContainsString('только по доступным пользователю категориям', (string) $result['provenance']['scope']['note']);
        $this->assertNotSame('', (string) $result['provenance']['scope_hash']);
    }

    public function test_an_unrestricted_user_gets_an_unlimited_scope(): void
    {
        $result = $this->shareOfToys($this->userWithRole('admin'));

        $this->assertFalse($result['provenance']['scope']['limited']);
        $this->assertSame(0, $result['provenance']['scope']['categories_count']);
        $this->assertNull($result['provenance']['scope']['note']);
    }

    public function test_scopes_of_different_users_have_different_hashes(): void
    {
        $toys = $this->shareOfToys($this->userWithRole('category-manager', 'Игрушки'));
        $books = $this->shareOfToys($this->userWithRole('category-manager', 'Игрушки', 'Книга'));
        $admin = $this->shareOfToys($this->userWithRole('admin'));

        $this->assertNotSame($toys['provenance']['scope_hash'], $books['provenance']['scope_hash']);
        $this->assertNotSame($toys['provenance']['scope_hash'], $admin['provenance']['scope_hash']);
    }

    public function test_the_share_of_a_restricted_user_is_not_called_a_network_share(): void
    {
        $data = $this->shareOfToys($this->userWithRole('category-manager', 'Игрушки', 'Книга'))['data'];

        $this->assertSame('allowed_categories', $data['whole_scope']);
        $this->assertStringContainsString('а не от всей сети', $data['conclusion']);
        $this->assertStringContainsString('«от сети» и «от общей выручки сети» не пиши', $data['answer_guidance']);
    }

    public function test_the_share_of_an_unrestricted_user_is_a_network_share(): void
    {
        $data = $this->shareOfToys($this->userWithRole('admin'))['data'];

        $this->assertArrayNotHasKey('whole_scope', $data);
        $this->assertStringNotContainsString('а не от всей сети', $data['conclusion']);
        $this->assertStringNotContainsString('посчитан только по доступным пользователю категориям', $data['answer_guidance']);
    }
}
