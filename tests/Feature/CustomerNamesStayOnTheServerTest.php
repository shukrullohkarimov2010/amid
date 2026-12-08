<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Drivers\LLM\OllamaDriver;
use App\Drivers\LLM\OpenAiDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Enums\FinishReason;
use App\Services\Llm\CustomerNameMasker;
use App\Services\Llm\LlmRouter;
use App\Services\Llm\MaskingLlmDriver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Имена покупателей не покидают сервер (152-ФЗ): облачная модель видит «Покупатель_N», пользователь — настоящие имена.
 *
 * Имена здесь выдуманные: тест проверяет механизм, а настоящие имена берёт из заказов подключённой базы сам маскировщик.
 */
class CustomerNamesStayOnTheServerTest extends TestCase
{
    private const NAMES = ['Анна Петрова', 'Юрий Соколов', 'Мария Иванова'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.llm.mask_customer_names' => true]);
    }

    private function masker(): CustomerNameMasker
    {
        return new CustomerNameMasker(knownNames: self::NAMES);
    }

    public function test_names_become_stable_numbers_and_come_back(): void
    {
        $masker = $this->masker();

        $masked = $masker->mask('Больше всех заказала Анна Петрова, потом Юрий Соколов.');

        $this->assertStringNotContainsString('Анна', $masked);
        $this->assertStringNotContainsString('Соколов', $masked);
        $this->assertSame('Больше всех заказала Покупатель_1, потом Покупатель_3.', $masked);
        $this->assertSame('Больше всех заказала Анна Петрова, потом Юрий Соколов.', $masker->unmask($masked));
    }

    public function test_nothing_is_replaced_when_there_are_no_customers(): void
    {
        $masker = new CustomerNameMasker(knownNames: []);

        $this->assertSame('Выручка 100', $masker->mask('Выручка 100'));
        $this->assertSame('Покупатель №1', $masker->unmask('Покупатель №1'));
    }

    public function test_the_provider_receives_numbers_and_the_user_receives_names(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'model' => 'gpt-6-luna',
            'choices' => [['message' => ['content' => 'Лидер — Покупатель №3: 5 заказов.'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ])]);

        config(['services.openai.api_key' => 'sk-test']);

        $driver = new MaskingLlmDriver(new OpenAiDriver(new OllamaDriver), $this->masker());

        $response = $driver->chat([
            ['role' => 'user', 'content' => 'Кто лидер среди клиентов? Например, Юрий Соколов?'],
            ['role' => 'tool', 'tool_call_id' => 'x', 'content' => json_encode(['list' => [['customer' => 'Мария Иванова', 'orders' => 5]]], JSON_UNESCAPED_UNICODE)],
        ]);

        Http::assertSent(function (Request $request): bool {
            $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

            return ! str_contains((string) $body, 'Соколов')
                && ! str_contains((string) $body, 'Мария')
                && str_contains((string) $body, 'Покупатель_');
        });

        $this->assertSame('Лидер — Юрий Соколов: 5 заказов.', $response->content);
    }

    public function test_the_arguments_of_a_tool_call_get_the_real_name_back(): void
    {
        $inner = new class implements LLMDriver
        {
            /** @var array<int, array<string, mixed>> */
            public array $seen = [];

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->seen = $messages;

                return new LLMResponse(
                    toolCalls: [new ToolCall('c1', 'resolve_entity', ['query' => 'Покупатель №2', 'nested' => ['name' => 'Покупатель №1']])],
                    finishReason: FinishReason::ToolCalls,
                );
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                return [];
            }
        };

        $response = (new MaskingLlmDriver($inner, $this->masker()))->chat([['role' => 'user', 'content' => 'Найди Анну Петрову']]);

        // Модель назвала номер — инструмент обязан искать настоящего человека.
        $this->assertSame('Мария Иванова', $response->toolCalls[0]->arguments['query']);
        $this->assertSame('Анна Петрова', $response->toolCalls[0]->arguments['nested']['name']);
    }

    public function test_an_alias_split_across_stream_chunks_is_restored(): void
    {
        $inner = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse;
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield 'Лидер — Покуп';
                yield 'атель №';
                yield '1 и Покупатель №';
                yield '3, итог 5.';
                yield json_encode(['tool_calls' => [['id' => 'c', 'function' => ['name' => 'resolve_entity', 'arguments' => ['query' => 'Покупатель №2']]]]]);
            }
        };

        $chunks = iterator_to_array((new MaskingLlmDriver($inner, $this->masker()))->stream([['role' => 'user', 'content' => 'q']]), false);

        $text = implode('', array_slice($chunks, 0, -1));

        $this->assertSame('Лидер — Анна Петрова и Юрий Соколов, итог 5.', $text);
        $this->assertStringNotContainsString('Покупатель', $text);

        $call = json_decode((string) end($chunks), true);
        $this->assertSame('Мария Иванова', $call['tool_calls'][0]['function']['arguments']['query']);
    }

    public function test_only_cloud_models_get_the_mask(): void
    {
        config(['services.openai.api_key' => 'sk-test', 'services.anthropic.api_key' => 'sk-ant']);
        $router = new LlmRouter(new OllamaDriver, $this->masker());

        $router->select('openai');
        $this->assertInstanceOf(MaskingLlmDriver::class, $router->driver());

        $router->select('anthropic');
        $this->assertInstanceOf(MaskingLlmDriver::class, $router->driver());

        // Локальная модель работает на этом же сервере: данные никуда не уходят.
        $router->select('local');
        $this->assertInstanceOf(OllamaDriver::class, $router->driver());
    }

    public function test_masking_can_be_switched_off(): void
    {
        config(['services.llm.mask_customer_names' => false]);

        $this->assertSame('Анна Петрова', $this->masker()->mask('Анна Петрова'));
    }

    /**
     * Живой прогон: на «у какого клиента самый большой средний заказ» облако писало «у Покупателя №N», разбор понимал
     * только «Покупатель №N», номер оставался в тексте, и приложение отбрасывало ответ — без маски клиента называли.
     */
    public function test_a_declined_or_respaced_alias_is_restored(): void
    {
        $masker = $this->masker();

        $this->assertSame('У Мария Иванова 5 заказов.', $masker->unmask('У Покупателя №2 5 заказов.'));
        $this->assertSame('Заказал Юрий Соколов.', $masker->unmask('Заказал покупатель № 3.'));
        $this->assertSame('Ответил Анна Петрова и Мария Иванова.', $masker->unmask('Ответил Покупателем №1 и покупателю №2.'));
        // Номера, которого нет, не подменяем: чужое слово остаётся как есть.
        $this->assertSame('Покупатель №99', $masker->unmask('Покупатель №99'));
        // Слово без номера — обычный текст.
        $this->assertSame('Каждый покупатель важен.', $masker->unmask('Каждый покупатель важен.'));
    }

    public function test_a_declined_alias_split_across_chunks_is_restored(): void
    {
        $inner = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse;
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield 'Больше всех заказов у Покупат';
                yield 'еля №';
                yield '3, а у покупателя';
                yield ' № 1 — меньше.';
            }
        };

        $text = implode('', iterator_to_array((new MaskingLlmDriver($inner, $this->masker()))->stream([['role' => 'user', 'content' => 'q']]), false));

        $this->assertSame('Больше всех заказов у Юрий Соколов, а у Анна Петрова — меньше.', $text);
    }
}
