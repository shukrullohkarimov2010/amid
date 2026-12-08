<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\ChatJob;
use App\Models\User;
use App\Services\Agent\AgentResponse;
use App\Services\Agent\AgentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Вход /api/v1/chat/jobs отдавал ответ модели клиенту напрямую: ни сверки чисел с данными инструментов,
 * ни защиты от утечки, которые стоят на /chat/ask и в потоке. Выдуманная сумма уходила как есть.
 */
class ChatJobAnswerIsVerifiedTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }

    public function test_an_invented_figure_is_blocked_and_the_job_is_marked_failed(): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andReturn(new AgentResponse(
                content: 'Выручка за октябрь составила 987 654 321,00 ₽.',
                source: 'llm',
                userId: $user->id,
                query: 'выручка за октябрь',
                executionTimeMs: 5,
                metadata: ['tool_calls' => [
                    new ToolCall('1', 'run_pivot_query', [], ['success' => true, 'data' => ['rows' => [['revenue' => 1234.5]]]]),
                ], 'is_data_query' => true],
            ));

        $response = $this->actingAs($user)
            ->postJson('/api/v1/chat/jobs', ['query' => 'выручка за октябрь'])
            ->assertStatus(422)
            ->assertJsonPath('status', 'failed');

        $this->assertStringNotContainsString('987 654 321', $response->getContent());
        $this->assertSame('failed', ChatJob::query()->latest('id')->value('status'));
        $this->assertNull(ChatJob::query()->latest('id')->value('response'), 'Заблокированный ответ не сохраняется как ответ.');
    }

    public function test_a_plain_answer_without_figures_still_completes(): void
    {
        $user = $this->admin();

        $this->mock(AgentService::class)
            ->shouldReceive('processQuery')
            ->andReturn(new AgentResponse(
                content: 'Привет! Чем могу помочь?',
                source: 'llm',
                userId: $user->id,
                query: 'привет',
                executionTimeMs: 5,
                metadata: ['tool_calls' => []],
            ));

        $this->actingAs($user)
            ->postJson('/api/v1/chat/jobs', ['query' => 'привет'])
            ->assertStatus(202)
            ->assertJsonPath('status', 'completed');
    }
}
