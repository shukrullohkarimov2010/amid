<?php

namespace Tests\Unit\Drivers\LLM;

use App\Drivers\LLM\OllamaDriver;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OllamaDriverTest extends TestCase
{
    public function test_chat_sends_correct_llm_parameters(): void
    {
        Http::fake([
            '*/api/chat' => Http::response([
                'model' => 'qwen3.5:9b',
                'message' => ['role' => 'assistant', 'content' => 'Ответ модели'],
                'done_reason' => 'stop',
                'done' => true,
            ], 200),
        ]);

        $driver = new OllamaDriver;
        $response = $driver->chat(
            [['role' => 'user', 'content' => 'Привет']],
            [],
            ['temperature' => 0.0],
        );

        $this->assertSame('Ответ модели', $response->content);

        Http::assertSent(function ($request) {
            $payload = $request->data();

            // Проверяем параметры модели
            $this->assertSame(0.0, $payload['options']['temperature']);
            $this->assertSame(1.05, $payload['options']['repeat_penalty']);
            $this->assertSame(8192, $payload['options']['num_ctx']);
            $this->assertSame(['<|im_end|>', '<|endoftext|>'], $payload['options']['stop']);
            $this->assertFalse($payload['stream']);

            return true;
        });
    }

    public function test_chat_parses_tool_calls_with_json_string_arguments(): void
    {
        Http::fake([
            '*/api/chat' => Http::response([
                'model' => 'qwen3.5:9b',
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => [
                        [
                            'id' => 'call_1',
                            'function' => [
                                'name' => 'sales_analytics',
                                'arguments' => '{"period":"2026-07"}',
                            ],
                        ],
                    ],
                ],
                'done_reason' => 'tool_calls',
                'done' => true,
            ], 200),
        ]);

        $response = (new OllamaDriver)->chat([['role' => 'user', 'content' => 'Продажи за июль']]);

        $this->assertSame(FinishReason::ToolCalls, $response->finishReason);
        $this->assertCount(1, $response->toolCalls);
        $this->assertSame('call_1', $response->toolCalls[0]->id);
        $this->assertSame('sales_analytics', $response->toolCalls[0]->name);
        $this->assertSame(['period' => '2026-07'], $response->toolCalls[0]->arguments);
    }

    public function test_chat_returns_error_response_when_api_fails(): void
    {
        Http::fake([
            '*/api/chat' => Http::response('model not found', 500),
        ]);

        $response = (new OllamaDriver)->chat([['role' => 'user', 'content' => 'Привет']]);

        $this->assertSame(FinishReason::Error, $response->finishReason);
        $this->assertStringContainsString('model not found', $response->content);
        $this->assertSame(500, $response->metadata['status']);
    }

    /**
     * Окно внимания берётся из настройки, а не из числа в коде.
     *
     * Оно оплачивается видеопамятью и на другой карте другое: замер
     * на RTX 4060 (8 ГБ) — 8192 помещается целиком, 16384 уже выдавливает
     * пятую часть слоёв в RAM и стоит трети скорости. Зашитое в код число
     * пришлось бы править кодом при каждой смене железа.
     */
    public function test_the_context_window_comes_from_configuration(): void
    {
        config(['services.ollama.num_ctx' => 32768]);

        Http::fake([
            '*/api/chat' => Http::response([
                'message' => ['role' => 'assistant', 'content' => 'Ответ'],
                'done' => true,
            ], 200),
        ]);

        (new OllamaDriver)->chat([['role' => 'user', 'content' => 'Привет']]);

        Http::assertSent(function ($request): bool {
            $this->assertSame(32768, $request->data()['options']['num_ctx']);

            return true;
        });
    }

    /**
     * Потоковая ветка обязана ограничивать длину ответа так же, как обычная.
     *
     * Прежде она не передавала num_predict вовсе — и ограничение длины
     * в живом чате не действовало, притом что живой чат ходит именно этим
     * путём. Незавершённая генерация упирается в таймаут и теряет уже
     * написанный ответ целиком.
     */
    public function test_the_streaming_path_limits_the_answer_length_too(): void
    {
        config(['services.ollama.max_tokens' => 777, 'services.ollama.num_ctx' => 4096]);

        Http::fake([
            '*/api/chat' => Http::response(
                json_encode(['message' => ['content' => 'Ответ'], 'done' => true]),
                200,
            ),
        ]);

        // Генератор обязан быть вычитан: до первой итерации запрос не уходит.
        iterator_to_array((new OllamaDriver)->stream([['role' => 'user', 'content' => 'Привет']]));

        Http::assertSent(function ($request): bool {
            $options = $request->data()['options'];

            $this->assertSame(777, $options['num_predict'], 'потоковая ветка не ограничивает длину ответа');
            $this->assertSame(4096, $options['num_ctx']);

            return true;
        });
    }

    /**
     * Запрос, не поместившийся в окно, обязан оставить след в журнале.
     *
     * Ollama обрезает такой запрос молча: ни ошибки, ни признака в ответе.
     * Проверено прямым опытом — при окне 1024 послано 18 400 символов,
     * счётчик показал 1026, системная инструкция из начала запроса исчезла,
     * и модель уверенно ответила, что её там не было. Для этого агента
     * первыми выпадают именно системные подсказки: режим чтения, язык
     * ответа и запрет называть числа, которых нет в данных.
     */
    public function test_a_prompt_that_did_not_fit_the_window_is_reported(): void
    {
        config(['services.ollama.num_ctx' => 2048]);

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                $this->assertStringContainsString('не поместился', $message);
                $this->assertSame(2048, $context['num_ctx']);
                $this->assertSame(2050, $context['prompt_tokens']);

                return true;
            });

        Http::fake([
            '*/api/chat' => Http::response([
                'message' => ['role' => 'assistant', 'content' => 'Ответ'],
                'done' => true,
                // Счётчик, упёршийся в размер окна, — единственный признак
                // того, что запрос обрезали.
                'prompt_eval_count' => 2050,
            ], 200),
        ]);

        (new OllamaDriver)->chat([['role' => 'user', 'content' => 'Привет']]);
    }

    /**
     * Неудачная векторизация обязана быть исключением, а не вектором нулей.
     *
     * Нулевой вектор неотличим от настоящего по форме — та же длина, тот же
     * тип, — и вызывающий код сохранял его в базу знаний как обычный
     * результат. Документ после этого не находился НИКОГДА: похожесть
     * нулевого вектора с любым запросом равна нулю. Ошибки при этом не было
     * ни в ответе, ни на экране — пропажу можно было обнаружить только
     * сверкой векторов вручную.
     */
    public function test_a_failed_embedding_throws_instead_of_returning_zeros(): void
    {
        Http::fake(['*/api/embed' => Http::response('model not found', 500)]);

        $this->expectException(LlmConnectionException::class);
        $this->expectExceptionMessageMatches('/векторизовать/u');

        (new OllamaDriver)->embed('как оформить возврат товара');
    }

    /** Ответ без вектора — тоже отказ, а не пустой результат. */
    public function test_an_answer_without_a_vector_is_a_failure(): void
    {
        Http::fake(['*/api/embed' => Http::response(['unexpected' => 'shape'], 200)]);

        $this->expectException(LlmConnectionException::class);

        (new OllamaDriver)->embed('как оформить возврат товара');
    }

    /** Успешная векторизация возвращает вектор — нынешний формат Ollama. */
    public function test_a_successful_embedding_returns_the_vector(): void
    {
        Http::fake(['*/api/embed' => Http::response(['embeddings' => [[0.1, 0.2, 0.3]]], 200)]);

        $this->assertSame([0.1, 0.2, 0.3], (new OllamaDriver)->embed('текст'));
    }

    /**
     * Старый формат Ollama отдаёт вектор одним полем embedding.
     * Поддержка обоих форм — не украшение: версия Ollama на машине
     * заказчика заранее неизвестна.
     */
    public function test_the_older_embedding_response_shape_is_still_understood(): void
    {
        Http::fake(['*/api/embed' => Http::response(['embedding' => [0.4, 0.5]], 200)]);

        $this->assertSame([0.4, 0.5], (new OllamaDriver)->embed('текст'));
    }

    /** Запрос, поместившийся с запасом, журнал не засоряет. */
    public function test_a_prompt_that_fits_is_not_reported(): void
    {
        config(['services.ollama.num_ctx' => 8192]);

        Log::shouldReceive('error')->never();
        Log::shouldReceive('warning')->never();

        Http::fake([
            '*/api/chat' => Http::response([
                'message' => ['role' => 'assistant', 'content' => 'Ответ'],
                'done' => true,
                'prompt_eval_count' => 4000,
            ], 200),
        ]);

        (new OllamaDriver)->chat([['role' => 'user', 'content' => 'Привет']]);
    }
}
