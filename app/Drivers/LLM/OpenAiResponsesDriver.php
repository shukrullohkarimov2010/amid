<?php

declare(strict_types=1);

namespace App\Drivers\LLM;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Модели OpenAI через API Responses (/v1/responses) — за тем же контрактом, что и остальные драйверы.
 *
 * Зачем отдельный драйвер: gpt-6.1-sol в Chat Completions не умеет вызывать инструменты вовсе — с рассуждением нельзя
 * («Function tools with reasoning_effort are not supported»), а режим без рассуждений она не поддерживает
 * («reasoning_effort does not support 'none'»). Через Responses те же инструменты работают с рассуждением. Оба факта
 * проверены живыми запросами к модели.
 *
 * Чем это отличается от Chat Completions:
 *  - вход — список элементов: сообщения, вызовы инструментов (function_call) и их результаты (function_call_output),
 *    а не сообщения с вложенными вызовами;
 *  - вызов несёт call_id: результат обязан сослаться на него, иначе запрос отвергается;
 *  - предел длины называется max_output_tokens, глубина рассуждений — reasoning.effort, temperature не передаётся;
 *  - store=false: провайдер не хранит ни запрос, ни ответ — данные магазина не остаются у него сверх обработки.
 *
 * Как и в других драйверах: отказ модели — ошибка, а не ответ; вызов, оборванный по длине, не исполняется;
 * текст запросов и ответов в журнал не пишется, пишется расход токенов и имя модели, названное самим OpenAI.
 */
final class OpenAiResponsesDriver implements LLMDriver
{
    private const REFUSAL_MESSAGE = 'Облачная модель отказалась отвечать на этот вопрос.';

    /** Статусы, после которых запрос имеет смысл повторить. */
    private const RETRYABLE_STATUSES = [408, 409, 429, 500, 502, 503, 504];

    private string $apiKey;

    private string $baseUrl;

    private string $model;

    private int $maxTokens;

    private int $timeout;

    private int $retries;

    public function __construct(private readonly OllamaDriver $embeddings, ?string $model = null)
    {
        $this->apiKey = (string) config('services.openai.api_key', '');
        $this->baseUrl = rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/');
        $this->model = $model ?? (string) config('services.openai.model', 'gpt-6-luna');
        $this->maxTokens = (int) config('services.openai.max_tokens', 4096);
        $this->timeout = (int) config('services.openai.timeout', 120);
        $this->retries = max(0, (int) config('services.openai.retries', 2));
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        if ($this->apiKey === '') {
            Log::error('OPENAI_API_KEY не задан: облачная модель недоступна');

            return $this->failure('Ключ облачной модели не задан.', 0);
        }

        $payload = $this->payload($messages, $tools, $options, stream: false);

        try {
            $response = $this->send($payload);
        } catch (\Throwable $e) {
            Log::error('OpenAI: соединение не удалось', ['error' => $e->getMessage()]);

            return $this->failure('Не удалось подключиться к облачной модели.', 0);
        }

        if (! $response->successful()) {
            $this->logHttpFailure($response);

            return $this->failure('Облачная модель вернула ошибку.', $response->status());
        }

        return $this->parse((array) $response->json());
    }

    /**
     * Векторизация идёт на локальной модели: база знаний построена на её векторах.
     */
    public function embed(string $text): array
    {
        return $this->embeddings->embed($text);
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        if ($this->apiKey === '') {
            Log::error('OPENAI_API_KEY не задан: облачная модель недоступна');

            throw LlmConnectionException::connectionFailed('Ключ облачной модели не задан.');
        }

        try {
            $response = $this->send($this->payload($messages, $tools, [], stream: true), stream: true);
        } catch (\Throwable $e) {
            Log::error('OpenAI: соединение не удалось', ['error' => $e->getMessage()]);

            throw LlmConnectionException::connectionFailed();
        }

        if (! $response->successful()) {
            $this->logHttpFailure($response);

            throw LlmConnectionException::connectionFailed('Облачная модель вернула ошибку '.$response->status().'.');
        }

        $body = $response->getBody();
        $buffer = '';
        /** @var array<string, array{call_id: string, name: string, json: string}> $calls item_id => вызов */
        $calls = [];
        $usage = [];
        $served = null;
        $status = 'completed';
        $incompleteReason = null;
        $refused = false;

        while (! $body->eof()) {
            $chunk = $body->read(4096);

            if ($chunk === '' || $chunk === false) {
                break;
            }

            $buffer .= $chunk;

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                if (! str_starts_with($line, 'data:')) {
                    continue;
                }

                $event = json_decode(trim(substr($line, 5)), true);

                if (! is_array($event)) {
                    continue;
                }

                switch ($event['type'] ?? '') {
                    case 'response.output_text.delta':
                        if (($event['delta'] ?? '') !== '') {
                            yield (string) $event['delta'];
                        }

                        break;

                    case 'response.refusal.delta':
                    case 'response.refusal.done':
                        $refused = true;

                        break;

                    case 'response.output_item.added':
                        $item = (array) ($event['item'] ?? []);

                        if (($item['type'] ?? '') === 'function_call') {
                            $calls[(string) ($item['id'] ?? '')] = [
                                'call_id' => (string) ($item['call_id'] ?? 'call_'.bin2hex(random_bytes(8))),
                                'name' => (string) ($item['name'] ?? 'unknown'),
                                'json' => (string) ($item['arguments'] ?? ''),
                            ];
                        }

                        break;

                    case 'response.function_call_arguments.delta':
                        $id = (string) ($event['item_id'] ?? '');

                        if (isset($calls[$id])) {
                            $calls[$id]['json'] .= (string) ($event['delta'] ?? '');
                        }

                        break;

                    case 'response.output_item.done':
                        $item = (array) ($event['item'] ?? []);
                        $id = (string) ($item['id'] ?? '');

                        // Законченные аргументы надёжнее накопленных кусков.
                        if (($item['type'] ?? '') === 'function_call' && isset($calls[$id]) && isset($item['arguments'])) {
                            $calls[$id]['json'] = (string) $item['arguments'];
                        }

                        break;

                    case 'response.completed':
                    case 'response.incomplete':
                    case 'response.failed':
                        $response = (array) ($event['response'] ?? []);
                        $usage = (array) ($response['usage'] ?? $usage);
                        $served = isset($response['model']) ? (string) $response['model'] : $served;
                        $status = (string) ($response['status'] ?? ($event['type'] === 'response.failed' ? 'failed' : 'completed'));
                        $incompleteReason = $response['incomplete_details']['reason'] ?? null;

                        break;

                    case 'error':
                        Log::error('OpenAI: ошибка в потоке', [
                            'code' => $event['code'] ?? null,
                            'message' => mb_substr((string) ($event['message'] ?? ''), 0, 300),
                        ]);

                        throw LlmConnectionException::connectionFailed('Облачная модель прервала ответ.');
                }
            }
        }

        $this->logUsage($usage, $status, $served);

        if ($status === 'failed') {
            throw LlmConnectionException::connectionFailed('Облачная модель прервала ответ.');
        }

        // Отказ может прийти посреди ответа, после части текста: такой обрывок — не ответ.
        if ($refused || $incompleteReason === 'content_filter') {
            Log::warning('OpenAI: модель отклонила запрос (refusal)');

            throw LlmConnectionException::connectionFailed(self::REFUSAL_MESSAGE);
        }

        // Аргументы оборванного по длине вызова пришли не целиком: такой вызов не исполняется.
        if ($status === 'incomplete' && $calls !== []) {
            Log::warning('OpenAI: вызов инструмента обрезан по длине и отброшен');

            return;
        }

        if ($calls !== []) {
            yield json_encode(['tool_calls' => array_map(static function (array $call): array {
                $arguments = json_decode($call['json'] === '' ? '{}' : $call['json'], true);

                return [
                    'id' => $call['call_id'],
                    'function' => ['name' => $call['name'], 'arguments' => is_array($arguments) ? $arguments : []],
                ];
            }, array_values($calls))], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, ToolCallDefinition>  $tools
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function payload(array $messages, array $tools, array $options, bool $stream): array
    {
        $payload = [
            'model' => $this->model,
            'input' => $this->convertMessages($messages),
            'max_output_tokens' => (int) ($options['max_tokens'] ?? $this->maxTokens),
            'store' => false,
            'reasoning' => ['effort' => (string) config('services.openai.responses_reasoning_effort', 'low')],
        ];

        if ($tools !== []) {
            $payload['tools'] = array_map(fn (ToolCallDefinition $tool): array => [
                'type' => 'function',
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters' => ToolSchema::forApi($tool->inputSchema),
                // Схемы инструментов не строгие: строгий режим требовал бы все свойства обязательными.
                'strict' => false,
            ], array_values($tools));
        }

        if ($stream) {
            $payload['stream'] = true;
        }

        return $payload;
    }

    /**
     * Сообщения агента — элементами входа Responses.
     *
     * Вызов без результата получает честную заглушку (API отвергает такой вход целиком), результат без вызова
     * в истории передаётся обычным текстом: как function_call_output он был бы отвергнут.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private function convertMessages(array $messages): array
    {
        $items = [];
        /** @var array<string, true> $pending */
        $pending = [];

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';
            $content = is_string($content) ? $content : (string) json_encode($content, JSON_UNESCAPED_UNICODE);

            if ($role === 'tool') {
                $id = (string) ($message['tool_call_id'] ?? '');

                if (isset($pending[$id])) {
                    unset($pending[$id]);
                    $items[] = ['type' => 'function_call_output', 'call_id' => $id, 'output' => $content];
                } else {
                    $items = $this->closePending($items, $pending);
                    $pending = [];
                    $items[] = ['role' => 'user', 'content' => "Результат вызова инструмента:\n".$content];
                }

                continue;
            }

            $items = $this->closePending($items, $pending);
            $pending = [];

            if ($role === 'assistant') {
                if (trim($content) !== '') {
                    $items[] = ['role' => 'assistant', 'content' => $content];
                }

                foreach ((array) ($message['tool_calls'] ?? []) as $call) {
                    $id = (string) ($call['id'] ?? 'call_'.bin2hex(random_bytes(8)));
                    $arguments = $call['function']['arguments'] ?? $call['arguments'] ?? [];
                    $arguments = is_string($arguments) ? (json_decode($arguments, true) ?: []) : (array) $arguments;

                    $items[] = [
                        'type' => 'function_call',
                        'call_id' => $id,
                        'name' => (string) ($call['function']['name'] ?? $call['name'] ?? 'unknown'),
                        'arguments' => $arguments === [] ? '{}' : (string) json_encode($arguments, JSON_UNESCAPED_UNICODE),
                    ];
                    $pending[$id] = true;
                }

                continue;
            }

            if (trim($content) !== '') {
                $items[] = ['role' => $role === 'system' ? 'system' : 'user', 'content' => $content];
            }
        }

        $items = $this->closePending($items, $pending);

        if ($items === [] || ! in_array($items[0]['role'] ?? null, ['user', 'system'], true)) {
            array_unshift($items, ['role' => 'user', 'content' => '(начало диалога)']);
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, true>  $pending
     * @return list<array<string, mixed>>
     */
    private function closePending(array $items, array $pending): array
    {
        foreach (array_keys($pending) as $id) {
            $items[] = [
                'type' => 'function_call_output',
                'call_id' => (string) $id,
                'output' => 'Вызов не выполнен: достигнут предел числа вызовов.',
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload, bool $stream = false): Response
    {
        $attempt = 0;

        while (true) {
            /** @var PendingRequest $request */
            $request = Http::withToken($this->apiKey)->acceptJson()->timeout($this->timeout);

            if ($stream) {
                $request = $request->withOptions(['stream' => true]);
            }

            try {
                $response = $request->post($this->baseUrl.'/responses', $payload);
            } catch (ConnectionException $e) {
                if ($attempt >= $this->retries) {
                    throw $e;
                }

                $attempt++;
                usleep(min(5000, 500 * (2 ** ($attempt - 1))) * 1000);

                continue;
            }

            if ($response->successful()
                || ! in_array($response->status(), self::RETRYABLE_STATUSES, true)
                || $attempt >= $this->retries) {
                return $response;
            }

            $attempt++;
            $wait = (int) $response->header('retry-after');

            usleep(min(5000, $wait > 0 ? $wait * 1000 : 500 * (2 ** ($attempt - 1))) * 1000);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function parse(array $data): LLMResponse
    {
        $status = (string) ($data['status'] ?? 'completed');
        $usage = (array) ($data['usage'] ?? []);
        $served = isset($data['model']) ? (string) $data['model'] : null;

        $this->logUsage($usage, $status, $served);

        $text = '';
        $toolCalls = [];
        $refused = false;

        foreach ((array) ($data['output'] ?? []) as $item) {
            $type = $item['type'] ?? '';

            if ($type === 'message') {
                foreach ((array) ($item['content'] ?? []) as $part) {
                    if (($part['type'] ?? '') === 'output_text') {
                        $text .= (string) ($part['text'] ?? '');
                    } elseif (($part['type'] ?? '') === 'refusal') {
                        $refused = true;
                    }
                }
            } elseif ($type === 'function_call') {
                $arguments = json_decode((string) ($item['arguments'] ?? '{}'), true);

                $toolCalls[] = new ToolCall(
                    id: (string) ($item['call_id'] ?? 'call_'.bin2hex(random_bytes(8))),
                    name: (string) ($item['name'] ?? 'unknown'),
                    arguments: is_array($arguments) ? $arguments : [],
                );
            }
        }

        $reason = $data['incomplete_details']['reason'] ?? null;

        // Вызывающий код проверяет только FinishReason::Error: отказ с частью текста иначе ушёл бы как обычный ответ.
        if ($refused || $reason === 'content_filter' || $status === 'failed') {
            Log::warning('OpenAI: модель отклонила запрос или ответ не получен', ['status' => $status]);

            return $this->failure($status === 'failed' ? 'Облачная модель вернула ошибку.' : self::REFUSAL_MESSAGE, 200);
        }

        if ($status === 'incomplete' && $toolCalls !== []) {
            Log::warning('OpenAI: вызов инструмента обрезан по длине и отброшен');
            $toolCalls = [];
        }

        return new LLMResponse(
            content: $text,
            toolCalls: $toolCalls,
            finishReason: match (true) {
                $status === 'incomplete' => FinishReason::Length,
                $toolCalls !== [] => FinishReason::ToolCalls,
                default => FinishReason::Stop,
            },
            metadata: [
                'model' => $served ?? $this->model,
                'input_tokens' => $usage['input_tokens'] ?? null,
                'output_tokens' => $usage['output_tokens'] ?? null,
                'cache_read_input_tokens' => $usage['input_tokens_details']['cached_tokens'] ?? null,
            ],
            model: $served ?? $this->model,
        );
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function logUsage(array $usage, string $status, ?string $served): void
    {
        Log::info('OpenAI: расход токенов', [
            'model' => $this->model,
            // Имя, которое назвал сам OpenAI в ответе: доказательство того, какая модель отвечала.
            'served' => $served,
            'api' => 'responses',
            'input' => $usage['input_tokens'] ?? null,
            'output' => $usage['output_tokens'] ?? null,
            'cached' => $usage['input_tokens_details']['cached_tokens'] ?? null,
            'reasoning' => $usage['output_tokens_details']['reasoning_tokens'] ?? null,
            'stop' => $status,
        ]);
    }

    private function logHttpFailure(Response $response): void
    {
        $body = $response->json();

        Log::error('OpenAI: запрос отклонён', [
            'api' => 'responses',
            'status' => $response->status(),
            'type' => $body['error']['type'] ?? null,
            'code' => $body['error']['code'] ?? null,
            'message' => mb_substr((string) ($body['error']['message'] ?? $response->body()), 0, 400),
            'request_id' => $response->header('x-request-id'),
        ]);
    }

    private function failure(string $message, int $status): LLMResponse
    {
        return new LLMResponse(
            content: $message,
            finishReason: FinishReason::Error,
            metadata: ['status' => $status],
        );
    }
}
