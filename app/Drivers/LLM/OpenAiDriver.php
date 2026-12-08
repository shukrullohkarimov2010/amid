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
 * Облачная модель OpenAI (Chat Completions) за тем же контрактом, что и Ollama и Anthropic.
 *
 * Агент говорит с моделью на языке OpenAI: роли system/user/assistant/tool, вызовы инструментов
 * в сообщении ассистента, результаты — сообщениями роли tool. Перевод почти не нужен; отличия две:
 * аргументы вызова у OpenAI — строка JSON, а не объект, и каждому вызову обязан следовать свой
 * результат, иначе запрос отвергается целиком.
 *
 * Чем это важно знать при настройке:
 *
 *  - temperature/top_p НЕ передаются: модели нового поколения принимают только значение по умолчанию
 *    и отвечают 400 на остальные. Предел длины ответа называется max_completion_tokens — max_tokens
 *    они отвергают. Оба факта проверены живым запросом к gpt-6-luna.
 *  - Глубина рассуждений задаётся reasoning_effort (none | low | medium | high).
 *  - Отказ модели (content_filter или поле refusal) — ошибка, а не ответ: вызывающий код смотрит
 *    только на FinishReason::Error, и обрывок отказа ушёл бы пользователю как готовый ответ.
 *  - Вызов инструмента, оборванный по длине, не исполняется: аргументы пришли не целиком.
 *  - Текст запросов и ответов в журнал не пишется; пишется только расход токенов.
 */
final class OpenAiDriver implements LLMDriver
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
     * Векторизация идёт через Ollama: база знаний построена на её векторах, и смена модели чата
     * не должна менять пространство, в котором лежат документы.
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

        $payload = $this->payload($messages, $tools, [], stream: true);

        try {
            $response = $this->send($payload, stream: true);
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
        /** @var array<int, array{id: string, name: string, json: string}> $toolBlocks */
        $toolBlocks = [];
        $finishReason = null;
        $refused = false;
        $usage = [];
        $served = null;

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

                $data = trim(substr($line, 5));

                if ($data === '[DONE]') {
                    break 2;
                }

                $event = json_decode($data, true);

                if (! is_array($event)) {
                    continue;
                }

                if (isset($event['error'])) {
                    Log::error('OpenAI: ошибка в потоке', [
                        'type' => $event['error']['type'] ?? null,
                        'message' => mb_substr((string) ($event['error']['message'] ?? ''), 0, 300),
                    ]);

                    throw LlmConnectionException::connectionFailed('Облачная модель прервала ответ.');
                }

                $usage = (array) ($event['usage'] ?? $usage);
                $served = isset($event['model']) ? (string) $event['model'] : $served;
                $choice = (array) ($event['choices'][0] ?? []);
                $delta = (array) ($choice['delta'] ?? []);

                if (($delta['refusal'] ?? null) !== null && $delta['refusal'] !== '') {
                    $refused = true;
                }

                if (isset($delta['content']) && $delta['content'] !== '') {
                    yield (string) $delta['content'];
                }

                foreach ((array) ($delta['tool_calls'] ?? []) as $call) {
                    $index = (int) ($call['index'] ?? 0);

                    $toolBlocks[$index] ??= [
                        'id' => (string) ($call['id'] ?? 'call_'.bin2hex(random_bytes(8))),
                        'name' => '',
                        'json' => '',
                    ];

                    if (isset($call['id']) && $call['id'] !== '') {
                        $toolBlocks[$index]['id'] = (string) $call['id'];
                    }

                    $toolBlocks[$index]['name'] .= (string) ($call['function']['name'] ?? '');
                    $toolBlocks[$index]['json'] .= (string) ($call['function']['arguments'] ?? '');
                }

                $finishReason = $choice['finish_reason'] ?? $finishReason;
            }
        }

        $this->logUsage($usage, (string) $finishReason, $served);

        // Отказ может прийти посреди ответа, после части текста: такой обрывок — не ответ.
        if ($refused || $finishReason === 'content_filter') {
            Log::warning('OpenAI: модель отклонила запрос (refusal)');

            throw LlmConnectionException::connectionFailed(self::REFUSAL_MESSAGE);
        }

        // Аргументы оборванного по длине вызова пришли не целиком: разобранный обрывок
        // превратился бы в вызов инструмента без условий.
        if ($finishReason === 'length' && $toolBlocks !== []) {
            Log::warning('OpenAI: вызов инструмента обрезан по длине и отброшен');

            return;
        }

        if ($toolBlocks !== []) {
            ksort($toolBlocks);

            yield json_encode(['tool_calls' => array_map(static function (array $block): array {
                $arguments = json_decode($block['json'] === '' ? '{}' : $block['json'], true);

                return [
                    'id' => $block['id'],
                    'function' => ['name' => $block['name'] === '' ? 'unknown' : $block['name'], 'arguments' => is_array($arguments) ? $arguments : []],
                ];
            }, array_values($toolBlocks))], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * Тело запроса.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, ToolCallDefinition>  $tools
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function payload(array $messages, array $tools, array $options, bool $stream): array
    {
        $payload = [
            'model' => $this->model,
            'max_completion_tokens' => (int) ($options['max_tokens'] ?? $this->maxTokens),
            'messages' => $this->convertMessages($messages),
        ];

        if ($tools !== []) {
            $payload['tools'] = array_map(fn (ToolCallDefinition $tool): array => [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'parameters' => $this->schemaOf($tool->inputSchema),
                ],
            ], array_values($tools));
        }

        if ($stream) {
            $payload['stream'] = true;
            $payload['stream_options'] = ['include_usage' => true];
        }

        // С вызовами инструментов эта модель в Chat Completions работает только без рассуждений
        // (иначе 400: «Function tools with reasoning_effort are not supported»). Выбор инструмента
        // здесь делает код-планировщик, модели остаётся формулировка ответа по готовым числам.
        $effort = $tools !== [] ? 'none' : (string) config('services.openai.reasoning_effort', 'low');

        if ($effort !== '') {
            $payload['reasoning_effort'] = $effort;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function schemaOf(array $schema): array
    {
        return ToolSchema::forApi($schema);
    }

    /**
     * Сообщения агента в формате OpenAI.
     *
     * Аргументы вызова превращаются в строку JSON. Результат, у которого нет вызова в истории
     * (его запланировал код, а не модель), API отвергает как tool-сообщение, поэтому он
     * передаётся обычным текстом. Вызову без результата достраивается честная заглушка.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private function convertMessages(array $messages): array
    {
        $converted = [];
        /** @var array<string, true> $pending id вызовов последнего сообщения ассистента, ждущие результата */
        $pending = [];

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';
            $content = is_string($content) ? $content : (string) json_encode($content, JSON_UNESCAPED_UNICODE);

            if ($role === 'tool') {
                $id = (string) ($message['tool_call_id'] ?? '');

                if (isset($pending[$id])) {
                    unset($pending[$id]);
                    $converted[] = ['role' => 'tool', 'tool_call_id' => $id, 'content' => $content];
                } else {
                    $converted = $this->closePending($converted, $pending);
                    $pending = [];
                    $converted[] = ['role' => 'user', 'content' => "Результат вызова инструмента:\n".$content];
                }

                continue;
            }

            $converted = $this->closePending($converted, $pending);
            $pending = [];

            if ($role === 'assistant') {
                $entry = ['role' => 'assistant', 'content' => $content];
                $calls = [];

                foreach ((array) ($message['tool_calls'] ?? []) as $call) {
                    $id = (string) ($call['id'] ?? 'call_'.bin2hex(random_bytes(8)));
                    $arguments = $call['function']['arguments'] ?? $call['arguments'] ?? [];
                    $arguments = is_string($arguments) ? (json_decode($arguments, true) ?: []) : (array) $arguments;

                    $calls[] = [
                        'id' => $id,
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($call['function']['name'] ?? $call['name'] ?? 'unknown'),
                            'arguments' => $arguments === [] ? '{}' : (string) json_encode($arguments, JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                    $pending[$id] = true;
                }

                if ($calls !== []) {
                    $entry['tool_calls'] = $calls;
                }

                if (trim($content) !== '' || $calls !== []) {
                    $converted[] = $entry;
                }

                continue;
            }

            if (trim($content) !== '') {
                $converted[] = ['role' => $role === 'system' ? 'system' : 'user', 'content' => $content];
            }
        }

        $converted = $this->closePending($converted, $pending);

        if ($converted === [] || ! in_array($converted[0]['role'], ['user', 'system'], true)) {
            array_unshift($converted, ['role' => 'user', 'content' => '(начало диалога)']);
        }

        return $converted;
    }

    /**
     * Вызовам без результата — заглушка сразу после сообщения ассистента.
     *
     * Агент обрывает цикл по лимиту вызовов, уже записав в сообщение ассистента все запрошенные
     * вызовы, а результаты — только выполненных. API отвергает такой диалог целиком.
     *
     * @param  list<array<string, mixed>>  $converted
     * @param  array<string, true>  $pending
     * @return list<array<string, mixed>>
     */
    private function closePending(array $converted, array $pending): array
    {
        foreach (array_keys($pending) as $id) {
            $converted[] = [
                'role' => 'tool',
                'tool_call_id' => (string) $id,
                'content' => 'Вызов не выполнен: достигнут предел числа вызовов.',
            ];
        }

        return $converted;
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
                $response = $request->post($this->baseUrl.'/chat/completions', $payload);
            } catch (ConnectionException $e) {
                // Обрыв соединения или тайм-аут повторяются так же, как перегрузка.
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

            // Пауза растёт с каждой попыткой, но пользователь ждёт ответа: больше пяти секунд не ждём.
            usleep(min(5000, $wait > 0 ? $wait * 1000 : 500 * (2 ** ($attempt - 1))) * 1000);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function parse(array $data): LLMResponse
    {
        $choice = (array) ($data['choices'][0] ?? []);
        $message = (array) ($choice['message'] ?? []);
        $finish = (string) ($choice['finish_reason'] ?? 'stop');
        $usage = (array) ($data['usage'] ?? []);

        $this->logUsage($usage, $finish, isset($data['model']) ? (string) $data['model'] : null);

        // Вызывающий код проверяет только FinishReason::Error: отказ с частью текста
        // иначе ушёл бы пользователю как обычный ответ.
        if ($finish === 'content_filter' || ! empty($message['refusal'])) {
            Log::warning('OpenAI: модель отклонила запрос (refusal)');

            return $this->failure(self::REFUSAL_MESSAGE, 200);
        }

        $toolCalls = [];

        foreach ((array) ($message['tool_calls'] ?? []) as $call) {
            $arguments = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);

            $toolCalls[] = new ToolCall(
                id: (string) ($call['id'] ?? 'call_'.bin2hex(random_bytes(8))),
                name: (string) ($call['function']['name'] ?? 'unknown'),
                arguments: is_array($arguments) ? $arguments : [],
            );
        }

        if ($finish === 'length' && $toolCalls !== []) {
            Log::warning('OpenAI: вызов инструмента обрезан по длине и отброшен');
            $toolCalls = [];
        }

        return new LLMResponse(
            content: (string) ($message['content'] ?? ''),
            toolCalls: $toolCalls,
            finishReason: match ($finish) {
                'stop' => FinishReason::Stop,
                'length' => FinishReason::Length,
                'tool_calls', 'function_call' => FinishReason::ToolCalls,
                default => FinishReason::Unknown,
            },
            metadata: [
                'model' => $data['model'] ?? $this->model,
                'input_tokens' => $usage['prompt_tokens'] ?? null,
                'output_tokens' => $usage['completion_tokens'] ?? null,
                'cache_read_input_tokens' => $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            ],
            model: (string) ($data['model'] ?? $this->model),
        );
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function logUsage(array $usage, string $finishReason, ?string $served = null): void
    {
        Log::info('OpenAI: расход токенов', [
            'model' => $this->model,
            // Имя, которое назвал сам OpenAI в ответе: доказательство того, какая модель отвечала.
            'served' => $served,
            'input' => $usage['prompt_tokens'] ?? null,
            'output' => $usage['completion_tokens'] ?? null,
            'cached' => $usage['prompt_tokens_details']['cached_tokens'] ?? null,
            'reasoning' => $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
            'stop' => $finishReason,
        ]);
    }

    private function logHttpFailure(Response $response): void
    {
        $body = $response->json();

        Log::error('OpenAI: запрос отклонён', [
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
