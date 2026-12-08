<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericComparator;
use App\Services\Verification\NumericProvenanceChecker;
use App\Services\Verification\ResponseValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Непроверенные цифры не должны покидать сервер даже на мгновение.
 *
 * Прежде итоговый ответ уходил на экран по мере генерации, а проверка
 * работала после него: клиент убирал сообщение задним числом, но выдуманную
 * сумму пользователь успевал прочитать. Для агента по учётным данным
 * увиденная цифра уже повлияла на решение, поэтому ответы на вопросы
 * о данных отдаются одним куском после верификации.
 */
class StreamBufferingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Собрать агента с подставным драйвером модели.
     *
     * @param  list<list<string>>  $scriptedTurns  что «генерирует» модель на каждой итерации
     * @param  array<string, mixed>|null  $toolResult
     */
    private function agentWith(array $scriptedTurns, ?array $toolResult): AgentService
    {
        $llm = new class($scriptedTurns) implements LLMDriver
        {
            private int $turn = 0;

            /** @param list<list<string>> $turns */
            public function __construct(private readonly array $turns) {}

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
                $chunks = $this->turns[$this->turn] ?? [''];
                $this->turn++;

                yield from $chunks;
            }
        };

        $agent = new AgentService(
            llm: $llm,
            accessControl: app(AccessControlService::class),
            rag: app(RAGService::class),
            responseValidator: new ResponseValidator(
                new AnswerExtractor,
                new NumericComparator,
                new NumericProvenanceChecker(new AnswerExtractor),
            ),
        );

        $agent->registerTool($this->fakeTool($toolResult));

        return $agent;
    }

    /**
     * @param  array<string, mixed>|null  $result
     */
    private function fakeTool(?array $result): BaseTool
    {
        return new class($result ?? ['success' => true, 'data' => []]) extends BaseTool
        {
            /** @param array<string, mixed> $result */
            public function __construct(private readonly array $result) {}

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: 'run_pivot_query',
                    description: 'Тестовый аналитический инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return $this->result;
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        };
    }

    /**
     * @param  iterable<string>  $events
     * @return list<string>
     */
    /**
     * Приветствие обязано дойти до экрана.
     *
     * Ответ на «привет» пишет приложение, а не модель, и в потоковом пути
     * его нужно ОТДАТЬ событиями. Написанная как в обычном пути ветка
     * возвращала значение из генератора — а его никто не читает: на живом
     * чате приходил пустой пузырь, и выглядело это как зависший ответ.
     */
    public function test_a_greeting_is_actually_streamed(): void
    {
        $agent = $this->agentWith(scriptedTurns: [['не должно понадобиться']], toolResult: null);

        $tokens = $this->tokensFrom(iterator_to_array($agent->streamQuery('привет')));

        $this->assertNotSame([], $tokens, 'приветствие обязано прийти событием token');
        $this->assertStringContainsString('Здравствуйте', implode('', $tokens));
    }

    private function tokensFrom(iterable $events): array
    {
        $tokens = [];

        foreach ($events as $event) {
            if (! str_starts_with($event, 'event: token')) {
                continue;
            }

            $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

            if (is_array($payload) && is_string($payload['token'] ?? null)) {
                $tokens[] = $payload['token'];
            }
        }

        return $tokens;
    }

    /**
     * @param  iterable<string>  $events
     */
    private function hasRejection(iterable $events): bool
    {
        foreach ($events as $event) {
            if (str_starts_with($event, 'event: verification_failed')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Выдуманная сумма не должна уйти клиенту ни одним токеном.
     */
    public function test_hallucinated_figures_never_reach_the_client(): void
    {
        $agent = $this->agentWith(
            scriptedTurns: [
                // Итерация 1: модель вызывает инструмент.
                [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
                // Итерация 2: итоговый ответ с выдуманной цифрой, по частям.
                ['Выручка составила ', '7 500 000 ', '₽.'],
            ],
            toolResult: ['success' => true, 'data' => ['totals' => ['revenue' => 1000000.0]]],
        );

        $events = iterator_to_array($agent->streamQuery('какая выручка за месяц?'));
        $tokens = $this->tokensFrom($events);
        $streamed = implode('', $tokens);

        $this->assertStringNotContainsString('7 500 000', $streamed);
        $this->assertTrue($this->hasRejection($events), 'Ответ с выдуманной цифрой не был отвергнут.');
    }

    /**
     * Достоверный ответ доходит целиком — проверка не должна съедать смысл.
     */
    public function test_a_faithful_answer_is_delivered_in_full(): void
    {
        $agent = $this->agentWith(
            scriptedTurns: [
                [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
                ['Выручка составила ', '1 000 000 ', '₽.'],
            ],
            toolResult: ['success' => true, 'data' => ['totals' => ['revenue' => 1000000.0]]],
        );

        $events = iterator_to_array($agent->streamQuery('какая выручка за месяц?'));
        $streamed = implode('', $this->tokensFrom($events));

        // Разряды приводятся к неразрывному пробелу — значение то же.
        $this->assertStringContainsString('1'.' '.'000'.' '.'000', $streamed);
        $this->assertFalse($this->hasRejection($events));
    }

    /**
     * На вопрос не о данных выдумывать нечего — там трансляция посимвольно
     * сохраняется, иначе обычная беседа теряет отзывчивость.
     */
    public function test_non_data_queries_still_stream_incrementally(): void
    {
        $agent = $this->agentWith(
            scriptedTurns: [['Здравствуйте! ', 'Чем могу помочь?']],
            toolResult: null,
        );

        // Не «привет»: приветствие и благодарность отвечаются готовым
        // текстом приложения и потому приходят целиком. Проверяется здесь
        // обычная беседа — та, что доходит до модели.
        $tokens = $this->tokensFrom(iterator_to_array($agent->streamQuery('как настроение')));

        $this->assertGreaterThan(1, count($tokens), 'Обычная беседа должна транслироваться по частям.');
    }

    /**
     * Исправленный ответ обязан доходить до экрана.
     *
     * Когда вопрос не признан вопросом о данных, текст модели уходит
     * пользователю посимвольно. Дальше приложение может собрать ответ
     * заново по результатам инструментов — и прежде эта подмена никуда
     * не сообщалась: признак замены сравнивал текст с промежуточным
     * значением, взятым уже ПОСЛЕ сборки, и всегда совпадал.
     *
     * На живом прогоне это выглядело так: модель транслировала «Я работаю
     * только в режиме чтения» на вопрос «чего скоро не хватит», приложение
     * собирало верный ответ с пятью позициями — и пользователь до конца
     * видел отказ. Ответ существовал и не доходил.
     */
    public function test_a_recomposed_answer_replaces_what_was_already_shown(): void
    {
        $agent = $this->agentWith(
            scriptedTurns: [
                [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
                ['Я работаю ', 'только в режиме чтения.'],
            ],
            toolResult: ['success' => true, 'data' => ['conclusion' => 'Скоро закончатся 5 позиций.']],
        );

        $events = iterator_to_array($agent->streamQuery('чего скоро не хватит'));
        $replacements = array_values(array_filter(
            $events,
            static fn (string $event): bool => str_starts_with($event, 'event: replace'),
        ));

        $shown = implode('', $this->tokensFrom($events));

        $this->assertTrue(
            $replacements !== [] || ! str_contains($shown, 'только в режиме чтения'),
            'Текст, показанный пользователю, разошёлся с итоговым ответом, а события замены не было.',
        );
    }

    /**
     * Ответ на data-запрос приходит одним куском: до проверки на экран
     * не уходит ничего.
     */
    public function test_data_query_answers_arrive_as_a_single_verified_chunk(): void
    {
        $agent = $this->agentWith(
            scriptedTurns: [
                [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
                ['Выручка ', 'составила ', '1 000 000 ', '₽.'],
            ],
            toolResult: ['success' => true, 'data' => ['totals' => ['revenue' => 1000000.0]]],
        );

        $tokens = $this->tokensFrom(iterator_to_array($agent->streamQuery('какая выручка?')));

        $this->assertCount(1, $tokens, 'Ответ на вопрос о данных обязан приходить одним проверенным куском.');
    }
}
