<?php

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Services\Tools\BaseTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

/**
 * Языки ответа (волна 2, пункт B): вопрос на английском или таджикском понимается как русский, ответ идёт на языке
 * вопроса, а приветствие и благодарность отвечаются без обращения к модели.
 */
final class RecordedLanguageCalls
{
    /** @var list<list<array<string, mixed>>> */
    public static array $llmMessages = [];

    /** @var list<array<string, mixed>> */
    public static array $pivotArguments = [];
}

function agentThatRecordsLanguage(): AgentService
{
    RecordedLanguageCalls::$llmMessages = [];
    RecordedLanguageCalls::$pivotArguments = [];

    $llm = new class implements LLMDriver
    {
        public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
        {
            RecordedLanguageCalls::$llmMessages[] = $messages;

            return new LLMResponse(content: 'Готово.', toolCalls: []);
        }

        public function embed(string $text): array
        {
            return [];
        }

        public function stream(array $messages, array $tools = []): iterable
        {
            RecordedLanguageCalls::$llmMessages[] = $messages;

            yield 'Готово.';
        }
    };

    $agent = new AgentService($llm, app(AccessControlService::class), app(RAGService::class));

    $agent->registerTool(new class extends BaseTool
    {
        public function definition(): ToolCallDefinition
        {
            return new ToolCallDefinition(name: 'run_pivot_query', description: 'Сводная таблица — ответ задаёт тест', inputSchema: ['type' => 'object', 'properties' => []]);
        }

        public function execute(array $arguments, ?User $user = null): array
        {
            RecordedLanguageCalls::$pivotArguments[] = $arguments;

            return ['success' => true, 'data' => ['rows' => [['category' => 'Бакалея', 'revenue' => 100.0]], 'row_count' => 1]];
        }

        public function authorized(?User $user): bool
        {
            return true;
        }
    });

    return $agent;
}

function languageUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('category-manager');

    return $user;
}

/**
 * Весь текст, который ушёл модели, одной строкой: по нему видно, на каком языке её просили отвечать.
 */
function textSentToTheModel(): string
{
    return collect(RecordedLanguageCalls::$llmMessages)
        ->flatten(1)
        ->map(fn (array $message): string => (string) ($message['content'] ?? ''))
        ->implode("\n");
}

test('a greeting is answered in its own language without asking the model', function (string $greeting, string $expected) {
    $response = agentThatRecordsLanguage()->processQuery($greeting, languageUser());

    expect($response->content)->toContain($expected)
        ->and(RecordedLanguageCalls::$llmMessages)->toBe([])
        ->and(RecordedLanguageCalls::$pivotArguments)->toBe([]);
})->with([
    'russian' => ['привет', 'Здравствуйте'],
    'english' => ['hello', 'Ask me about sales'],
    'tajik' => ['салом', 'Салом'],
]);

test('thanks and "what can you do" are small talk in every language', function (string $text, string $language) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$llmMessages)->toBe([])
        ->and(RecordedLanguageCalls::$pivotArguments)->toBe([]);

    // Ответ — не русский шаблон, когда спросили не по-русски.
    if ($language !== 'ru') {
        expect($response->content)->not->toContain('Пожалуйста')
            ->and($response->content)->not->toContain('Я помощник по данным');
    }
})->with([
    ['спасибо', 'ru'],
    ['thank you', 'en'],
    ['раҳмат', 'tg'],
    ['what can you do', 'en'],
    ['чӣ кор карда метавонед', 'tg'],
]);

test('an english question is planned like the russian one and the model is told to answer in english', function () {
    $agent = agentThatRecordsLanguage();
    $agent->processQuery('revenue by category for last month', languageUser());

    expect(RecordedLanguageCalls::$pivotArguments[0]['dimensions'])->toContain('category')
        ->and(RecordedLanguageCalls::$pivotArguments[0]['period'])->toBe('last_month')
        ->and(textSentToTheModel())->toContain('по-английски')
        ->and(textSentToTheModel())->not->toContain('только по-русски');
});

test('a tajik question is planned like the russian one and the model is told to answer in tajik', function () {
    $agent = agentThatRecordsLanguage();
    $agent->processQuery('даромад аз рӯи категорияҳо барои моҳи гузашта', languageUser());

    expect(RecordedLanguageCalls::$pivotArguments[0]['dimensions'])->toContain('category')
        ->and(RecordedLanguageCalls::$pivotArguments[0]['period'])->toBe('last_month')
        ->and(textSentToTheModel())->toContain('на таджикском языке')
        ->and(textSentToTheModel())->not->toContain('только по-русски');
});

test('a russian question keeps the russian instruction and the russian locale', function () {
    $agent = agentThatRecordsLanguage();
    $agent->processQuery('выручка по категориям за прошлый месяц', languageUser());

    expect(RecordedLanguageCalls::$pivotArguments[0]['dimensions'])->toContain('category')
        ->and(textSentToTheModel())->toContain('только по-русски')
        ->and(app()->getLocale())->toBe('ru');
});

test('the language of one question does not stay on for the next one', function () {
    $agent = agentThatRecordsLanguage();

    $agent->processQuery('hello', languageUser());
    $agent->processQuery('выручка по категориям за прошлый месяц', languageUser());

    expect(textSentToTheModel())->toContain('только по-русски')
        ->and(textSentToTheModel())->not->toContain('по-английски');
});

test('small talk in the stream path speaks the language of the phrase too', function () {
    $text = '';

    foreach (agentThatRecordsLanguage()->streamQuery('thanks', languageUser()) as $event) {
        if (preg_match('/^event: token\r?\ndata: (.*?)\r?\n\r?\n$/s', $event, $parts) === 1) {
            $text .= json_decode($parts[1], true)['token'] ?? '';
        }
    }

    expect($text)->toContain('You are welcome')
        ->and(RecordedLanguageCalls::$llmMessages)->toBe([]);
});

test('a bare latin "ok" stays a russian acknowledgement', function () {
    $response = agentThatRecordsLanguage()->processQuery('ok', languageUser());

    expect($response->content)->not->toContain('Got it')
        ->and(app()->getLocale())->toBe('ru');
});

test('a greeting before "what can you do" is small talk in every language, never a product filter', function (string $text) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$llmMessages)->toBe([])
        ->and(RecordedLanguageCalls::$pivotArguments)->toBe([])
        ->and($response->content)->not->toBe('');
})->with([
    'hello what can you do',
    'hi, what can you do',
    'hey, who are you',
    'good morning, what can you do',
    'salom, чӣ кор карда метавонӣ',
    'салом, чӣ кор карда метавонед',
    'ассалому алейкум, ту кистӣ',
    'assalomu alaykum, чӣ кор карда метавонед',
    'рӯз ба хайр, шумо кӣ',
    'шом ба хайр, худро муаррифӣ кун',
]);

test('a period the dictionary does not know is asked about, not replaced by a default', function (string $text, string $expected) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$pivotArguments)->toBe([])
        ->and(RecordedLanguageCalls::$llmMessages)->toBe([])
        ->and($response->content)->toContain($expected);
})->with([
    'en fortnight' => ['revenue for the last fortnight', 'Could not recognise the period'],
    'en season' => ['revenue by category for the whole season', 'Could not recognise the period'],
    'en next week' => ['revenue for next week', 'Could not recognise the period'],
    'tg next week' => ['даромад барои ҳафтаи оянда', 'Давра дар савол шинохта нашуд'],
    'tg season' => ['даромад барои фасли тобистон', 'Давра дар савол шинохта нашуд'],
]);

test('a recognised period is not asked about', function (string $text) {
    // Витрина свежая: здесь проверяется узнавание периода, а не отставание данных (его проверяет StaleDataChatTest).
    Cache::put('analytics:table-range:sales', ['first' => '2026-01-01', 'last' => now()->toDateString()], 300);

    agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$pivotArguments)->not->toBe([]);
})->with([
    'revenue for the last 2 weeks',
    'revenue for last month',
    'revenue by category for last month',
    'даромад барои ҳафтаи охир',
    'даромад барои 3 моҳи охир',
    'даромад аз рӯи категорияҳо барои моҳи гузашта',
]);
test('a message that is only a request for a language is confirmed in that language without the model', function (string $text, string $language, string $expected) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$llmMessages)->toBe([])
        ->and(RecordedLanguageCalls::$pivotArguments)->toBe([])
        ->and($response->content)->toContain($expected)
        ->and($response->metadata['language'])->toBe($language)
        ->and($response->metadata['language_choice'])->toBe($language);
})->with([
    'ru asks for english' => ['отвечай по-английски', 'en', 'I will answer in English'],
    'ru asks for english on' => ['на английском', 'en', 'I will answer in English'],
    'en asks for tajik' => ['answer in Tajik', 'tg', 'минбаъд бо забони тоҷикӣ'],
    'ru asks for tajik' => ['ответь на таджикском языке, пожалуйста', 'tg', 'минбаъд бо забони тоҷикӣ'],
    'tg asks for russian' => ['ба забони русӣ ҷавоб деҳ', 'ru', 'дальше отвечаю по-русски'],
    'en asks for english' => ['reply in English please', 'en', 'I will answer in English'],
]);

test('going back to the language of the question is confirmed and recorded', function () {
    $response = agentThatRecordsLanguage()->processQuery('отвечай на языке вопроса', languageUser(), ['language' => 'en']);

    expect($response->content)->toBe('Хорошо, дальше отвечаю на языке вашего вопроса.')
        ->and($response->metadata['language'])->toBe('ru')
        ->and($response->metadata['language_choice'])->toBe('auto')
        ->and(RecordedLanguageCalls::$llmMessages)->toBe([]);

    $english = agentThatRecordsLanguage()->processQuery('answer in the language of my question', languageUser(), ['language' => 'tg']);

    expect($english->content)->toBe('Understood, from now on I will answer in the language of your question.')
        ->and($english->metadata['language'])->toBe('en');
});

test('a request together with a question is cut out and the question is planned as usual', function (string $text, string $language, string $told) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser());

    expect(RecordedLanguageCalls::$pivotArguments[0]['dimensions'])->toContain('category')
        ->and(RecordedLanguageCalls::$pivotArguments[0]['period'])->toBe('last_month')
        ->and($response->metadata['language'])->toBe($language)
        ->and($response->metadata['language_choice'])->toBe($language)
        ->and(textSentToTheModel())->toContain($told);
})->with([
    'ru question, english asked' => ['Отвечай по-английски: выручка по категориям за прошлый месяц', 'en', 'по-английски'],
    'ru question, tajik asked' => ['Ответь на таджикском: выручка по категориям за прошлый месяц', 'tg', 'на таджикском языке'],
    'en question, tajik asked' => ['reply in Tajik please: revenue by category for last month', 'tg', 'на таджикском языке'],
    'tg question, english asked' => ['бо забони англисӣ ҷавоб деҳ: даромад аз рӯи категорияҳо барои моҳи гузашта', 'en', 'по-английски'],
]);

test('a stored choice is stronger than the language of the question', function (string $text, string $stored, string $told) {
    $response = agentThatRecordsLanguage()->processQuery($text, languageUser(), ['language' => $stored]);

    expect($response->metadata['language'])->toBe($stored)
        ->and($response->metadata['language_choice'])->toBe($stored)
        ->and(textSentToTheModel())->toContain($told);
})->with([
    'russian question, english stored' => ['выручка по категориям за прошлый месяц', 'en', 'по-английски'],
    'russian question, tajik stored' => ['выручка по категориям за прошлый месяц', 'tg', 'на таджикском языке'],
    'english question, russian stored' => ['revenue by category for last month', 'ru', 'только по-русски'],
    'tajik question, english stored' => ['даромад аз рӯи категорияҳо барои моҳи гузашта', 'en', 'по-английски'],
]);

test('a greeting does not override an explicit choice of language', function () {
    $response = agentThatRecordsLanguage()->processQuery('привет', languageUser(), ['language' => 'en']);

    expect($response->metadata['language'])->toBe('en')
        ->and($response->content)->toContain('Ask me about sales');
});

test('a value that is not a language is ignored', function () {
    $response = agentThatRecordsLanguage()->processQuery('выручка по категориям за прошлый месяц', languageUser(), ['language' => 'de']);

    expect($response->metadata['language'])->toBe('ru')
        ->and($response->metadata)->not->toHaveKey('language_choice');
});
