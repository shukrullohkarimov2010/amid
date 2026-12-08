<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\WorkspaceRole;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Главная страница ведёт каждую роль в её рабочее место.
 *
 * Роль, выданная администратором (менеджер категорий, маркетолог, аналитик), не входит в список
 * открытой регистрации, и главная страница отвечала ей отказом: «Ваша роль не настроена».
 */
class DashboardSendsEveryRoleToItsWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleAndPermissionSeeder::class);
        config(['auth.public_registration_roles' => ['client']]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function workspaceRoles(): array
    {
        return [
            'category manager' => [WorkspaceRole::CategoryManager->value],
            'marketer' => [WorkspaceRole::Marketer->value],
            'financial analyst' => [WorkspaceRole::FinancialAnalyst->value],
            'client' => [WorkspaceRole::Client->value],
        ];
    }

    #[DataProvider('workspaceRoles')]
    public function test_a_role_is_sent_to_its_own_workspace(string $role): void
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route(WorkspaceRole::from($role)->routeName()));
    }

    public function test_the_administrator_still_sees_the_dashboard(): void
    {
        $user = User::factory()->create();
        $user->assignRole(WorkspaceRole::Admin->value);

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_a_user_without_any_role_is_still_refused(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertForbidden();
    }
}
