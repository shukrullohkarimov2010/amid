<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Вызов с потерянными словами названия не превращается в ответ о другом товаре.
 *
 * Живой случай: на «Ramis 3л гель для стирки» модель передала в фильтр «ramis» и «гель»,
 * и выручка «Чистящее средство для кухни Ramis 500мл Казан гель» ушла как выручка геля для стирки.
 */
class ProductNameWordsAreKeptTest extends TestCase
{
    private const QUESTION = 'Ramis 3л гель для стирки';

    private function agent(): AgentService
    {
        $llm = new class implements LLMDriver
        {
            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                return new LLMResponse(content: '', toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                yield '';
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
        );

        $agent->registerTool(new class extends BaseTool
        {
            public int $calls = 0;

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'run_pivot_query',
                    description: 'Сводная таблица — тестовый инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                $this->calls++;

                return ['success' => true, 'data' => ['rows' => [['product_name' => 'Казан гель', 'revenue' => 21.2]]]];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        });

        return $agent;
    }

    /**
     * @param  list<string>  $words
     * @return array<string, mixed>
     */
    private function guardedCall(AgentService $agent, array $words, bool $planned = false): array
    {
        $method = new ReflectionMethod($agent, 'executeToolWithGuard');
        $method->setAccessible(true);

        return $method->invoke(
            $agent,
            new ToolCall('c1', 'run_pivot_query', [
                'measures' => ['revenue'],
                'filters' => [['column' => 'product_name', 'operator' => 'words_start', 'value' => $words]],
            ]),
            null,
            [],
            self::QUESTION,
            '',
            $planned,
        );
    }

    public function test_a_filter_that_lost_the_size_and_the_purpose_is_rejected_and_not_executed(): void
    {
        $agent = $this->agent();

        $result = $this->guardedCall($agent, ['ramis', 'гель']);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_query', $result['code']);
        $this->assertStringContainsString('«3л»', $result['error']);
        $this->assertStringContainsString('«стирки»', $result['error']);
        $this->assertStringContainsString('не подставляй другой товар', $result['error']);
    }

    public function test_the_rejection_applies_to_planned_calls_too(): void
    {
        $this->assertFalse($this->guardedCall($this->agent(), ['ramis', 'гель'], planned: true)['success']);
    }

    public function test_a_filter_with_every_word_of_the_name_is_executed(): void
    {
        $result = $this->guardedCall($this->agent(), ['ramis', '3л', 'гель', 'стирк']);

        $this->assertTrue($result['success']);
        $this->assertSame('Казан гель', $result['data']['rows'][0]['product_name']);
    }

    public function test_the_brand_in_the_other_alphabet_and_a_size_with_a_space_are_accepted(): void
    {
        $this->assertTrue($this->guardedCall($this->agent(), ['рамис', '3 л', 'гель', 'стирки'])['success']);
    }

    /**
     * @param  list<string>  $closest
     */
    private function withNote(string $content, array $closest): string
    {
        $method = new ReflectionMethod(AgentService::class, 'withClosestProductsNote');
        $method->setAccessible(true);

        $call = new ToolCall('c1', 'run_pivot_query', [], ['success' => true, 'data' => ['rows' => []], 'closest_products' => $closest]);

        return $method->invoke($this->agent(), $content, [$call]);
    }

    public function test_the_nearest_products_are_listed_as_other_products_when_the_asked_one_is_absent(): void
    {
        $text = $this->withNote('По заданным условиям данных нет.', ['Гель для стирки Рамис 1л Универсальный', 'Гель для стирки Рамис 3л Универсальный']);

        $this->assertStringContainsString('Точного товара в данных нет', $text);
        $this->assertStringContainsString('• Гель для стирки Рамис 1л Универсальный', $text);
        $this->assertStringContainsString('• Гель для стирки Рамис 3л Универсальный', $text);
    }

    public function test_a_list_the_model_already_gave_is_not_repeated(): void
    {
        $answer = 'Такого нет, но есть Гель для стирки Рамис 1л Универсальный.';

        $this->assertSame($answer, $this->withNote($answer, ['Гель для стирки Рамис 1л Универсальный']));
    }

    public function test_without_neighbours_the_answer_is_left_alone(): void
    {
        $this->assertSame('По заданным условиям данных нет.', $this->withNote('По заданным условиям данных нет.', []));
    }
}
