<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Drivers\LLM\AnthropicDriver;
use App\Drivers\LLM\OllamaDriver;
use App\DTO\ToolCallDefinition;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use App\Services\Llm\LlmRouter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Облачный драйвер: перевод формата агента (Ollama/OpenAI) в формат Anthropic и обратно.
 *
 * Живого ключа здесь нет, поэтому HTTP подменён. Проверяется то, что можно проверить
 * без сети и что при ошибке даёт отказ API целиком: форма запроса. Настоящий круг с
 * вызовом инструмента проверяет `php artisan llm:check` после появления ключа.
 */
class AnthropicDriverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.llm.driver' => 'anthropic',
            'services.anthropic.api_key' => 'sk-ant-test',
            'services.anthropic.model' => 'claude-sonnet-5-5',
            'services.anthropic.retries' => 2,
        ]);
    }

    private function driver(): AnthropicDriver
    {
        return new AnthropicDriver(new OllamaDriver);
    }

    /** @return array<string, mixed> */
    private function ok(array $content, string $stop = 'end_turn'): array
    {
        return [
            'id' => 'msg_1',
            'model' => 'claude-sonnet-5-5',
            'content' => $content,
            'stop_reason' => $stop,
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 40, 'cache_read_input_tokens' => 1000],
        ];
    }

    /** @return array<string, mixed> */
    private function sentBody(): array
    {
        $body = null;

        Http::assertSent(function (Request $request) use (&$body): bool {
            $body = $request->data();

            return true;
        });

        return (array) $body;
    }

    public function test_it_is_chosen_by_the_configuration(): void
    {
        $this->assertInstanceOf(LlmRouter::class, app(LLMDriver::class));
        $this->assertInstanceOf(AnthropicDriver::class, app(LlmRouter::class)->driver()->inner());

        config(['services.llm.driver' => 'ollama']);
        $this->app->forgetInstance(LLMDriver::class);
        $this->app->forgetInstance(LlmRouter::class);

        $this->assertInstanceOf(OllamaDriver::class, app(LlmRouter::class)->driver());
    }

    public function test_the_request_carries_the_key_the_version_and_no_sampling_parameters(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->ok([['type' => 'text', 'text' => 'Готов.']]))]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'Привет']], [], ['temperature' => 0.0, 'top_p' => 0.9]);

        $this->assertSame('Готов.', $response->content);
        $this->assertSame(FinishReason::Stop, $response->finishReason);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->header('x-api-key') === ['sk-ant-test']
                && $request->header('anthropic-version') === ['2023-06-01']
                && ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body)
                && ! array_key_exists('stop', $body);
        });
    }

    public function test_all_system_messages_are_gathered_into_the_top_level_system(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([
            ['role' => 'system', 'content' => 'Правила'],
            ['role' => 'user', 'content' => 'Вопрос'],
            ['role' => 'system', 'content' => 'Подсказка о намерении'],
        ]);

        $body = $this->sentBody();

        $this->assertSame(['Правила', 'Подсказка о намерении'], array_column($body['system'], 'text'));
        // Общая для вопросов часть кэшируется отдельно от вопроса.
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertSame(['user'], array_column($body['messages'], 'role'));
    }

    public function test_a_tool_round_is_translated_with_the_result_right_after_the_call(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'Выручка 5']]))]);

        $this->driver()->chat([
            ['role' => 'user', 'content' => 'Какая выручка?'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                'id' => 'toolu_1', 'type' => 'function',
                'function' => ['name' => 'run_pivot_query', 'arguments' => (object) ['measure' => 'revenue']],
            ]]],
            ['role' => 'tool', 'content' => '{"success":true}', 'tool_call_id' => 'toolu_1'],
        ]);

        $messages = $this->sentBody()['messages'];

        $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertSame('tool_use', $messages[1]['content'][0]['type']);
        $this->assertSame(['measure' => 'revenue'], $messages[1]['content'][0]['input']);
        $this->assertSame('tool_result', $messages[2]['content'][0]['type']);
        $this->assertSame('toolu_1', $messages[2]['content'][0]['tool_use_id']);
    }

    public function test_a_call_without_arguments_is_sent_as_an_object_not_a_list(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([
            ['role' => 'user', 'content' => 'вопрос'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
                'id' => 'toolu_1', 'function' => ['name' => 'describe', 'arguments' => []],
            ]]],
            ['role' => 'tool', 'content' => '{}', 'tool_call_id' => 'toolu_1'],
        ]);

        Http::assertSent(fn (Request $request): bool => str_contains(json_encode($request->data()), '"input":{}'));
    }

    public function test_a_result_the_model_never_asked_for_is_passed_as_plain_text(): void
    {
        // Вызов запланировал код, а не модель: в истории нет сообщения ассистента с таким tool_use.
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([
            ['role' => 'user', 'content' => 'вопрос'],
            ['role' => 'tool', 'content' => '{"revenue":5}', 'tool_call_id' => 'planned_1'],
        ]);

        $messages = $this->sentBody()['messages'];

        $this->assertCount(1, $messages);
        $this->assertSame('text', $messages[0]['content'][1]['type']);
        $this->assertStringContainsString('{"revenue":5}', $messages[0]['content'][1]['text']);
        $this->assertNotContains('tool_result', array_column($messages[0]['content'], 'type'));
    }

    public function test_calls_cut_off_by_the_call_limit_get_a_stub_result(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $call = static fn (string $id): array => ['id' => $id, 'function' => ['name' => 'x', 'arguments' => []]];

        $this->driver()->chat([
            ['role' => 'user', 'content' => 'вопрос'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [$call('toolu_a'), $call('toolu_b')]],
            ['role' => 'tool', 'content' => '{"ok":1}', 'tool_call_id' => 'toolu_a'],
        ]);

        $results = $this->sentBody()['messages'][2]['content'];

        $this->assertSame(['toolu_b', 'toolu_a'], array_column($results, 'tool_use_id'), 'заглушка стоит первой, tool_result идут перед текстом');
        $this->assertTrue($results[0]['is_error']);
    }

    public function test_the_dialogue_starts_and_ends_with_the_user(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([
            ['role' => 'assistant', 'content' => 'Ранее я ответил'],
        ]);

        $roles = array_column($this->sentBody()['messages'], 'role');

        $this->assertSame('user', $roles[0]);
        $this->assertSame('user', end($roles), 'ответ ассистента последним — это предзаполнение, его новые модели отвергают');
    }

    public function test_tools_are_sent_with_a_valid_schema_even_without_properties(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat(
            [['role' => 'user', 'content' => 'q']],
            [new ToolCallDefinition(name: 'ping', description: 'проверка', inputSchema: ['type' => 'object', 'properties' => [], 'required' => []])],
        );

        Http::assertSent(function (Request $request): bool {
            $json = json_encode($request->data());

            return str_contains($json, '"input_schema":{"type":"object","properties":{}}');
        });
    }

    public function test_a_tool_call_in_the_answer_becomes_a_tool_call_object(): void
    {
        Http::fake(['*' => Http::response($this->ok([
            ['type' => 'text', 'text' => 'Сейчас посчитаю.'],
            ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'run_pivot_query', 'input' => ['measure' => 'revenue']],
        ], 'tool_use'))]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame(FinishReason::ToolCalls, $response->finishReason);
        $this->assertSame('Сейчас посчитаю.', $response->content);
        $this->assertSame('toolu_9', $response->toolCalls[0]->id);
        $this->assertSame('run_pivot_query', $response->toolCalls[0]->name);
        $this->assertSame(['measure' => 'revenue'], $response->toolCalls[0]->arguments);
        $this->assertSame(1000, $response->metadata['cache_read_input_tokens']);
    }

    public function test_thinking_follows_the_model(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);
        $this->assertSame(['type' => 'between_tools'], $this->sentBody()['thinking']);

        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);
        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);
        $this->assertSame(['type' => 'disabled'], $this->sentBody()['thinking']);
    }

    public function test_the_refusal_fallback_is_on_for_sonnet_and_off_for_haiku(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);
        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        Http::assertSent(fn (Request $request): bool => ($request->data()['fallbacks'] ?? null) === 'default'
            && $request->header('anthropic-beta') === ['server-side-fallback-2026-07-01']);

        config(['services.anthropic.model' => 'claude-haiku-5-5']);
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);
        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('fallbacks', $request->data()));
    }

    /**
     * У Sonnet 5.6 размышления выключить нельзя: `between_tools` и `disabled` дают 400 —
     * даже принудительная настройка из .env не должна уходить в запрос.
     */
    public function test_sonnet_5_6_is_never_asked_to_stop_thinking(): void
    {
        config(['services.anthropic.model' => 'claude-sonnet-5-6']);

        foreach (['auto', 'between_tools', 'disabled'] as $setting) {
            config(['services.anthropic.thinking' => $setting]);
            Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

            $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

            $this->assertArrayNotHasKey('thinking', $this->sentBody(), $setting);
            $this->assertSame('default', $this->sentBody()['fallbacks'], $setting);
        }
    }

    /**
     * Размышления считаются в max_tokens: короткий лимит вызывающего кода (800 у проверки
     * товара) иначе ушёл бы на размышления, и ответ пришёл бы пустым или обрезанным.
     */
    public function test_a_thinking_model_gets_room_for_thinking_above_the_answer_limit(): void
    {
        config(['services.anthropic.model' => 'claude-sonnet-5-6', 'services.anthropic.thinking_reserve' => 4000]);
        Http::fake(['*' => Http::response($this->ok([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => 'Готов.'],
        ]))]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']], [], ['max_tokens' => 800]);

        $this->assertSame(4800, $this->sentBody()['max_tokens']);
        $this->assertSame('Готов.', $response->content);
    }

    public function test_a_model_without_forced_thinking_keeps_the_callers_limit(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([['role' => 'user', 'content' => 'q']], [], ['max_tokens' => 800]);

        $this->assertSame(800, $this->sentBody()['max_tokens']);
    }

    public function test_an_overloaded_answer_is_retried_and_then_succeeds(): void
    {
        config(['services.anthropic.retries' => 2]);

        Http::fake(['*' => Http::sequence()
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'busy']], 529, ['retry-after' => '0'])
            ->push($this->ok([['type' => 'text', 'text' => 'Готов.']]))]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame('Готов.', $response->content);
        Http::assertSentCount(2);
    }

    public function test_a_failure_is_an_error_response_that_does_not_leak_the_body(): void
    {
        Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'secret-detail-123']], 400)]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame(FinishReason::Error, $response->finishReason);
        $this->assertStringNotContainsString('secret-detail-123', $response->content);
        $this->assertSame(400, $response->metadata['status']);
        Http::assertSentCount(1);
    }

    public function test_without_a_key_nothing_is_sent(): void
    {
        config(['services.anthropic.api_key' => '']);
        Http::fake();

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame(FinishReason::Error, $response->finishReason);
        Http::assertNothingSent();

        $this->expectException(LlmConnectionException::class);
        iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]));
    }

    public function test_the_stream_yields_text_and_then_one_tool_call_chunk(): void
    {
        $sse = implode("\n\n", [
            'event: message_start'."\n".'data: '.json_encode(['type' => 'message_start', 'message' => ['usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]),
            'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]),
            'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Сейчас ']]),
            'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'посчитаю.']]),
            'event: content_block_start'."\n".'data: '.json_encode(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_7', 'name' => 'run_pivot_query', 'input' => []]]),
            'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"measure":']]),
            'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '"revenue"}']]),
            'event: message_delta'."\n".'data: '.json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 30]]),
            'event: message_stop'."\n".'data: '.json_encode(['type' => 'message_stop']),
        ])."\n\n";

        Http::fake(['*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

        $chunks = iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]), false);

        $this->assertSame('Сейчас ', $chunks[0]);
        $this->assertSame('посчитаю.', $chunks[1]);

        $tools = json_decode($chunks[2], true);

        $this->assertSame('toolu_7', $tools['tool_calls'][0]['id']);
        $this->assertSame('run_pivot_query', $tools['tool_calls'][0]['function']['name']);
        $this->assertSame(['measure' => 'revenue'], $tools['tool_calls'][0]['function']['arguments']);
        $this->assertCount(3, $chunks);
    }

    public function test_an_error_event_inside_the_stream_is_an_exception(): void
    {
        $sse = 'event: error'."\n".'data: '.json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'busy']])."\n\n";

        Http::fake(['*' => Http::response($sse, 200)]);

        $this->expectException(LlmConnectionException::class);

        iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]));
    }

    public function test_a_refusal_with_partial_text_is_an_error_not_an_answer(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'Выручка составила 12']], 'refusal')
            + ['stop_details' => ['type' => 'refusal', 'category' => 'general_harms']])]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame(FinishReason::Error, $response->finishReason);
        $this->assertStringNotContainsString('12', $response->content);
    }

    public function test_a_refusal_in_the_middle_of_the_stream_is_an_exception(): void
    {
        $sse = implode("\n\n", [
            'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Выручка ']]),
            'data: '.json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal'], 'usage' => ['output_tokens' => 3]]),
        ])."\n\n";

        Http::fake(['*' => Http::response($sse, 200)]);

        $this->expectException(LlmConnectionException::class);

        iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]));
    }

    public function test_a_tool_call_cut_off_by_max_tokens_is_not_executed(): void
    {
        $sse = implode("\n\n", [
            'data: '.json_encode(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'run_pivot_query', 'input' => []]]),
            'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"store":"Мага']]),
            'data: '.json_encode(['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 4096]]),
        ])."\n\n";

        Http::fake(['*' => Http::response($sse, 200)]);

        $this->assertSame([], iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]), false));
    }

    public function test_thinking_is_not_switched_off_where_the_effort_forbids_it(): void
    {
        config(['services.anthropic.effort' => 'xhigh']);
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $body = $this->sentBody();
        $this->assertArrayNotHasKey('thinking', $body);
        $this->assertSame(['effort' => 'xhigh'], $body['output_config']);
    }

    public function test_the_refusal_fallback_is_not_sent_to_an_older_opus(): void
    {
        config(['services.anthropic.model' => 'claude-opus-4-8']);
        Http::fake(['*' => Http::response($this->ok([['type' => 'text', 'text' => 'ок']]))]);

        $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('fallbacks', $request->data())
            && $request->header('anthropic-beta') === []);
    }

    public function test_a_dropped_connection_is_retried(): void
    {
        $attempts = 0;

        Http::fake(function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new ConnectionException('cURL error 28: timed out');
            }

            return Http::response($this->ok([['type' => 'text', 'text' => 'Готов.']]));
        });

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame('Готов.', $response->content);
        $this->assertSame(2, $attempts);
    }

    public function test_the_check_command_walks_the_whole_tool_round_trip(): void
    {
        $textStream = 'event: content_block_delta'."\n".'data: '.json_encode(['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'поток']])."\n\n"
            .'event: message_stop'."\n".'data: '.json_encode(['type' => 'message_stop'])."\n\n";

        Http::fake(['*' => Http::sequence()
            ->push($this->ok([['type' => 'text', 'text' => 'Да.']]))
            ->push($this->ok([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_secret_number', 'input' => []]], 'tool_use'))
            ->push($this->ok([['type' => 'text', 'text' => 'Контрольное число — 73914.']]))
            ->push($textStream, 200, ['Content-Type' => 'text/event-stream'])]);

        $this->artisan('llm:check')
            ->expectsOutputToContain('Драйвер: anthropic, модель: claude-sonnet-5-5')
            ->expectsOutputToContain('Вызов инструмента и ответ по его результату')
            ->expectsOutputToContain('Всё в порядке.')
            ->assertSuccessful();

        // Второй круг обязан нести результат инструмента с тем же идентификатором вызова.
        Http::assertSent(function (Request $request): bool {
            $messages = $request->data()['messages'] ?? [];
            $last = end($messages);

            return $last !== false
                && $last['role'] === 'user'
                && ($last['content'][0]['type'] ?? null) === 'tool_result'
                && ($last['content'][0]['tool_use_id'] ?? null) === 'toolu_1';
        });
    }

    public function test_the_check_command_fails_when_the_key_is_missing(): void
    {
        config(['services.anthropic.api_key' => '']);

        $this->artisan('llm:check')
            ->expectsOutputToContain('ANTHROPIC_API_KEY не задан')
            ->assertFailed();
    }
}
