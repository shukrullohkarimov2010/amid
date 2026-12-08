<?php

declare(strict_types=1);

namespace App\Drivers\LLM;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpClient\Exception\ConnectException;

/**
 * Ollama LLM Driver for local inference.
 *
 * Connects to locally running Ollama instance.
 * Data never leaves the controlled perimeter (ТЗ 5.2 — S1).
 */
final class OllamaDriver implements LLMDriver
{
    private string $baseUrl;

    private string $model;

    private string $embeddingModel;

    private int $timeout;

    private int $embeddingTimeout;

    /** Окно внимания модели — см. config/services.php. */
    private int $numCtx;

    /** Предел длины ответа (num_predict в терминах Ollama). */
    private int $maxTokens;

    public function __construct()
    {
        $this->baseUrl = config('services.ollama.base_url', 'http://localhost:11434');
        $this->model = config('services.ollama.model', 'qwen3.5:9b');
        $this->embeddingModel = config('services.ollama.embedding_model', 'nomic-embed-text');
        $this->timeout = (int) config('services.ollama.timeout', 120);
        $this->embeddingTimeout = (int) config('services.ollama.embedding_timeout', 30);
        $this->numCtx = (int) config('services.ollama.num_ctx', 8192);
        $this->maxTokens = (int) config('services.ollama.max_tokens', 2048);
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => false,
            // Скрытые размышления модели выключены.
            //
            // qwen3.5 — «думающая» модель: перед ответом она пишет цепочку
            // рассуждений, которая не показывается, но расходует бюджет
            // токенов и время. При ограничении длины ответа бюджет уходил
            // на рассуждения целиком, и content приходил пустым — готовый
            // ответ пропадал, а пользователь видел «данные не найдены».
            // Рассуждения агенту не нужны: план действий задан правилами
            // и инструментами, а не размышлением модели.
            'think' => (bool) config('services.ollama.think', false),

            'options' => [
                // Temperature 0 for deterministic, factual responses.
                // Prevents hallucinated numbers in data retrieval mode.
                'temperature' => $options['temperature'] ?? 0.0,
                'top_p' => $options['top_p'] ?? 0.9,
                // Ollama ждёт num_predict; ключ max_tokens она молча
                // игнорирует — ограничение длины ответа не работало вовсе,
                // и на таблице из тридцати строк генерация упиралась
                // в таймаут, теряя уже готовый ответ целиком.
                'num_predict' => (int) ($options['max_tokens'] ?? $this->maxTokens),
                // Окно внимания — настройкой, а не числом в коде: оно
                // оплачивается видеопамятью и на другой карте другое.
                // Подробности и замер — в config/services.php.
                'num_ctx' => $this->numCtx,
                // Soft repetition penalty (1.05) — aggressive values (1.2+)
                // distort natural Russian text with repeated words.
                'repeat_penalty' => 1.05,
                // Stop tokens for qwen models to prevent trailing output.
                'stop' => ['<|im_end|>', '<|endoftext|>'],
            ],
        ];

        if (! empty($tools)) {
            $payload['tools'] = $this->formatToolsForOllama($tools);
        }

        try {
            $response = Http::timeout($this->timeout)
                ->post("{$this->baseUrl}/api/chat", $payload);

            if (! $response->successful()) {
                Log::error('Ollama API error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return new LLMResponse(
                    content: 'LLM API error: '.$response->body(),
                    finishReason: FinishReason::Error,
                    metadata: ['status' => $response->status()],
                );
            }

            $data = $response->json();

            return $this->parseResponse($data);
        } catch (\Throwable $e) {
            Log::error('Ollama connection error', [
                'error' => $e->getMessage(),
            ]);

            return new LLMResponse(
                content: 'Failed to connect to LLM: '.$e->getMessage(),
                finishReason: FinishReason::Error,
            );
        }
    }

    /**
     * Векторизовать текст.
     *
     * Неудача здесь — исключение, а не вектор из нулей, и это важнее,
     * чем кажется. Нулевой вектор ВЫГЛЯДИТ как обычный результат: он той же
     * длины, той же формы, и вызывающий код сохранял его в базу знаний
     * как ни в чём не бывало. Документ после этого не находился НИКОГДА —
     * его похожесть с любым запросом равна нулю, — а ошибки не было ни
     * в ответе, ни на экране. Потом такой документ неотличим от правильно
     * проиндексированного: чтобы найти пропажу, пришлось бы сверять
     * векторы вручную.
     *
     * Отказ, не сообщающий о себе, опаснее падения. Поэтому здесь падение.
     *
     * @throws LlmConnectionException если модель векторизации недоступна
     *                                или вернула ответ неизвестного вида
     */
    public function embed(string $text): array
    {
        try {
            $response = Http::timeout($this->embeddingTimeout)
                ->post("{$this->baseUrl}/api/embed", [
                    'model' => $this->embeddingModel,
                    'input' => $text,
                ]);
        } catch (\Throwable $e) {
            Log::error('Ollama embedding connection error', [
                'error' => $e->getMessage(),
                'model' => $this->embeddingModel,
            ]);

            throw LlmConnectionException::embeddingFailed($e->getMessage());
        }

        if (! $response->successful()) {
            Log::error('Ollama embedding error', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
                'model' => $this->embeddingModel,
            ]);

            throw LlmConnectionException::embeddingFailed(
                'модель векторизации ответила кодом '.$response->status(),
            );
        }

        $data = $response->json();

        // New API returns 'embeddings' array, extract first one
        if (isset($data['embeddings'][0]) && is_array($data['embeddings'][0])) {
            return $data['embeddings'][0];
        }

        // Fallback for old format
        if (isset($data['embedding']) && is_array($data['embedding'])) {
            return $data['embedding'];
        }

        Log::error('Ollama embedding unexpected response format', [
            'keys' => is_array($data) ? array_keys($data) : gettype($data),
            'model' => $this->embeddingModel,
        ]);

        throw LlmConnectionException::embeddingFailed('ответ модели векторизации не содержит вектора');
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'stream' => true,
            // Скрытые размышления модели выключены.
            //
            // qwen3.5 — «думающая» модель: перед ответом она пишет цепочку
            // рассуждений, которая не показывается, но расходует бюджет
            // токенов и время. При ограничении длины ответа бюджет уходил
            // на рассуждения целиком, и content приходил пустым — готовый
            // ответ пропадал, а пользователь видел «данные не найдены».
            // Рассуждения агенту не нужны: план действий задан правилами
            // и инструментами, а не размышлением модели.
            'think' => (bool) config('services.ollama.think', false),

            'options' => [
                // Temperature 0 for deterministic, factual responses.
                'temperature' => 0.0,
                // Длина ответа ограничивается и здесь.
                //
                // Раньше потоковая ветка num_predict не передавала вовсе,
                // и ограничение длины в живом чате не действовало — притом
                // что именно живой чат ходит этим путём. Предел нужен
                // не ради экономии: незавершённая генерация упирается
                // в таймаут и теряет уже написанный ответ целиком.
                'num_predict' => $this->maxTokens,
                // Окно внимания — настройкой, а не числом в коде: оно
                // оплачивается видеопамятью и на другой карте другое.
                // Подробности и замер — в config/services.php.
                'num_ctx' => $this->numCtx,
                // Soft repetition penalty (1.05) — aggressive values (1.2+)
                // distort natural Russian text with repeated words.
                'repeat_penalty' => 1.05,
                // Stop tokens for qwen models to prevent trailing output.
                'stop' => ['<|im_end|>', '<|endoftext|>'],
            ],
        ];

        if (! empty($tools)) {
            $payload['tools'] = $this->formatToolsForOllama($tools);
        }

        try {
            $response = Http::timeout($this->timeout)
                ->withOptions(['stream' => true])
                ->post("{$this->baseUrl}/api/chat", $payload);

            $body = $response->getBody();
            $buffer = '';

            while (! $body->eof()) {
                // Read chunk of data
                $chunk = $body->read(4096);
                if ($chunk === '' || $chunk === false) {
                    break;
                }

                $buffer .= $chunk;

                // Process complete lines from buffer
                while (($newlinePos = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $newlinePos);
                    $buffer = substr($buffer, $newlinePos + 1);

                    $line = trim($line);
                    if (empty($line)) {
                        continue;
                    }

                    $data = json_decode($line, true);
                    if (! is_array($data)) {
                        continue;
                    }

                    $message = $data['message'] ?? [];

                    // If there are tool calls in the response, yield them as JSON
                    if (isset($message['tool_calls']) && ! empty($message['tool_calls'])) {
                        yield json_encode(['tool_calls' => $message['tool_calls']]);

                        continue;
                    }

                    // Yield text content token by token
                    if (isset($message['content']) && $message['content'] !== '') {
                        yield $message['content'];
                    }

                    // Счётчики приходят в последнем куске потока — и только
                    // по ним видно, что запрос не поместился в окно и был
                    // обрезан молча. Живой чат ходит именно этим путём,
                    // так что проверка нужна здесь не меньше, чем в chat().
                    if (($data['done'] ?? false) === true) {
                        $this->warnIfPromptDidNotFit((int) ($data['prompt_eval_count'] ?? 0));
                    }
                }
            }
        } catch (ConnectException $e) {
            Log::error('Ollama connection failed during stream', [
                'error' => $e->getMessage(),
            ]);

            yield "event: error\ndata: ".json_encode([
                'code' => 'llm_unavailable',
                'message' => 'Не удалось подключиться к языковой модели.',
            ])."\n\n";
        } catch (\Throwable $e) {
            Log::error('Ollama stream error', [
                'error' => $e->getMessage(),
            ]);

            yield "event: error\ndata: ".json_encode([
                'code' => 'llm_error',
                'message' => 'Ошибка стриминга языковой модели.',
            ])."\n\n";
        }
    }

    /**
     * Parse Ollama API response into a standardized LLMResponse.
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * Сообщить, если запрос не поместился в окно внимания.
     *
     * Ollama обрезает такой запрос МОЛЧА: ни ошибки, ни признака в ответе —
     * только счётчик prompt_eval_count, упёршийся в размер окна. Проверено
     * прямым опытом: при окне 1024 послано 18 400 символов, счётчик показал
     * 1026, а системная инструкция из начала запроса просто исчезла —
     * модель уверенно ответила, что её там не было.
     *
     * Для этого агента цена такой пропажи особенная. Первыми из запроса
     * выпадают именно системные подсказки: правила режима чтения, требование
     * отвечать по-русски и запрет называть числа, которых нет в данных.
     * Модель продолжает отвечать, и ответ выглядит обычным.
     *
     * Поэтому здесь не молчаливое усечение, а запись в журнал — починить
     * это можно только зная, что оно происходит.
     *
     * Чего эта проверка НЕ обещает. Единственный доступный признак —
     * prompt_eval_count, и он считает лишь те токены, которые модель
     * прочитала сейчас: при попадании в кэш запроса число выходит меньше
     * настоящей длины. Значит, сработавшая проверка — верный признак беды,
     * а молчащая — не доказательство её отсутствия. Замер живого чата
     * (7 041 токен из 8 192) держится внутри окна, и в норме эта запись
     * не появляется вовсе; она нужна на случай, когда окно уменьшат
     * или бюджет выдачи инструментов увеличат.
     */
    private function warnIfPromptDidNotFit(int $promptTokens): void
    {
        if ($promptTokens <= 0 || $this->numCtx <= 0) {
            return;
        }

        if ($promptTokens >= $this->numCtx) {
            Log::error('Запрос не поместился в окно внимания модели и был обрезан', [
                'prompt_tokens' => $promptTokens,
                'num_ctx' => $this->numCtx,
                'model' => $this->model,
                'hint' => 'Обрезается начало запроса — это системные подсказки. '
                    .'Увеличьте OLLAMA_NUM_CTX или сократите выдачу инструментов.',
            ]);

            return;
        }

        // Девять десятых окна — это ещё не потеря, но уже граница:
        // следующий вопрос с перечнем подлиннее за неё выйдет.
        if ($promptTokens >= (int) ($this->numCtx * 0.9)) {
            Log::warning('Запрос подошёл к пределу окна внимания модели', [
                'prompt_tokens' => $promptTokens,
                'num_ctx' => $this->numCtx,
                'model' => $this->model,
            ]);
        }
    }

    private function parseResponse(array $data): LLMResponse
    {
        $message = $data['message'] ?? [];
        $content = $message['content'] ?? '';
        $toolCalls = [];

        $this->warnIfPromptDidNotFit((int) ($data['prompt_eval_count'] ?? 0));

        // Parse tool calls from Ollama response
        if (isset($message['tool_calls'])) {
            foreach ($message['tool_calls'] as $call) {
                $rawArguments = $call['function']['arguments'] ?? $call['arguments'] ?? [];

                // Ollama returns arguments as a JSON string; decode to array
                if (is_string($rawArguments)) {
                    $parsed = json_decode($rawArguments, true);
                    $rawArguments = is_array($parsed) ? $parsed : [];
                }

                $toolCalls[] = new ToolCall(
                    id: $call['id'] ?? uniqid('tool_', true),
                    name: $call['function']['name'] ?? $call['name'] ?? 'unknown',
                    arguments: $rawArguments,
                );
            }
        }

        $finishReason = match ($data['done_reason'] ?? 'stop') {
            'stop' => FinishReason::Stop,
            'length' => FinishReason::Length,
            'tool_calls' => FinishReason::ToolCalls,
            default => FinishReason::Unknown,
        };

        return new LLMResponse(
            content: $content,
            toolCalls: $toolCalls,
            finishReason: $finishReason,
            metadata: [
                'model' => $data['model'] ?? $this->model,
                'total_duration' => $data['total_duration'] ?? null,
                'load_duration' => $data['load_duration'] ?? null,
                'prompt_eval_count' => $data['prompt_eval_count'] ?? null,
                'eval_count' => $data['eval_count'] ?? null,
            ],
            model: $data['model'] ?? $this->model,
        );
    }

    /**
     * Format tool definitions for Ollama's tool calling format.
     *
     * @param  array<int, ToolCallDefinition>  $tools
     * @return array<int, array<string, mixed>>
     */
    private function formatToolsForOllama(array $tools): array
    {
        $formatted = [];

        foreach ($tools as $tool) {
            $formatted[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name,
                    'description' => $tool->description,
                    'parameters' => $tool->inputSchema,
                ],
            ];
        }

        return $formatted;
    }
}
