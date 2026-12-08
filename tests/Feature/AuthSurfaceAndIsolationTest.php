<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatJob;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\UploadedDataset;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Поверхность входа и изоляция пользователей, проверенные сквозным обходом маршрутов.
 *
 * Точечные тесты уже есть у каждой подсистемы; этот ловит то, чего они не видят: новый маршрут,
 * добавленный без middleware аутентификации, и чужой идентификатор в любом из адресов.
 */
class AuthSurfaceAndIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** Адреса, которые вправе открывать гость. Любой другой обязан его отвергать. */
    private const PUBLIC_URIS = [
        '/', 'login', 'register', 'forgot-password', 'reset-password', 'reset-password/{token}',
        'up', 'api/v1/health', 'sanctum/csrf-cookie',
        // Письмо подтверждения проверяет подпись ссылки, а не сессию.
        'verify-email/{id}/{hash}',
        // Отдача файлов диска только по подписанной ссылке (проверяется отдельно ниже).
        'storage/{path}',
        // Служебный маршрут Laravel Boost: есть только в окружении разработки (require-dev).
        '_boost/browser-logs',
    ];

    private function userWithRole(string $role): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_every_route_outside_the_public_list_rejects_a_guest(): void
    {
        $leaks = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (in_array($uri, self::PUBLIC_URIS, true)) {
                continue;
            }

            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $path = '/'.preg_replace('/\{[^}]+\}/', '1', $uri);

            $response = $this->json($method, $path);

            if (! in_array($response->getStatusCode(), [301, 302, 401, 403, 404, 419], true)) {
                $leaks[] = "{$method} {$path} -> {$response->getStatusCode()}";
            }
        }

        $this->assertSame([], $leaks, "Маршруты, открытые гостю:\n".implode("\n", $leaks));
    }

    public function test_files_of_the_private_disk_are_not_served_without_a_signature(): void
    {
        $this->get('/storage/uploads/anything.csv')->assertStatus(403);
    }

    public function test_the_public_health_check_does_not_reveal_the_environment(): void
    {
        $this->getJson('/api/v1/health')
            ->assertSuccessful()
            ->assertJsonMissingPath('environment')
            ->assertJsonMissingPath('version');
    }

    public function test_a_foreign_conversation_cannot_be_read_renamed_or_deleted(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $conversation = Conversation::factory()->for($owner)->create(['title' => 'Закрытая переписка']);
        ChatMessage::query()->create(['conversation_id' => $conversation->id, 'user_id' => $owner->id, 'role' => 'user', 'content' => 'секретный вопрос']);

        $this->actingAs($stranger)->getJson("/chat/conversations/{$conversation->id}")->assertNotFound();
        $this->actingAs($stranger)->patchJson("/chat/conversations/{$conversation->id}", ['title' => 'взломано'])->assertNotFound();
        $this->actingAs($stranger)->deleteJson("/chat/conversations/{$conversation->id}")->assertNotFound();
        $this->actingAs($stranger)->postJson("/chat/conversations/{$conversation->id}/share", ['recipient_id' => $stranger->id])->assertStatus(404);

        $this->assertSame('Закрытая переписка', $conversation->fresh()->title);
        $this->assertSame(1, ChatMessage::query()->where('conversation_id', $conversation->id)->count());
    }

    public function test_the_list_of_conversations_never_contains_foreign_threads(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        Conversation::factory()->for($owner)->create(['title' => 'Чужой разговор']);

        $this->actingAs($stranger)->getJson('/chat/conversations')
            ->assertOk()
            ->assertJsonCount(0, 'conversations');
    }

    public function test_clearing_history_touches_only_the_callers_threads(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        Conversation::factory()->for($owner)->count(2)->create();
        Conversation::factory()->for($stranger)->create();

        $this->actingAs($stranger)->deleteJson('/chat/conversations')->assertSuccessful();

        $this->assertSame(2, Conversation::query()->where('user_id', $owner->id)->count());
        $this->assertSame(0, Conversation::query()->where('user_id', $stranger->id)->count());
    }

    public function test_a_foreign_dataset_cannot_be_activated_or_deleted(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $dataset = UploadedDataset::factory()->create(['user_id' => $owner->id, 'is_active' => false, 'expires_at' => now()->addDay()]);

        $this->actingAs($stranger)->postJson("/chat/datasets/{$dataset->id}/activate")->assertNotFound();
        $this->actingAs($stranger)->deleteJson("/chat/datasets/{$dataset->id}")->assertNotFound();

        $this->assertFalse((bool) $dataset->fresh()->is_active);
        $this->assertNotNull(UploadedDataset::query()->find($dataset->id));
    }

    public function test_a_chat_job_is_readable_by_its_owner_and_not_by_a_stranger(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $job = ChatJob::factory()->create(['user_id' => $owner->id, 'status' => 'completed', 'response' => 'секретный ответ']);

        $this->actingAs($owner)->getJson("/api/v1/chat/jobs/{$job->id}")->assertOk();

        $response = $this->actingAs($stranger)->getJson("/api/v1/chat/jobs/{$job->id}")->assertForbidden();
        $this->assertStringNotContainsString('секретный ответ', $response->getContent());
    }

    public function test_a_client_cannot_use_admin_surfaces(): void
    {
        $client = $this->userWithRole('client');

        foreach (['/admin', '/admin/users', '/one-c', '/analytics', '/api/v1/metrics', '/api/v1/integrations', '/api/v1/system/stats'] as $uri) {
            $status = $this->actingAs($client)->getJson($uri)->getStatusCode();

            $this->assertContains($status, [302, 403], "{$uri} открыт клиенту ({$status})");
        }

        $this->actingAs($client)->postJson('/admin/users', [
            'name' => 'x', 'email' => 'x@example.test', 'password' => 'Passw0rd!x1', 'password_confirmation' => 'Passw0rd!x1', 'role' => 'admin',
        ])->assertForbidden();

        $this->assertNull(User::query()->where('email', 'x@example.test')->first());
    }

    public function test_registration_cannot_grant_a_privileged_role(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->post('/register', [
            'name' => 'Intruder', 'email' => 'intruder@example.test', 'password' => 'Passw0rd!x1', 'password_confirmation' => 'Passw0rd!x1',
            'role' => 'admin',
        ])->assertSessionHasErrors('role');

        $this->assertNull(User::query()->where('email', 'intruder@example.test')->first());

        $this->post('/register', [
            'name' => 'Honest', 'email' => 'honest@example.test', 'password' => 'Passw0rd!x1', 'password_confirmation' => 'Passw0rd!x1',
            'role' => 'client', 'roles' => ['admin'],
        ]);

        $user = User::query()->where('email', 'honest@example.test')->firstOrFail();
        $this->assertTrue($user->hasRole('client'));
        $this->assertFalse($user->hasRole('admin'));
    }

    public function test_profile_update_cannot_change_roles_or_department(): void
    {
        $client = $this->userWithRole('client');

        $this->actingAs($client)->patch('/profile', [
            'name' => 'Changed', 'email' => $client->email, 'role' => 'admin', 'roles' => ['admin'], 'department_id' => 99, 'warehouse_id' => 99,
        ]);

        $client->refresh();

        $this->assertFalse($client->hasRole('admin'));
        $this->assertNull($client->department_id);
    }
}
