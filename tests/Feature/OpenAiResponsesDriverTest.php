<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Drivers\LLM\OllamaDriver;
use App\Drivers\LLM\OpenAiDriver;
use App\Drivers\LLM\OpenAiResponsesDriver;
use App\DTO\ToolCallDefinition;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use App\Services\Llm\LlmRouter;
use App\Services\Llm\MaskingLlmDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * gpt-6.1-sol в Chat Completions не вызывает инструменты вовсе (проверено живыми запросами), поэтому она идёт через
 * API Responses. HTTP здесь подменён: проверяется форма запроса и разбор ответа.
 */
class OpenAiResponsesDriverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.openai.api_key' => 'sk-test',
            'services.openai.model' => 'gpt-6-luna',
            'services.openai.models' => ['gpt-6-luna', 'gpt-6.1-sol'],
            'services.openai.responses_models' => ['gpt-6.1-sol'],
            'services.openai.retries' => 0,
        ]);
    }

    private function driver(): OpenAiResponsesDriver
    {
        return new OpenAiResponsesDriver(new OllamaDriver, 'gpt-6.1-sol');
    }

    /** @return array<string, mixed> */
    private function ok(array $output, string $status = 'completed'): array
    {
        return ['model' => 'gpt-6.1-sol', 'status' => $status, 'output' => $output, 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]];
    }

    private function text(string $text): array
    {
        return ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]];
    }

    public function test_the_request_goes_to_responses_without_sampling_and_without_storing(): void
    {
        Http::fake(['api.openai.com/*' => Http::response($this->ok([$this->text('Готов.')]))]);

        $response = $this->driver()->chat([['role' => 'system', 'content' => 'Правила'], ['role' => 'user', 'content' => 'Привет']], [], ['temperature' => 0.0]);

        $this->assertSame('Готов.', $response->content);
        $this->assertSame('gpt-6.1-sol', $response->model);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $body['model'] === 'gpt-6.1-sol'
                && $body['store'] === false
                && $body['reasoning'] === ['effort' => 'low']
                && isset($body['max_output_tokens'])
                && ! array_key_exists('temperature', $body)
                && ! array_key_exists('max_tokens', $body)
                && $body['input'][0] === ['role' => 'system', 'content' => 'Правила'];
        });
    }

    public function test_a_tool_call_is_parsed_and_its_result_goes_back_by_call_id(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->ok([['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_77', 'name' => 'run_pivot_query', 'arguments' => '{"measures":["revenue"]}']]))
            ->push($this->ok([$this->text('Выручка 5.')]))]);

        $tools = [new ToolCallDefinition(name: 'run_pivot_query', description: 'x', inputSchema: ['type' => 'object', 'properties' => ['filters' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['value' => []]]]]])];
        $first = $this->driver()->chat([['role' => 'user', 'content' => 'q']], $tools);

        $this->assertSame(FinishReason::ToolCalls, $first->finishReason);
        $this->assertSame('call_77', $first->toolCalls[0]->id);
        $this->assertSame(['measures' => ['revenue']], $first->toolCalls[0]->arguments);

        $second = $this->driver()->chat([
            ['role' => 'user', 'content' => 'q'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_77', 'function' => ['name' => 'run_pivot_query', 'arguments' => ['measures' => ['revenue']]]]]],
            ['role' => 'tool', 'tool_call_id' => 'call_77', 'content' => '{"success":true}'],
        ], $tools);

        $this->assertSame('Выручка 5.', $second->content);

        Http::assertSent(function (Request $request): bool {
            $input = $request->data()['input'] ?? [];
            $types = array_column($input, 'type');

            // Схема поля «любой тип» уходит объектом {}, а не [] — иначе API отвергает все инструменты.
            $schema = json_encode($request->data()['tools'][0]['parameters'] ?? []);

            return in_array('function_call_output', $types, true)
                && collect($input)->firstWhere('type', 'function_call_output')['call_id'] === 'call_77'
                && str_contains((string) $schema, '"value":{}')
                && ($request->data()['tools'][0]['strict'] ?? null) === false;
        });
    }

    public function test_a_call_without_a_result_gets_a_stub_and_an_unmatched_result_becomes_text(): void
    {
        Http::fake(['*' => Http::response($this->ok([$this->text('ок')]))]);

        $this->driver()->chat([
            ['role' => 'user', 'content' => 'q'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'function' => ['name' => 't', 'arguments' => []]]]],
            ['role' => 'user', 'content' => 'дальше'],
            ['role' => 'tool', 'tool_call_id' => 'нет_такого', 'content' => 'результат'],
        ]);

        Http::assertSent(function (Request $request): bool {
            $input = $request->data()['input'];
            $output = collect($input)->firstWhere('type', 'function_call_output');

            return $output !== null
                && $output['call_id'] === 'call_1'
                && str_contains($output['output'], 'не выполнен')
                && collect($input)->contains(fn (array $item): bool => ($item['role'] ?? '') === 'user' && str_contains((string) ($item['content'] ?? ''), 'Результат вызова инструмента'));
        });
    }

    public function test_a_refusal_is_an_error_not_an_answer(): void
    {
        Http::fake(['*' => Http::response($this->ok([['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'Не могу']]]]))]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']]);

        $this->assertSame(FinishReason::Error, $response->finishReason);
        $this->assertStringNotContainsString('Не могу', $response->content);
    }

    public function test_a_tool_call_cut_by_length_is_not_executed(): void
    {
        Http::fake(['*' => Http::response($this->ok(
            [['type' => 'function_call', 'call_id' => 'c', 'name' => 't', 'arguments' => '{"store":"Мага']],
            'incomplete',
        ) + ['incomplete_details' => ['reason' => 'max_output_tokens']])]);

        $response = $this->driver()->chat([['role' => 'user', 'content' => 'q']], [new ToolCallDefinition(name: 't', description: 'x', inputSchema: [])]);

        $this->assertSame([], $response->toolCalls);
        $this->assertSame(FinishReason::Length, $response->finishReason);
    }

    public function test_the_stream_yields_text_then_one_tool_call_chunk(): void
    {
        $sse = implode("\n\n", [
            'event: response.output_text.delta'."\n".'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => 'Сейчас ']),
            'event: response.output_text.delta'."\n".'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => 'посчитаю.']),
            'event: response.output_item.added'."\n".'data: '.json_encode(['type' => 'response.output_item.added', 'item' => ['type' => 'function_call', 'id' => 'fc_9', 'call_id' => 'call_9', 'name' => 'run_pivot_query', 'arguments' => '']]),
            'event: response.function_call_arguments.delta'."\n".'data: '.json_encode(['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_9', 'delta' => '{"measure']),
            'event: response.function_call_arguments.delta'."\n".'data: '.json_encode(['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_9', 'delta' => 's":["revenue"]}']),
            'event: response.output_item.done'."\n".'data: '.json_encode(['type' => 'response.output_item.done', 'item' => ['type' => 'function_call', 'id' => 'fc_9', 'arguments' => '{"measures":["revenue"]}']]),
            'event: response.completed'."\n".'data: '.json_encode(['type' => 'response.completed', 'response' => ['model' => 'gpt-6.1-sol', 'status' => 'completed', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]]),
        ])."\n\n";

        Http::fake(['*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

        $chunks = iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]), false);

        $this->assertSame('Сейчас ', $chunks[0]);
        $this->assertSame('посчитаю.', $chunks[1]);

        $tools = json_decode($chunks[2], true);
        $this->assertSame('call_9', $tools['tool_calls'][0]['id']);
        $this->assertSame(['measures' => ['revenue']], $tools['tool_calls'][0]['function']['arguments']);
        $this->assertCount(3, $chunks);
    }

    public function test_a_failed_stream_is_an_exception(): void
    {
        $sse = 'event: error'."\n".'data: '.json_encode(['type' => 'error', 'code' => 'server_error', 'message' => 'x'])."\n\n";
        Http::fake(['*' => Http::response($sse, 200)]);

        $this->expectException(LlmConnectionException::class);

        iterator_to_array($this->driver()->stream([['role' => 'user', 'content' => 'q']]));
    }

    public function test_each_configured_model_is_its_own_choice_with_the_right_api(): void
    {
        $router = new LlmRouter(new OllamaDriver);

        $this->assertSame(['local', 'openai', 'openai:gpt-6.1-sol'], array_column($router->choices(), 'id'));
        $this->assertSame(['qwen3.5:9b', 'gpt-6-luna', 'gpt-6.1-sol'], array_column($router->choices(), 'model'));

        $router->select('openai');
        $this->assertInstanceOf(MaskingLlmDriver::class, $router->driver());
        $this->assertInstanceOf(OpenAiDriver::class, $router->driver()->inner());
        $this->assertSame('gpt-6-luna', $router->selected()['model']);

        $router->select('openai:gpt-6.1-sol');
        $this->assertInstanceOf(OpenAiResponsesDriver::class, $router->driver()->inner());
        $this->assertSame('gpt-6.1-sol', $router->selected()['model']);
    }

    public function test_an_unconfigured_openai_model_cannot_be_selected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new LlmRouter(new OllamaDriver))->select('openai:gpt-5');
    }
}
