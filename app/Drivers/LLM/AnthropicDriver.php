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
 * Облачная модель Claude (Anthropic Messages API) за тем же контрактом, что и Ollama.
 *
 * Агент говорит с моделью на языке Ollama/OpenAI: роли system/user/assistant/tool,
 * вызовы инструментов в сообщении ассистента, результаты — сообщениями роли tool.
 * Здесь это переводится в формат Anthropic и обратно, так что AgentService ничего
 * не знает о смене модели.
 *
 * Чем облачный драйвер отличается от локального и почему это сделано так:
 *
 *  - Все system-сообщения сводятся в один верхний блок system. Агент подкладывает их
 *    по ходу диалога (подсказка о намерении, языковая директива), а API допускает
 *    system внутри messages лишь в определённых позициях.
 *  - temperature/top_p НЕ передаются: модели нового поколения отвергают нестандартные
 *    значения ошибкой 400. Детерминированность здесь держится на коде вокруг модели
 *    (инструменты считают, рубежи проверяют), а не на нулевой температуре.
 *  - Размышления выключаются там, где модель это позволяет (см. config/services.php).
 *    История диалога хранится без блоков размышлений; у моделей, думающих всегда
 *    (Sonnet 5.6), блоки из ответа пропускаются и обратно не отправляются.
 *  - Ответ с вызовом инструмента, на который не пришёл результат (агент обрывает цикл по
 *    лимиту вызовов), достраивается заглушкой: API отвергает tool_use без tool_result.
 *  - Сбой в потоке — исключение LlmConnectionException, а не строка «event: error» в тексте
 *    ответа, как у локального драйвера: контроллер превращает его в понятное сообщение.
 *  - Текст запросов и ответов в журнал не пишется; пишется только расход токенов.
 */
final class AnthropicDriver implements LLMDriver
{
    private const API_VERSION = '2023-06-01';

    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private const REFUSAL_MESSAGE = 'Облачная модель отказалась отвечать на этот вопрос.';

    /** Уровни усилия, при которых размышления выключить нельзя: `between_tools` и `disabled` дают 400. */
    private const THINKING_ONLY_EFFORTS = ['xhigh', 'max'];

    /** Модели, у которых размышления выключить нельзя ни при каком усилии (шаблон по названию). */
    private const ALWAYS_THINKING_MODELS = '/claude-(sonnet-5-6|opus-5-[56]|fable-5|mythos-5)/';

    /** Наибольший max_tokens, который принимают модели Claude. */
    private const MAX_OUTPUT_TOKENS = 128000;

    /** Статусы, после которых запрос имеет смысл повторить. */
    private const RETRYABLE_STATUSES = [408, 409, 429, 500, 502, 503, 504, 529];

    private string $apiKey;

    private string $baseUrl;

    private string $model;

    private int $maxTokens;

    private int $timeout;

    private int $retries;

    public function __construct(private readonly OllamaDriver $embeddings, ?string $model = null)
    {
        $this->apiKey = (string) config('services.anthropic.api_key', '');
        $this->baseUrl = rtrim((string) config('services.anthropic.base_url', 'https://api.anthropic.com'), '/');
        $this->model = $model ?? (string) config('services.anthropic.model', 'claude-sonnet-5-6');
        $this->maxTokens = (int) config('services.anthropic.max_tokens', 4096);
        $this->timeout = (int) config('services.anthropic.timeout', 120);
        $this->retries = max(0, (int) config('services.anthropic.retries', 2));
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        if ($this->apiKey === '') {
            Log::error('ANTHROPIC_API_KEY не задан: облачная модель недоступна');

            return $this->failure('Ключ облачной модели не задан.', 0);
        }

        $payload = $this->payload($messages, $tools, $options, stream: false);

        try {
            $response = $this->send($payload, stream: false);
        } catch (\Throwable $e) {
            Log::error('Anthropic: соединение не удалось', ['error' => $e->getMessage()]);

            return $this->failure('Не удалось подключиться к облачной модели.', 0);
        }

        if (! $response->successful()) {
            $this->logHttpFailure($response);

            return $this->failure('Облачная модель вернула ошибку.', $response->status());
        }

        return $this->parse((array) $response->json());
    }

    /**
     * Векторизация идёт через Ollama: у облачного API своих эмбеддингов нет.
     */
    public function embed(string $text): array
    {
        return $this->embeddings->embed($text);
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        if ($this->apiKey === '') {
            Log::error('ANTHROPIC_API_KEY не задан: облачная модель недоступна');

            throw LlmConnectionException::connectionFailed('Ключ облачной модели не задан.');
        }

        $payload = $this->payload($messages, $tools, [], stream: true);

        try {
            $response = $this->send($payload, stream: true);
        } catch (\Throwable $e) {
            Log::error('Anthropic: соединение не удалось', ['error' => $e->getMessage()]);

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
        $stopReason = null;
        $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0];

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
                    case 'message_start':
                        $usage = array_merge($usage, array_intersect_key((array) ($event['message']['usage'] ?? []), $usage));

                        break;

                    case 'content_block_start':
                        $block = (array) ($event['content_block'] ?? []);

                        if (($block['type'] ?? '') === 'tool_use') {
                            $toolBlocks[(int) ($event['index'] ?? 0)] = [
                                'id' => (string) ($block['id'] ?? 'toolu_'.bin2hex(random_bytes(8))),
                                'name' => (string) ($block['name'] ?? 'unknown'),
                                'json' => '',
                            ];
                        }

                        break;

                    case 'content_block_delta':
                        $delta = (array) ($event['delta'] ?? []);
                        $index = (int) ($event['index'] ?? 0);

                        if (($delta['type'] ?? '') === 'text_delta' && ($delta['text'] ?? '') !== '') {
                            yield (string) $delta['text'];
                        } elseif (($delta['type'] ?? '') === 'input_json_delta' && isset($toolBlocks[$index])) {
                            $toolBlocks[$index]['json'] .= (string) ($delta['partial_json'] ?? '');
                        }

                        break;

                    case 'message_delta':
                        $stopReason = $event['delta']['stop_reason'] ?? $stopReason;
                        $usage['output_tokens'] = (int) ($event['usage']['output_tokens'] ?? $usage['output_tokens']);

                        break;

                    case 'error':
                        Log::error('Anthropic: ошибка в потоке', [
                            'type' => $event['error']['type'] ?? null,
                            'message' => mb_substr((string) ($event['error']['message'] ?? ''), 0, 300),
                        ]);

                        throw LlmConnectionException::connectionFailed('Облачная модель прервала ответ.');
                }
            }
        }

        $this->logUsage($usage, (string) $stopReason);

        // Отказ может прийти посреди ответа, после части текста: такой обрывок — не ответ.
        // Вызывающий код смотрит только на ошибки, поэтому отказ становится исключением.
        if ($stopReason === 'refusal') {
            Log::warning('Anthropic: модель отклонила запрос (refusal)');

            throw LlmConnectionException::connectionFailed(self::REFUSAL_MESSAGE);
        }

        // Ответ обрезан по max_tokens: аргументы вызова пришли не целиком, и разобранный
        // обрывок превратился бы в вызов инструмента без условий. Такой вызов не исполняется.
        if ($stopReason === 'max_tokens' && $toolBlocks !== []) {
            Log::warning('Anthropic: вызов инструмента обрезан по max_tokens и отброшен');

            return;
        }

        if ($toolBlocks !== []) {
            ksort($toolBlocks);

            yield json_encode(['tool_calls' => array_map(static function (array $block): array {
                $arguments = json_decode($block['json'] === '' ? '{}' : $block['json'], true);

                return [
                    'id' => $block['id'],
                    'function' => ['name' => $block['name'], 'arguments' => is_array($arguments) ? $arguments : []],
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
        [$system, $converted] = $this->convertMessages($messages);

        $payload = [
            'model' => $this->model,
            'max_tokens' => $this->outputLimit((int) ($options['max_tokens'] ?? $this->maxTokens)),
            'messages' => $converted,
            // Кэш растёт по ходу цикла «вызов → результат → вызов»: каждый круг
            // отправляет прежнюю историю заново, а прочитанное из кэша стоит в десять раз дешевле.
            'cache_control' => ['type' => 'ephemeral'],
        ];

        if ($system !== []) {
            // Правила и список категорий у разных вопросов общие: отдельная отметка даёт читать их из кэша и в следующем
            // вопросе, а не только внутри этого.
            $system[0]['cache_control'] = ['type' => 'ephemeral'];
            $payload['system'] = $system;
        }

        if ($tools !== []) {
            $payload['tools'] = array_map(fn (ToolCallDefinition $tool): array => [
                'name' => $tool->name,
                'description' => $tool->description,
                'input_schema' => $this->schemaOf($tool->inputSchema),
            ], array_values($tools));
        }

        if ($stream) {
            $payload['stream'] = true;
        }

        $thinking = $this->thinking();

        if ($thinking !== null) {
            $payload['thinking'] = $thinking;
        }

        $effort = (string) config('services.anthropic.effort', 'low');

        if ($effort !== '') {
            $payload['output_config'] = ['effort' => $effort];
        }

        if ($this->refusalFallbackEnabled()) {
            $payload['fallbacks'] = 'default';
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function thinking(): ?array
    {
        $setting = (string) config('services.anthropic.thinking', 'auto');

        if ($setting === 'auto') {
            $setting = match (true) {
                str_contains($this->model, 'sonnet-5-5') => 'between_tools',
                str_contains($this->model, 'haiku-5-5') => 'disabled',
                default => 'omit',
            };
        }

        // При усилии xhigh/max, а у части моделей всегда, размышления выключить нельзя:
        // такой запрос API отвергает целиком.
        if (in_array($setting, ['disabled', 'between_tools'], true)
            && ($this->alwaysThinks()
                || in_array((string) config('services.anthropic.effort', 'low'), self::THINKING_ONLY_EFFORTS, true))) {
            return null;
        }

        return in_array($setting, ['disabled', 'between_tools', 'adaptive'], true) ? ['type' => $setting] : null;
    }

    private function alwaysThinks(): bool
    {
        return preg_match(self::ALWAYS_THINKING_MODELS, $this->model) === 1;
    }

    /**
     * Размышления считаются в max_tokens. Вызывающий код задаёт длину самого ответа, поэтому
     * модели, которая думает всегда, сверху добавляется запас; неизрасходованный не оплачивается.
     */
    private function outputLimit(int $answerTokens): int
    {
        if (! $this->alwaysThinks()) {
            return $answerTokens;
        }

        return min(self::MAX_OUTPUT_TOKENS, $answerTokens + max(0, (int) config('services.anthropic.thinking_reserve', 4000)));
    }

    private function refusalFallbackEnabled(): bool
    {
        $setting = config('services.anthropic.refusal_fallback', 'auto');

        // Форму `fallbacks: "default"` принимают только эти модели; старые Opus 4.x отвергли бы запрос.
        if ($setting === 'auto') {
            return preg_match('/claude-(sonnet-5-[56]|opus-5|fable-5)/', $this->model) === 1;
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL);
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
     * Перевод сообщений из формата Ollama/OpenAI в формат Anthropic.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function convertMessages(array $messages): array
    {
        $system = [];
        $converted = [];
        /** @var array<string, true> $pending id вызовов последнего сообщения ассистента, ждущие результата */
        $pending = [];

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');
            $content = $message['content'] ?? '';
            $content = is_string($content) ? $content : (string) json_encode($content, JSON_UNESCAPED_UNICODE);

            if ($role === 'system') {
                if (trim($content) !== '') {
                    $system[] = ['type' => 'text', 'text' => $content];
                }

                continue;
            }

            if ($role === 'tool') {
                $id = (string) ($message['tool_call_id'] ?? '');

                if (isset($pending[$id]) && $this->canTakeToolResult($converted)) {
                    unset($pending[$id]);
                    $this->append($converted, 'user', [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $content]]);
                } else {
                    // Результат вызова, которого в истории нет (его запланировал код, а не модель):
                    // как tool_result он был бы отвергнут, поэтому передаётся обычным текстом.
                    $this->append($converted, 'user', [['type' => 'text', 'text' => "Результат вызова инструмента:\n".$content]]);
                }

                continue;
            }

            if ($role === 'assistant') {
                $blocks = [];

                if (trim($content) !== '') {
                    $blocks[] = ['type' => 'text', 'text' => $content];
                }

                $pending = [];

                foreach ((array) ($message['tool_calls'] ?? []) as $call) {
                    $id = (string) ($call['id'] ?? 'toolu_'.bin2hex(random_bytes(8)));
                    $arguments = $call['function']['arguments'] ?? $call['arguments'] ?? [];
                    $arguments = is_string($arguments) ? (json_decode($arguments, true) ?: []) : (array) $arguments;

                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => $id,
                        'name' => (string) ($call['function']['name'] ?? $call['name'] ?? 'unknown'),
                        'input' => $arguments === [] ? new \stdClass : $arguments,
                    ];
                    $pending[$id] = true;
                }

                if ($blocks !== []) {
                    $this->append($converted, 'assistant', $blocks);
                }

                continue;
            }

            $pending = [];

            if (trim($content) !== '') {
                $this->append($converted, 'user', [['type' => 'text', 'text' => $content]]);
            }
        }

        $converted = $this->completeToolResults($converted);

        // Диалог начинается репликой пользователя и ею же кончается: ответ ассистента
        // последним сообщением был бы предзаполнением, которое новые модели отвергают.
        if ($converted === [] || $converted[0]['role'] !== 'user') {
            array_unshift($converted, ['role' => 'user', 'content' => [['type' => 'text', 'text' => '(начало диалога)']]]);
        }

        if (end($converted)['role'] !== 'user') {
            $converted[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Продолжай.']]];
        }

        return [$system, $converted];
    }

    /**
     * tool_result обязаны стоять в начале сообщения пользователя, перед любым текстом.
     *
     * @param  list<array<string, mixed>>  $converted
     */
    private function canTakeToolResult(array $converted): bool
    {
        $last = end($converted);

        if ($last === false || $last['role'] !== 'user') {
            return true;
        }

        foreach ($last['content'] as $block) {
            if ($block['type'] !== 'tool_result') {
                return false;
            }
        }

        return true;
    }

    /**
     * Добавить блоки; подряд идущие сообщения одной роли сливаются в одно.
     *
     * @param  list<array<string, mixed>>  $converted
     * @param  list<array<string, mixed>>  $blocks
     */
    private function append(array &$converted, string $role, array $blocks): void
    {
        $lastIndex = array_key_last($converted);

        if ($lastIndex !== null && $converted[$lastIndex]['role'] === $role) {
            $converted[$lastIndex]['content'] = [...$converted[$lastIndex]['content'], ...$blocks];

            return;
        }

        $converted[] = ['role' => $role, 'content' => $blocks];
    }

    /**
     * Каждому tool_use — свой tool_result сразу следом.
     *
     * Агент обрывает цикл по лимиту вызовов, уже записав в сообщение ассистента все
     * запрошенные вызовы, а результаты — только выполненных. API отвергает такой диалог
     * целиком, поэтому недостающим вызовам достраивается честная заглушка.
     *
     * @param  list<array<string, mixed>>  $converted
     * @return list<array<string, mixed>>
     */
    private function completeToolResults(array $converted): array
    {
        $result = [];

        // Перебор по индексу, а не foreach по копии: правка следующего сообщения ниже должна быть видна на следующем шаге.
        for ($index = 0; $index < count($converted); $index++) {
            $message = $converted[$index];
            $result[] = $message;

            if ($message['role'] !== 'assistant') {
                continue;
            }

            $ids = [];

            foreach ($message['content'] as $block) {
                if ($block['type'] === 'tool_use') {
                    $ids[] = $block['id'];
                }
            }

            if ($ids === []) {
                continue;
            }

            $next = $converted[$index + 1] ?? null;
            $answered = [];

            if ($next !== null && $next['role'] === 'user') {
                foreach ($next['content'] as $block) {
                    if ($block['type'] === 'tool_result') {
                        $answered[] = $block['tool_use_id'];
                    }
                }
            }

            $missing = array_values(array_diff($ids, $answered));

            if ($missing === []) {
                continue;
            }

            $stubs = array_map(static fn (string $id): array => [
                'type' => 'tool_result',
                'tool_use_id' => $id,
                'content' => 'Вызов не выполнен: достигнут предел числа вызовов.',
                'is_error' => true,
            ], $missing);

            if ($next !== null && $next['role'] === 'user') {
                // Заглушки встают перед остальным содержимым: tool_result идут первыми.
                $converted[$index + 1]['content'] = [...$stubs, ...$next['content']];
            } else {
                $result[] = ['role' => 'user', 'content' => $stubs];
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(array $payload, bool $stream): Response
    {
        $headers = [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => self::API_VERSION,
        ];

        if (isset($payload['fallbacks'])) {
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
        }

        $attempt = 0;

        while (true) {
            /** @var PendingRequest $request */
            $request = Http::withHeaders($headers)->acceptJson()->timeout($this->timeout);

            if ($stream) {
                $request = $request->withOptions(['stream' => true]);
            }

            try {
                $response = $request->post($this->baseUrl.'/v1/messages', $payload);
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
        $text = '';
        $toolCalls = [];

        foreach ((array) ($data['content'] ?? []) as $block) {
            $type = $block['type'] ?? '';

            if ($type === 'text') {
                $text .= (string) ($block['text'] ?? '');
            } elseif ($type === 'tool_use') {
                $toolCalls[] = new ToolCall(
                    id: (string) ($block['id'] ?? 'toolu_'.bin2hex(random_bytes(8))),
                    name: (string) ($block['name'] ?? 'unknown'),
                    arguments: (array) ($block['input'] ?? []),
                );
            }
        }

        $stopReason = (string) ($data['stop_reason'] ?? 'end_turn');

        $usage = (array) ($data['usage'] ?? []);
        $this->logUsage($usage, $stopReason);

        // Вызывающий код проверяет только FinishReason::Error: отказ с частью текста
        // иначе ушёл бы пользователю как обычный ответ.
        if ($stopReason === 'refusal') {
            Log::warning('Anthropic: модель отклонила запрос (refusal)', [
                'category' => $data['stop_details']['category'] ?? null,
            ]);

            return $this->failure(self::REFUSAL_MESSAGE, 200);
        }

        if ($stopReason === 'max_tokens' && $toolCalls !== []) {
            Log::warning('Anthropic: вызов инструмента обрезан по max_tokens и отброшен');
            $toolCalls = [];
        }

        return new LLMResponse(
            content: $text,
            toolCalls: $toolCalls,
            finishReason: match ($stopReason) {
                'end_turn', 'stop_sequence' => FinishReason::Stop,
                'max_tokens' => FinishReason::Length,
                'tool_use' => FinishReason::ToolCalls,
                'refusal' => FinishReason::ContentFilter,
                default => FinishReason::Unknown,
            },
            metadata: [
                'model' => $data['model'] ?? $this->model,
                'input_tokens' => $usage['input_tokens'] ?? null,
                'output_tokens' => $usage['output_tokens'] ?? null,
                'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? null,
                'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? null,
            ],
            model: (string) ($data['model'] ?? $this->model),
        );
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    private function logUsage(array $usage, string $stopReason): void
    {
        Log::info('Anthropic: расход токенов', [
            'model' => $this->model,
            'input' => $usage['input_tokens'] ?? null,
            'output' => $usage['output_tokens'] ?? null,
            'cache_read' => $usage['cache_read_input_tokens'] ?? null,
            'cache_write' => $usage['cache_creation_input_tokens'] ?? null,
            'stop' => $stopReason,
        ]);
    }

    private function logHttpFailure(Response $response): void
    {
        $body = $response->json();

        Log::error('Anthropic: запрос отклонён', [
            'status' => $response->status(),
            'type' => $body['error']['type'] ?? null,
            'message' => mb_substr((string) ($body['error']['message'] ?? $response->body()), 0, 400),
            'request_id' => $response->header('request-id'),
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
