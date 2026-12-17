<?php

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Authorization\AccessControlService;
use App\Services\RAG\RAGService;
use App\Support\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Тексты и числа, которые дописывает код (не модель), — на языке ответа. Русский вывод остаётся прежним до байта,
 * английский и таджикский идут из `lang/<язык>.json` и со своим видом чисел и дат.
 */
function agentAnsweringIn(string $language): AgentService
{
    $llm = new class implements LLMDriver
    {
        public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
        {
            return new LLMResponse(content: 'Готово.', toolCalls: []);
        }

        public function embed(string $text): array
        {
            return [];
        }

        public function stream(array $messages, array $tools = []): iterable
        {
            yield 'Готово.';
        }
    };

    $agent = new AgentService($llm, app(AccessControlService::class), app(RAGService::class));
    (new ReflectionProperty($agent, 'answerLanguage'))->setValue($agent, $language);
    app()->setLocale($language);

    return $agent;
}

/**
 * @param  array<int, mixed>  $arguments
 */
function privateCall(AgentService $agent, string $method, array $arguments): mixed
{
    return (new ReflectionMethod($agent, $method))->invoke($agent, ...$arguments);
}

afterEach(function () {
    Currency::forget();
    app()->setLocale('ru');
});

function stockOverview(): array
{
    return ['action' => 'overview', 'totals' => ['stock_value' => 1234567.5, 'stock_virtual_value' => 0, 'stock_real_cost' => 1000000, 'stock_quantity' => 54321, 'stock_available' => 50000]];
}

test('the stock value sentence is unchanged in russian', function () {
    config(['one-c.currency' => 'TJS']);
    Currency::forget();

    $text = privateCall(agentAnsweringIn('ru'), 'plainStockValueAnswer', [stockOverview(), null]);

    expect($text)->toBe('По всей сети (магазины и распределительные центры): товара на 1 234 567,50 сомони по цене последней продажи, 1 000 000,00 сомони по себестоимости. '
        .'Остаток — 54 321 ед. (часть товара весовая, поэтому это не штуки), доступно за вычетом резерва — 50 000 ед. Данные на момент последней выгрузки остатков.');
});

test('the stock value sentence is written in english with english numbers and currency', function () {
    config(['one-c.currency' => 'TJS']);
    Currency::forget();

    $text = privateCall(agentAnsweringIn('en'), 'plainStockValueAnswer', [stockOverview(), 'магазин «Центральный»']);

    expect($text)->toStartWith('Магазин «Центральный»: goods worth 1,234,567.50 somoni at the last selling price, 1,000,000.00 somoni at cost.')
        ->and($text)->toContain('Stock — 54,321 units')
        ->and($text)->toContain('available after reserves — 50,000 units')
        ->and($text)->toEndWith('Data as of the last stock upload.')
        ->and($text)->not->toContain('сомони');
});

test('the stock value sentence is written in tajik', function () {
    config(['one-c.currency' => 'TJS']);
    Currency::forget();

    $text = privateCall(agentAnsweringIn('tg'), 'plainStockValueAnswer', [stockOverview(), null]);

    expect($text)->toStartWith('Дар тамоми шабака (мағозаҳо ва марказҳои тақсимот): мол ба маблағи 1 234 567,50 сомонӣ')
        ->and($text)->toContain('Бақия — 54 321 адад')
        ->and($text)->not->toContain('товара');
});

test('a date in the text is spelled in the language of the answer', function (string $language, string $expected) {
    expect(privateCall(agentAnsweringIn($language), 'humanDate', ['2026-12-07']))->toBe($expected);
})->with([
    'ru' => ['ru', '7 декабря 2026'],
    'en' => ['en', '7 December 2026'],
    'tg' => ['tg', '7 декабри соли 2026'],
]);

test('every month has a translation', function (int $month) {
    $date = sprintf('2026-%02d-15', $month);

    $russian = privateCall(agentAnsweringIn('ru'), 'humanDate', [$date]);

    expect(privateCall(agentAnsweringIn('en'), 'humanDate', [$date]))->not->toMatch('/\p{Cyrillic}/u')
        ->and(privateCall(agentAnsweringIn('tg'), 'humanDate', [$date]))->not->toBe($russian)
        ->and(privateCall(agentAnsweringIn('tg'), 'humanDate', [$date]))->toContain('соли 2026');
})->with(range(1, 12));

test('the gross profit note is written in the language of the answer', function (string $language, string $expected) {
    $calls = [new ToolCall('1', 'run_pivot_query', ['measures' => ['margin']], ['success' => true, 'data' => []])];

    $answer = privateCall(agentAnsweringIn($language), 'withGrossProfitNote', ['Прибыль за месяц — 100.', $calls, 'какая прибыль за месяц']);

    expect($answer)->toContain($expected);
})->with([
    'ru' => ['ru', 'Прибыль здесь — валовая'],
    'en' => ['en', 'Profit here is gross'],
    'tg' => ['tg', 'Фоида дар ин ҷо умумӣ аст'],
]);

test('the gross profit note is not repeated when the answer already says it', function (string $answer) {
    $calls = [new ToolCall('1', 'run_pivot_query', ['measures' => ['margin']], ['success' => true, 'data' => []])];

    expect(privateCall(agentAnsweringIn('en'), 'withGrossProfitNote', [$answer, $calls, 'какая прибыль за месяц']))->toBe($answer);
})->with([
    'Gross profit for the month is 100.',
    'Валовая прибыль за месяц — 100.',
]);

test('the shortage hint is written in the language of the answer and uses its numbers', function (string $language, string $expected) {
    $data = ['shortage_by_store' => [['warehouse' => 'Магазин 1']], 'stockout_threshold_days' => 7, 'totals' => ['sold_out_pairs' => 12345, 'stockout_risk_positions' => 678]];

    $text = privateCall(agentAnsweringIn($language), 'withShortageByStoreNote', ['Не хватает товаров.', $data]);

    expect($text)->toContain($expected);
})->with([
    'ru' => ['ru', 'в магазинах уже закончилось 12 345 товаров'],
    'en' => ['en', '12,345 products that are sold there have already run out'],
    'tg' => ['tg', '12 345 мол, ки дар онҷо мефурӯшанд'],
]);

test('a full ranking is appended in the language of the answer', function (string $language, string $heading, string $firstLine) {
    $rows = [['category' => 'Бакалея', 'revenue' => 1234.5], ['category' => 'Молочные', 'revenue' => 987.25], ['category' => 'Напитки', 'revenue' => 500.0]];
    $calls = [new ToolCall('1', 'run_pivot_query', ['limit' => 3], ['success' => true, 'data' => [
        'dimensions' => ['category'], 'rows' => $rows, 'truncated' => true,
        'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => 'RUB']],
    ]])];

    $text = privateCall(agentAnsweringIn($language), 'withCompleteRanking', ['Лидер — Бакалея.', $calls]);

    expect($text)->toContain($heading)->and($text)->toContain($firstLine);
})->with([
    'ru' => ['ru', '*Полный рейтинг (3):*', '1. Бакалея — 1 234,50 ₽'],
    'en' => ['en', '*Full ranking (3):*', '1. Бакалея — 1,234.50 ₽'],
    'tg' => ['tg', '*Рейтинги пурра (3):*', '1. Бакалея — 1 234,50 ₽'],
]);

test('numbers in the final text follow the language of the answer', function (string $language, string $input, string $expected) {
    expect(privateCall(agentAnsweringIn($language), 'formatNumbersForReading', [$input]))->toBe($expected);
})->with([
    'ru' => ['ru', 'Выручка 13861683.8 RUB', "Выручка 13\u{00A0}861\u{00A0}683,8 ₽"],
    'en' => ['en', 'Revenue 13861683.8 RUB', 'Revenue 13,861,683.8 ₽'],
    'english grouped decimals' => ['en', 'Revenue 1,234,567.89', 'Revenue 1,234,567.89'],
    'english grouped integer' => ['en', 'Receipts 1,234,567', 'Receipts 1,234,567'],
    'tg' => ['tg', 'Даромад 13861683.8 RUB', "Даромад 13\u{00A0}861\u{00A0}683,8 ₽"],
]);

test('refusals written by the application are translated and still recognised as refusals', function (string $language, string $constant) {
    $agent = agentAnsweringIn($language);
    $russian = (new ReflectionClassConstant(AgentService::class, $constant))->getValue();
    $text = (new ReflectionMethod($agent, 'say'))->invoke($agent, $russian);

    expect(privateCall($agent, 'isOwnRefusal', [$text]))->toBeTrue();

    expect($text)->toBe($language === 'ru' ? $russian : $text);

    if ($language === 'en') {
        expect($text)->not->toMatch('/\p{Cyrillic}/u');
    }

    if ($language !== 'ru') {
        expect($text)->not->toBe($russian);
    }
})->with([
    ['ru', 'SOURCE_UNAVAILABLE'], ['en', 'SOURCE_UNAVAILABLE'], ['tg', 'SOURCE_UNAVAILABLE'],
    ['ru', 'CHECK_FAILED'], ['en', 'CHECK_FAILED'], ['tg', 'CHECK_FAILED'],
    ['ru', 'CHECK_TIMED_OUT'], ['en', 'CHECK_TIMED_OUT'], ['tg', 'CHECK_TIMED_OUT'],
]);

test('the fallback "I did not understand" is translated and is the text the clarification step looks for', function (string $language) {
    $agent = agentAnsweringIn($language);
    $text = privateCall($agent, 'noAnswerText', [[], []]);

    expect($text)->toBe((new ReflectionMethod($agent, 'say'))->invoke($agent, (new ReflectionClassConstant(AgentService::class, 'CANNOT_INTERPRET'))->getValue()));

    if ($language === 'en') {
        expect($text)->not->toMatch('/\p{Cyrillic}/u');
    }

    if ($language !== 'ru') {
        expect($text)->not->toStartWith('Я не понял');
    }
})->with(['ru', 'en', 'tg']);

test('the complete date boundary is distinguished from the last loaded date', function (string $lang, string $expected): void {
    $calls = [new ToolCall('1', 'analyze_trend', [], ['success' => true, 'data' => [
        'period' => ['shifted' => true, 'shift_days' => 1, 'start' => '2026-05-01', 'end' => '2026-05-30',
            'partial_days_excluded' => ['2026-05-31']],
    ]])];
    $answer = privateCall(agentAnsweringIn($lang), 'withPeriodNoteBody', ['OK', $calls]);
    expect($answer)->toContain($expected, '30', '31')->not->toContain('данные загружены по', 'data is loaded through');
})->with([['en', 'incomplete data'], ['ru', 'неполной загрузкой'], ['tg', 'нопурра']]);
