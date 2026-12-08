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
 * Язык указаний, которые приложение дописывает в диалог.
 *
 * Указания стояли по-английски — и ответ приходил на английском, хотя
 * системное правило требует русского: последнее сообщение перед генерацией
 * весит больше правила из начала диалога. Формулировка «summarize the
 * results» вдобавок понималась буквально, и модель пересказывала JSON
 * инструмента вместо ответа на вопрос.
 */
class AgentLanguageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<int, array<string, mixed>>> */
    private array $seen = [];

    /**
     * Чем поддельная модель отвечает на обычные (не стриминговые) вызовы.
     *
     * Их два вида, и они идут по очереди: сборка ответа из результатов
     * инструментов и перевод. Очередь ответов позволяет отличить один
     * от другого в тестах.
     *
     * @var list<string>
     */
    private array $chatReplies = [];

    /** @var list<array<int, array<string, mixed>>> сообщения обычных вызовов */
    private array $chatCalls = [];

    private function agent(array $scriptedTurns): AgentService
    {
        $test = $this;

        $llm = new class($scriptedTurns, $test) implements LLMDriver
        {
            private int $turn = 0;

            public function __construct(private readonly array $turns, private readonly AgentLanguageTest $test) {}

            public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
            {
                $this->test->record($messages);

                return new LLMResponse(content: $this->test->nextChatReply($messages), toolCalls: []);
            }

            public function embed(string $text): array
            {
                return [];
            }

            public function stream(array $messages, array $tools = []): iterable
            {
                $this->test->record($messages);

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

        $agent->registerTool($this->tool());

        return $agent;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    public function record(array $messages): void
    {
        $this->seen[] = $messages;
    }

    /**
     * Очередной ответ поддельной модели на обычный вызов.
     *
     * @param  array<int, array<string, mixed>>  $messages
     */
    public function nextChatReply(array $messages): string
    {
        $this->chatCalls[] = $messages;

        return array_shift($this->chatReplies) ?? '';
    }

    /**
     * Был ли среди обычных вызовов запрос на перевод.
     */
    private function translationRequested(): bool
    {
        foreach ($this->chatCalls as $messages) {
            foreach ($messages as $message) {
                if (str_contains((string) ($message['content'] ?? ''), 'Ты переводчик')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Текст, который увидит пользователь: события потока разбираются так же,
     * как их разбирает клиент. Сравнивать с сырым потоком нельзя — кириллица
     * уходит туда экранированной последовательностями \uXXXX.
     */
    private function streamText(AgentService $agent, string $query): string
    {
        $text = '';

        foreach ($agent->streamQuery($query) as $event) {
            foreach (explode("\n", $event) as $line) {
                if (! str_starts_with($line, 'data: ')) {
                    continue;
                }

                $payload = json_decode(substr($line, 6), true);

                if (! is_array($payload)) {
                    continue;
                }

                foreach (['token', 'replace', 'error'] as $field) {
                    if (isset($payload[$field]) && is_string($payload[$field])) {
                        $text .= $payload[$field]."\n";
                    }
                }
            }
        }

        return $text;
    }

    private function tool(): BaseTool
    {
        return new class extends BaseTool
        {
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
                return ['success' => true, 'data' => ['totals' => ['revenue' => 1000000.0]]];
            }

            public function authorized(?User $user): bool
            {
                return true;
            }
        };
    }

    /**
     * Указания приложения модели — только по-русски.
     *
     * Системный свод правил намеренно остаётся английским и здесь не
     * проверяется: речь о сообщениях, которые дописываются по ходу диалога
     * и оказываются последними перед генерацией ответа.
     */
    public function test_every_instruction_the_app_adds_is_in_russian(): void
    {
        $query = 'какая выручка за месяц?';

        $agent = $this->agent([
            // Первый круг: модель отвечает по памяти, инструмент не вызван —
            // приложение обязано её одёрнуть.
            ['Выручка составила 7 500 000 ₽.'],
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
            ['Выручка составила 1 000 000 ₽.'],
        ]);

        iterator_to_array($agent->streamQuery($query));

        $instructions = [];
        foreach ($this->seen as $messages) {
            foreach ($messages as $message) {
                if (($message['role'] ?? '') !== 'user') {
                    continue;
                }

                $content = (string) ($message['content'] ?? '');

                if ($content !== $query && ! in_array($content, $instructions, true)) {
                    $instructions[] = $content;
                }
            }
        }

        $this->assertNotEmpty($instructions, 'Приложение не дописало ни одного указания — проверять нечего.');

        foreach ($instructions as $instruction) {
            $this->assertMatchesRegularExpression(
                '/\p{Cyrillic}/u',
                $instruction,
                "Указание модели написано не по-русски: {$instruction}",
            );
        }
    }

    /**
     * «Перескажи результаты» модель понимала буквально и пересказывала JSON
     * инструмента со служебными полями вместо ответа на вопрос.
     */
    public function test_instructions_ask_for_an_answer_not_a_retelling(): void
    {
        $agent = $this->agent([['Выручка составила 1 000 000 ₽.']]);

        iterator_to_array($agent->streamQuery('какая выручка за месяц?'));

        $reflection = new \ReflectionClass(AgentService::class);
        $nudges = array_filter(
            $reflection->getConstants(),
            static fn (mixed $value, string $name): bool => str_starts_with($name, 'NUDGE_') && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );

        $this->assertNotEmpty($nudges);

        foreach ($nudges as $name => $text) {
            $this->assertMatchesRegularExpression('/\p{Cyrillic}/u', (string) $text, "{$name} написан не по-русски.");
            $this->assertStringNotContainsStringIgnoringCase(
                'summarize',
                (string) $text,
                "{$name} просит пересказать выдачу вместо ответа на вопрос.",
            );
        }
    }

    /**
     * Требование русского языка стоит вплотную к генерации.
     *
     * Язык ответа определяется ближайшим к генерации текстом. Перед ответом
     * там оказывались английская подсказка по выбору инструмента и результат
     * инструмента с английскими именами полей — и ответ приходил английским.
     *
     * Проверяется свойство, а не устройство: сообщение с требованием русского
     * входит в два последних. Роль у него разная — в основном диалоге это
     * системное указание, в сборке ответа системное указание идёт первым,
     * а последним — вопрос пользователя, тоже по-русски.
     */
    public function test_the_russian_directive_sits_next_to_generation(): void
    {
        $this->chatReplies = ['Выручка составила 1 000 000 ₽.'];

        $agent = $this->agent([
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
            ['Выручка составила 1 000 000 ₽.'],
        ]);

        iterator_to_array($agent->streamQuery('какая выручка за месяц?'));

        $conversations = [...$this->seen, ...$this->chatCalls];

        $this->assertNotEmpty($conversations);

        foreach ($conversations as $index => $messages) {
            $tail = array_slice($messages, -2);
            $demandsRussian = false;

            foreach ($tail as $message) {
                $content = (string) ($message['content'] ?? '');

                if (str_contains($content, 'по-русски')) {
                    $demandsRussian = true;
                }
            }

            $this->assertTrue(
                $demandsRussian,
                "Вызов {$index}: рядом с генерацией нет требования отвечать по-русски.",
            );

            $this->assertMatchesRegularExpression(
                '/\p{Cyrillic}/u',
                (string) ($messages[array_key_last($messages)]['content'] ?? ''),
                "Вызов {$index}: последнее сообщение перед генерацией не на русском.",
            );
        }
    }

    /**
     * Указание запрещает пересказывать выдачу инструмента.
     *
     * Наблюдался ответ «I can see you've shared detailed inventory data…
     * The JSON contains» — модель принимала результат инструмента за текст
     * пользователя и описывала его структуру вместо ответа на вопрос.
     */
    public function test_the_directive_forbids_retelling_the_tool_payload(): void
    {
        $reflection = new \ReflectionClass(AgentService::class);
        $directive = (string) $reflection->getConstant('LANGUAGE_DIRECTIVE');

        $this->assertStringContainsString('JSON', $directive);
        $this->assertStringContainsString('не пересказывай выдачу', $directive);
    }

    /**
     * Исправление: ответ на английском не показывается пользователю.
     *
     * Указания снижают вероятность срыва, но не исключают его, поэтому язык
     * готового ответа проверяется отдельно — и ответ переводится одним
     * дополнительным вызовом.
     */
    public function test_an_english_answer_is_translated_before_it_reaches_the_user(): void
    {
        // Первый обычный вызов — сборка ответа из результатов, она пришла
        // на английском; второй — перевод.
        $this->chatReplies = [
            'I can see you have shared detailed inventory data. The JSON contains revenue of 1000000.',
            'Выручка составила 1 000 000 ₽.',
        ];

        $agent = $this->agent([
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
            [''],
        ]);

        $events = $this->streamText($agent, 'какая выручка за месяц?');

        $this->assertTrue($this->translationRequested(), 'Перевод не запрашивался.');
        $this->assertStringNotContainsString('I can see you have shared', $events);
        $this->assertStringContainsString('Выручка составила', $events);
    }

    /**
     * Если и перевод пришёл не на русском, показывается прямое сообщение
     * об этом: английский текст пользователь не прочитает, а пустой ответ
     * примет за поломку.
     */
    public function test_a_failed_translation_is_reported_instead_of_shown(): void
    {
        $this->chatReplies = [
            'The revenue for the requested period is one million roubles in total.',
            'Still english, sorry about that, nothing changed here at all.',
        ];

        $agent = $this->agent([
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
            [''],
        ]);

        $events = $this->streamText($agent, 'какая выручка за месяц?');

        $this->assertStringNotContainsString('The revenue for the requested period', $events);
        $this->assertStringContainsString('не на русском языке', $events);
    }

    /**
     * Русский ответ проходит нетронутым — и лишнего вызова модели не стоит.
     */
    public function test_a_russian_answer_is_left_alone(): void
    {
        $this->chatReplies = ['Выручка составила 1 000 000 ₽.'];

        $agent = $this->agent([
            [json_encode(['tool_calls' => [['id' => 't1', 'function' => ['name' => 'run_pivot_query', 'arguments' => '{}']]]])],
            [''],
        ]);

        $events = $this->streamText($agent, 'какая выручка за месяц?');

        $this->assertStringContainsString('Выручка составила', $events);
        $this->assertFalse($this->translationRequested(), 'Русский ответ отправлен на перевод.');
    }
}
