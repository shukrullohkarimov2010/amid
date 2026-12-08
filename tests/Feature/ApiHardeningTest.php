<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatJob;
use App\Models\User;
use App\Services\Agent\AgentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Закрытые двери API.
 *
 * Найдено проверкой маршрутов, а не живым вопросом: обе дыры не видны
 * ни в одном ответе чата.
 */
class ApiHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * Сводка по системе — число пользователей, объём журнала, размер кэша —
     * была открыта любому вошедшему, включая роль клиента. Соседние
     * /metrics и /integrations закрыты правом manage_users.
     */
    public function test_system_statistics_are_for_administrators_only(): void
    {
        $this->actingAs($this->userWithRole('client'))
            ->getJson('/api/v1/system/stats')
            ->assertForbidden();

        $this->actingAs($this->userWithRole('admin'))
            ->getJson('/api/v1/system/stats')
            ->assertOk()
            ->assertJsonStructure(['users_count', 'documents_indexed']);
    }

    /**
     * Текст исключения уходил клиенту как есть: путь к файлу, фрагмент SQL,
     * адрес внутреннего сервиса. В журнал и в запись задания он попадает —
     * но не в ответ.
     */
    public function test_a_failed_chat_job_does_not_leak_the_exception_text(): void
    {
        $user = $this->userWithRole('admin');

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andThrow(new \RuntimeException('SQLSTATE[HY000] C:\OSPanel\home\Amid-AI\.env secret-token-123'));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/jobs', ['query' => 'выручка за июль 2026'])
            ->assertStatus(500);

        $this->assertStringNotContainsString('secret-token-123', $response->getContent());
        $this->assertStringNotContainsString('OSPanel', $response->getContent());
        $response->assertJsonPath('status', 'failed');

        // Для разбора остаётся запись задания, а не ответ клиенту.
        $this->assertStringContainsString('secret-token-123', (string) ChatJob::query()->latest('id')->value('error_message'));

        // И повторное чтение задания тоже не выдаёт сохранённый текст.
        $read = $this->actingAs($user)->getJson('/api/v1/chat/jobs/'.$response->json('job_id'))->assertOk();

        $this->assertStringNotContainsString('secret-token-123', $read->getContent());
    }

    public function test_another_users_job_is_not_readable(): void
    {
        $owner = $this->userWithRole('client');
        $stranger = User::factory()->create();
        $stranger->assignRole('client');

        $job = ChatJob::query()->create([
            'user_id' => $owner->id,
            'query' => 'x',
            'status' => 'completed',
            'response' => 'чужой ответ',
        ]);

        $this->actingAs($stranger)->getJson('/api/v1/chat/jobs/'.$job->id)->assertForbidden();
        $this->actingAs($owner)->getJson('/api/v1/chat/jobs/'.$job->id)->assertOk();
    }

    /**
     * Каждый вход в чат ограничен одним и тем же правилом. Маршрут заданий был
     * единственным без предела, и ограничение на соседних входах им обходилось.
     */
    public function test_the_job_route_carries_the_same_throttle_as_the_other_chat_entries(): void
    {
        $middleware = static function (string $uri): array {
            foreach (app('router')->getRoutes() as $route) {
                if ($route->uri() === $uri && in_array('POST', $route->methods(), true)) {
                    return array_values(array_filter(
                        $route->gatherMiddleware(),
                        static fn ($name): bool => is_string($name) && str_starts_with($name, 'throttle'),
                    ));
                }
            }

            return ['маршрут не найден: '.$uri];
        };

        $this->assertSame($middleware('api/v1/chat/ask'), $middleware('api/v1/chat/jobs'));
        $this->assertSame($middleware('api/v1/chat/stream'), $middleware('api/v1/chat/jobs'));
    }
}
