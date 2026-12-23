<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Drivers\LLM\AnthropicDriver;
use App\Drivers\LLM\OllamaDriver;
use App\Drivers\LLM\OpenAiDriver;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Llm\LlmRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Выбор модели в чате: локальная или облачная, с названием.
 *
 * Облачный пункт в списке есть, только когда для него задан ключ, а недоступная модель отвергается
 * явно — молчаливая подмена отправила бы данные туда, куда человек не выбирал.
 */
class LlmChoiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.llm.driver' => 'ollama',
            'services.llm.allow_switch' => true,
            'services.ollama.model' => 'qwen3.5:9b',
            'services.anthropic.api_key' => '',
            'services.openai.api_key' => '',
            'services.openai.model' => 'gpt-6-luna',
            'services.anthropic.model' => 'claude-sonnet-5-5',
            'services.anthropic.models' => [],
        ]);
    }

    private function router(): LlmRouter
    {
        return new LlmRouter(new OllamaDriver);
    }

    public function test_every_choice_carries_a_hint_about_its_strengths_and_whether_it_can_search_the_web(): void
    {
        config([
            'services.openai.api_key' => 'sk-test', 'services.openai.models' => ['gpt-6-luna', 'gpt-6.1-sol'],
            'services.anthropic.api_key' => 'sk-ant-test',
        ]);

        $byModel = [];

        foreach ($this->router()->choices() as $choice) {
            $this->assertNotSame('', $choice['hint'], $choice['id']);
            $byModel[$choice['model']] = $choice;
        }

        $this->assertFalse($byModel['qwen3.5:9b']['web']);
        $this->assertFalse($byModel['claude-sonnet-5-5']['web']);
        $this->assertTrue($byModel['gpt-6-luna']['web']);
        $this->assertTrue($byModel['gpt-6.1-sol']['web']);
        $this->assertStringContainsString('Быстрее', $byModel['gpt-6-luna']['hint']);
        $this->assertStringContainsString('устойчивее', $byModel['gpt-6.1-sol']['hint']);
        $this->assertStringContainsString('на сервере', $byModel['qwen3.5:9b']['hint']);
    }

    public function test_without_keys_only_the_local_model_is_offered(): void
    {
        $choices = $this->router()->choices();

        $this->assertSame(['local'], array_column($choices, 'id'));
        $this->assertSame('qwen3.5:9b', $choices[0]['model']);
        $this->assertSame('local', $choices[0]['kind']);
    }

    public function test_a_cloud_model_appears_once_its_key_is_set(): void
    {
        config(['services.openai.api_key' => 'sk-test', 'services.anthropic.api_key' => 'sk-ant-test']);

        $choices = $this->router()->choices();

        $this->assertSame(['local', 'anthropic', 'openai'], array_column($choices, 'id'));
        $this->assertSame(['gpt-6-luna'], array_column(array_filter($choices, fn (array $c): bool => $c['id'] === 'openai'), 'model'));
        $this->assertSame('cloud', $choices[2]['kind']);
    }

    public function test_sonnet_and_haiku_are_separate_choices_and_switch_without_reusing_the_other_model(): void
    {
        config([
            'services.llm.driver' => 'anthropic',
            'services.anthropic.api_key' => 'test-key',
            'services.anthropic.models' => ['claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-haiku-5-5'],
        ]);
        $router = $this->router();
        $haiku = 'anthropic:claude-haiku-5-5';
        $this->assertSame(['local', 'anthropic', $haiku], array_column($router->choices(), 'id'));
        $this->assertFalse($router->isAvailable('anthropic:unknown'));
        Http::fake(['*' => Http::response([
            'content' => [['type' => 'text', 'text' => 'Готово']],
            'stop_reason' => 'end_turn',
        ])]);
        $messages = [['role' => 'user', 'content' => 'Проверка']];
        $router->chat($messages);
        $router->select($haiku);
        $this->assertSame('claude-haiku-5-5', $router->selected()['model']);
        $router->chat($messages);
        $router->withShortTimeout(5)->chat($messages);
        $router->select('anthropic');
        $router->chat($messages);
        $requests = Http::recorded()->map(static fn (array $pair): array => $pair[0]->data())->all();
        $this->assertSame(['claude-sonnet-5-5', 'claude-haiku-5-5', 'claude-haiku-5-5', 'claude-sonnet-5-5'], array_column($requests, 'model'));
        $this->assertSame(['between_tools', 'disabled', 'disabled', 'between_tools'], array_column(array_column($requests, 'thinking'), 'type'));
        config(['services.llm.allow_switch' => false]);
        $this->assertSame(['anthropic'], array_column($router->choices(), 'id'));
        config(['services.anthropic.api_key' => '']);
        $this->assertSame(['local'], array_column($router->choices(), 'id'));
    }

    public function test_the_default_follows_the_configuration_and_falls_back_to_local_without_a_key(): void
    {
        config(['services.llm.driver' => 'openai']);
        $this->assertSame('local', $this->router()->defaultId());

        config(['services.openai.api_key' => 'sk-test']);
        $this->assertSame('openai', $this->router()->defaultId());
    }

    public function test_selecting_switches_the_driver_for_the_request(): void
    {
        config(['services.openai.api_key' => 'sk-test', 'services.anthropic.api_key' => 'sk-ant-test']);
        $router = $this->router();

        $this->assertInstanceOf(OllamaDriver::class, $router->driver());

        $router->select('openai');
        $this->assertInstanceOf(OpenAiDriver::class, $router->driver()->inner());
        $this->assertSame('gpt-6-luna', $router->selected()['model']);

        $router->select('anthropic');
        $this->assertInstanceOf(AnthropicDriver::class, $router->driver()->inner());

        $router->select(null);
        $this->assertSame('local', $router->selectedId());
    }

    public function test_an_unavailable_model_is_rejected_not_replaced(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->router()->select('openai');
    }

    public function test_a_hidden_model_is_not_offered_and_the_default_moves_to_the_first_offered(): void
    {
        config([
            'services.llm.driver' => 'openai',
            'services.llm.hidden_models' => ['qwen3.5:9b', 'gpt-6-luna'],
            'services.openai.api_key' => 'sk-test', 'services.openai.models' => ['gpt-6-luna'],
            'services.anthropic.api_key' => 'sk-ant-test', 'services.anthropic.model' => 'claude-sonnet-5-6',
            'services.anthropic.models' => ['claude-haiku-5-5'],
        ]);
        $router = $this->router();

        $this->assertSame(['claude-sonnet-5-6', 'claude-haiku-5-5'], array_column($router->choices(), 'model'));
        $this->assertSame('anthropic', $router->defaultId());
        $this->assertFalse($router->isAvailable('local'));
        $this->assertFalse($router->isAvailable('openai'));

        // Без ключей облачных моделей скрывать нечем: список не должен остаться пустым.
        config(['services.anthropic.api_key' => '', 'services.openai.api_key' => '']);
        $this->assertSame(['local'], array_column($router->choices(), 'id'));
        $this->assertSame('local', $router->defaultId());
    }

    public function test_switching_can_be_turned_off(): void
    {
        config(['services.openai.api_key' => 'sk-test', 'services.llm.driver' => 'openai', 'services.llm.allow_switch' => false]);
        $router = $this->router();

        $this->assertSame(['openai'], array_column($router->choices(), 'id'));
        $this->assertFalse($router->isAvailable('local'));
    }

    public function test_the_list_endpoint_names_the_models_and_hides_the_keys(): void
    {
        config([
            'services.openai.api_key' => 'sk-secret-value',
            'services.anthropic.api_key' => 'anthropic-test-secret',
            'services.anthropic.models' => ['claude-sonnet-5-5', 'claude-haiku-5-5'],
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/chat/models');

        $response->assertOk()->assertJsonPath('default', 'local')->assertJsonCount(4, 'choices')
            ->assertJsonFragment(['id' => 'anthropic', 'model' => 'claude-sonnet-5-5'])
            ->assertJsonFragment(['id' => 'anthropic:claude-haiku-5-5', 'model' => 'claude-haiku-5-5']);
        $this->assertStringNotContainsString('sk-secret-value', $response->getContent());
        $this->assertStringNotContainsString('anthropic-test-secret', $response->getContent());
        $this->assertStringContainsString('gpt-6-luna', $response->getContent());
    }

    public function test_a_question_with_an_unavailable_model_is_refused_before_anything_is_sent(): void
    {
        $user = User::factory()->create();
        $this->mock(AgentService::class)->shouldNotReceive('streamQuery');

        $this->actingAs($user)
            ->postJson('/chat/stream', ['query' => 'Привет', 'model' => 'openai'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'model_unavailable');
    }

    public function test_a_question_with_an_available_model_selects_it_and_names_it_in_the_answer(): void
    {
        config(['services.openai.api_key' => 'sk-test']);
        $user = User::factory()->create();

        $this->mock(AgentService::class)
            ->shouldReceive('streamQuery')
            ->andReturn((function () {
                yield "event: done\ndata: ".json_encode(['source' => 'llm', 'tool_calls' => []])."\n\n";
            })());

        $response = $this->actingAs($user)->postJson('/chat/stream', ['query' => 'Привет', 'model' => 'openai']);

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertSame('openai', app(LlmRouter::class)->selectedId());
        $this->assertStringContainsString('"model":"gpt-6-luna"', $content);
        $this->assertStringContainsString('"kind":"cloud"', $content);
    }
}
