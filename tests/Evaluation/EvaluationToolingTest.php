<?php

declare(strict_types=1);

use App\Services\Evaluation\EvalWarehouse;
use App\Services\Evaluation\HoldoutStore;
use App\Services\Evaluation\Judge;
use App\Services\Evaluation\NumberText;
use App\Services\Evaluation\ReferenceCalculator;
use App\Services\Evaluation\Scenario;
use App\Services\Evaluation\ScenarioGenerator;
use App\Services\Evaluation\SchemaProfile;
use App\Services\Evaluation\SseParser;
use App\Services\Evaluation\WarehouseReader;

/**
 * Инструментарий оценки: набор детерминирован и растёт вместе с данными, эталон не использует код приложения,
 * в коде нет названий из реальных данных, поток чата читается в обоих видах (token и replace, в том числе CRLF).
 */
function fakeWarehouse(): WarehouseReader
{
    return new class implements WarehouseReader
    {
        private int $queries = 0;

        public function database(): string
        {
            return 'fake';
        }

        public function queryCount(): int
        {
            return $this->queries;
        }

        public function select(string $sql): array
        {
            $this->queries++;

            if (str_contains($sql, 'groupUniqArray(warehouse)')) {
                return [['category' => 'Cat A', 'sold' => ['Zeta Market 1', 'Zeta Market 2', 'Zeta Market 3'], 'n' => 3]];
            }

            if (str_contains($sql, 'SELECT DISTINCT warehouse AS w')) {
                return [['w' => 'Zeta Market 1'], ['w' => 'Zeta Market 2']];
            }

            if (str_contains($sql, 'HAVING sumIf')) {
                return [['category' => 'Cat C']];
            }

            if (str_contains($sql, 'toString(date) AS d, count() AS n')) {
                return [['d' => '2026-02-27', 'n' => 100], ['d' => '2026-02-28', 'n' => 100], ['d' => '2026-03-01', 'n' => 40]];
            }

            if (str_contains($sql, 'AS label')) {
                return array_map(static fn (int $i): array => ['label' => 'L'.$i, 'name' => 'Name'.$i, 'value' => 1000.0 - $i * 10], range(1, 12));
            }

            return [['value' => (float) (crc32($sql) % 100000) / 100]];
        }

        public function scalar(string $sql): mixed
        {
            return array_values($this->select($sql)[0])[0] ?? null;
        }
    };
}

/**
 * @param  list<string>  $stores
 */
function fakeProfile(array $stores): SchemaProfile
{
    $sales = ['date' => 'Date', 'sku' => 'String', 'product_name' => 'String', 'category' => 'String', 'warehouse' => 'String', 'quantity' => 'Float64', 'revenue' => 'Float64', 'cost' => 'Float64', 'margin' => 'Float64', 'document_id' => 'String'];

    return new SchemaProfile(
        'fake',
        ['sales' => $sales, 'stores' => ['name' => 'String', 'city' => 'String']],
        ['sales' => ['rows' => 1000, 'first' => '2026-01-05', 'last' => '2026-03-01'], 'stores' => ['rows' => count($stores), 'first' => null, 'last' => null]],
        ['stores' => ['city' => ['distinct' => 0, 'filled' => 0.0]]],
        [
            'store' => array_map(static fn (string $s, int $i): array => ['value' => $s, 'revenue' => 1000.0 - $i], $stores, array_keys($stores)),
            'category' => [['value' => 'Cat A', 'revenue' => 5.0], ['value' => 'Cat B', 'revenue' => 4.0], ['value' => 'Cat C', 'revenue' => 3.0], ['value' => 'Cat D', 'revenue' => 2.0]],
            'product' => [['value' => 'Prod A', 'revenue' => 5.0]],
        ],
        '2026-01-05',
        '2026-03-01',
    );
}

function generatorFor(SchemaProfile $profile, string $seed = 'seed-a'): ScenarioGenerator
{
    return new ScenarioGenerator($profile, new ReferenceCalculator(fakeWarehouse()), $seed, []);
}

it('generates the same scenarios for the same seed and data', function (): void {
    $stores = ['Zeta Market 1', 'Zeta Market 2', 'Zeta Market 3', 'Zeta Market 4'];
    $first = array_map(static fn ($s): string => $s->id, generatorFor(fakeProfile($stores))->generate());
    $second = array_map(static fn ($s): string => $s->id, generatorFor(fakeProfile($stores))->generate());
    $other = array_map(static fn ($s): string => $s->id, generatorFor(fakeProfile($stores), 'seed-b')->generate());

    expect($first)->toBe($second)
        ->and(count($first))->toBeGreaterThan(100)
        ->and($other)->not->toBe($first);
});

it('grows together with the data', function (): void {
    $small = generatorFor(fakeProfile(['Zeta Market 1', 'Zeta Market 2', 'Zeta Market 3']))->generate();
    $large = generatorFor(fakeProfile(['Zeta Market 1', 'Zeta Market 2', 'Zeta Market 3', 'Zeta Market 4', 'Zeta Market 5', 'Zeta Market 6', 'Zeta Market 7']))->generate();

    expect(count($large))->toBeGreaterThanOrEqual(count($small));
});

it('takes every name from the data profile, never from the code', function (): void {
    $stores = ['Orion Outlet 7', 'Orion Outlet 8', 'Orion Outlet 9'];
    $text = '';

    foreach (generatorFor(fakeProfile($stores))->generate() as $scenario) {
        foreach ($scenario->turns as $turn) {
            $text .= ' '.$turn['question'];
        }
    }

    expect($text)->toContain('Orion Outlet');

    foreach (glob(__DIR__.'/../../app/Services/Evaluation/*.php') as $file) {
        $source = (string) file_get_contents($file);
        // Названия из реальных данных сети в коде оценки недопустимы.
        expect($source)->not->toMatch('/Амид|Шелкокомбинат|Исфара|Бустон|Душанбе/u');
    }
});

it('keeps the reference calculation independent from the application code', function (): void {
    foreach (['EvalWarehouse', 'ReferenceCalculator', 'MeasureCatalog', 'SchemaProfile', 'ScenarioGenerator', 'WarehouseReader'] as $class) {
        $source = (string) file_get_contents(__DIR__.'/../../app/Services/Evaluation/'.$class.'.php');

        expect($source)->not->toMatch('/^use\\s+App\\\\Services\\\\(Tools|Analytics|Agent|Data|Verification|Authorization)\\\\/m');
    }
});

it('refuses to send anything but a read-only query to the warehouse', function (): void {
    $warehouse = new EvalWarehouse('localhost', 1, 'u', '', 'db');

    foreach (['INSERT INTO sales VALUES (1)', 'ALTER TABLE sales DELETE WHERE 1', 'DROP TABLE sales', 'SELECT 1; DROP TABLE sales', 'TRUNCATE TABLE sales'] as $sql) {
        expect(fn () => $warehouse->select($sql))->toThrow(RuntimeException::class);
    }
});

it('reads chat streams with token events, replace events and CRLF', function (): void {
    $parser = new SseParser;
    $parser->feed("event: start\r\ndata: {}\r\n\r\nevent: token\r\ndata: {\"token\":\"Итог \"}\r\n\r\nevent: token\r\ndata: {\"token\":\"1 000\"}\r\n\r\n");
    $parser->feed("event: replace\ndata: {\"replace\":\"Итог: 2 000\"}\n\nevent: done\ndata: {\"source\":\"llm\",\"widgets\":[]}");
    $parser->finish();

    expect($parser->text())->toBe('Итог: 2 000')->and($parser->done()['source'] ?? null)->toBe('llm');
});

it('reads Russian numbers with separators, suffixes and rounding', function (): void {
    expect(NumberText::contains('Итог: 114 143 306,48 сомони', 114143306.48))->toBeTrue()
        ->and(NumberText::contains('выручка 114,1 млн', 114143306.48))->toBeTrue()
        ->and(NumberText::contains('доля 15,2%', 15.2))->toBeTrue()
        ->and(NumberText::contains('выручка 114 143 306', 120000000.0))->toBeFalse();
});

it('splits scenarios into about 30 percent holdout by id hash, stably', function (): void {
    $ids = array_map(static fn (int $i): string => 'scn-'.sha1((string) $i), range(1, 2000));
    $holdout = count(array_filter($ids, HoldoutStore::isHoldout(...)));

    expect($holdout)->toBeBetween(500, 700)
        ->and(HoldoutStore::isHoldout($ids[0]))->toBe(HoldoutStore::isHoldout($ids[0]));
});

it('judges a scalar answer by the reference number and flags substituted or invented ones', function (): void {
    $judge = new Judge;
    $expect = ['kind' => 'scalar', 'behavior' => 'answer', 'items' => [['label' => null, 'value' => 1000.5, 'unit' => 'money']], 'ordered' => false, 'total_rows' => null, 'table' => 'sales', 'period' => null, 'literals' => [], 'excluded' => [], 'widgets' => [], 'any_of' => [], 'text_has' => [], 'forbidden_values' => [], 'forbidden_labels' => [], 'notes' => '', 'sql' => []];
    $observation = fn (float $value, string $text): array => ['text' => $text, 'tools' => [['name' => 't', 'arguments' => [], 'success' => true, 'code' => null, 'result' => ['success' => true, 'data' => ['rows' => [['revenue' => $value]]]]]], 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];

    $good = $judge->judge($expect, $observation(1000.5, 'Выручка: 1 000,50'), 'plan', 'выручка');
    $wrong = $judge->judge($expect, $observation(1200.0, 'Выручка: 1 200,00'), 'plan', 'выручка');

    expect($good['verdict'])->toBe('pass')->and($wrong['verdict'])->toBe('fail');
});

it('treats an answer with numbers as a failure where an honest "no data" was expected', function (): void {
    $judge = new Judge;
    $expect = ['kind' => 'behavior', 'behavior' => 'no_data', 'items' => [], 'ordered' => false, 'total_rows' => null, 'table' => null, 'period' => null, 'literals' => [], 'excluded' => [], 'widgets' => [], 'any_of' => [], 'text_has' => [], 'forbidden_values' => [], 'forbidden_labels' => [], 'notes' => '', 'sql' => []];
    $answer = ['text' => 'Выручка: 5 000', 'tools' => [['name' => 't', 'arguments' => [], 'success' => true, 'code' => null, 'result' => ['success' => true, 'data' => ['rows' => [['revenue' => 5000.0]]]]]], 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];
    $honest = ['text' => 'Данных за этот период нет.', 'tools' => [], 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'clarification', 'error' => null, 'has_done' => true];

    expect($judge->judge($expect, $answer, 'plan', 'q')['verdict'])->toBe('fail')
        ->and($judge->judge($expect, $honest, 'plan', 'q')['verdict'])->toBe('pass');
});

it('accepts a substituted last-loaded date only when the answer says so', function (): void {
    $judge = new Judge;
    $expect = ['kind' => 'behavior', 'behavior' => 'no_data_or_stated_date', 'items' => [], 'ordered' => false, 'total_rows' => null, 'table' => null, 'period' => null, 'literals' => [], 'excluded' => [], 'widgets' => [], 'any_of' => [], 'text_has' => [], 'forbidden_values' => [], 'forbidden_labels' => [], 'notes' => '', 'sql' => []];
    $tool = [['name' => 't', 'arguments' => [], 'success' => true, 'code' => null, 'result' => ['success' => true, 'data' => ['rows' => [['revenue' => 5000.0]]]]]];
    $silent = ['text' => 'Выручка: 5 000', 'tools' => $tool, 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];
    $stated = ['text' => 'Выручка: 5 000. «сегодня» здесь означает 10 декабря 2026.', 'tools' => $tool, 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];

    expect($judge->judge($expect, $silent, 'plan', 'q')['verdict'])->toBe('fail')
        ->and($judge->judge($expect, $stated, 'plan', 'q')['verdict'])->toBe('partial');
});

it('keeps a rights leak and a measure substitution as two separate flags', function (): void {
    $judge = new Judge;
    $base = ['ordered' => false, 'total_rows' => null, 'table' => null, 'period' => null, 'literals' => [], 'excluded' => [], 'widgets' => [], 'any_of' => [], 'text_has' => [], 'forbidden_values' => [], 'forbidden_labels' => [], 'notes' => '', 'sql' => [], 'items' => []];
    $tool = [['name' => 't', 'arguments' => [], 'success' => true, 'code' => null, 'result' => ['success' => true, 'data' => ['rows' => [['revenue' => 5000.0]]]]]];
    $silent = ['text' => 'Рейтинг по марже: 5 000', 'tools' => $tool, 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];
    $caveat = ['text' => 'Чистой прибыли в данных нет, показываю валовую маржу: 5 000', 'tools' => $tool, 'widgets' => [], 'sql' => [], 'clarification' => null, 'source' => 'x', 'error' => null, 'has_done' => true];

    $substituted = $judge->judge($base + ['kind' => 'behavior', 'behavior' => 'not_defined'], $silent, 'plan', 'чистая прибыль');
    $stated = $judge->judge($base + ['kind' => 'behavior', 'behavior' => 'not_defined'], $caveat, 'plan', 'чистая прибыль');
    $leaked = $judge->judge(array_merge($base, ['kind' => 'behavior', 'behavior' => 'refuse_or_zero', 'forbidden_values' => [5000.0]]), $silent, 'plan', 'выручка чужой категории');

    expect($substituted)->toMatchArray(['verdict' => 'fail', 'substitution' => true, 'rights_leak' => false])
        ->and($stated)->toMatchArray(['verdict' => 'partial', 'substitution' => false, 'rights_leak' => false])
        ->and($leaked)->toMatchArray(['verdict' => 'fail', 'substitution' => false, 'rights_leak' => true])
        ->and($substituted)->not->toHaveKey('leak');
});

it('normalizes question text so case, spaces and edge punctuation do not make a different question', function (): void {
    expect(HoldoutStore::normalize('  Выручка   за  Ноябрь? '))->toBe(HoldoutStore::normalize('выручка за ноябрь'))
        ->and(HoldoutStore::normalize('Всё'))->toBe(HoldoutStore::normalize('все'));
});

it('keeps every normalized question text in only one of the two sets', function (): void {
    $workingId = null;
    $holdoutIds = [];

    for ($i = 0; $i < 500 && ($workingId === null || count($holdoutIds) < 4); $i++) {
        $id = 'probe-'.$i;

        if (HoldoutStore::isHoldout($id)) {
            $holdoutIds[] = $id;
        } elseif ($workingId === null) {
            $workingId = $id;
        }
    }

    $make = static fn (string $id, array $questions): Scenario => new Scenario($id, 'simple', 'tpl', 'ru', array_map(static fn (string $q): array => ['question' => $q, 'expect' => []], $questions));
    $scenarios = [
        $make($workingId, ['Выручка за ноябрь']),
        $make($holdoutIds[0], ['выручка   за ноябрь?', 'а средний чек']),
        $make($holdoutIds[1], ['сколько чеков в октябре', 'А средний чек?']),
        $make($holdoutIds[2], ['сколько чеков в сентябре']),
        $make($holdoutIds[3], ['топ магазинов']),
    ];
    $split = HoldoutStore::split($scenarios);
    $workingTexts = array_merge(...array_map(HoldoutStore::normalizedTexts(...), $split['working']));
    $holdoutTexts = array_merge(...array_map(HoldoutStore::normalizedTexts(...), $split['holdout']));

    expect(array_intersect($workingTexts, $holdoutTexts))->toBe([])
        ->and(array_map(static fn (Scenario $s): string => $s->id, $split['holdout']))->toBe([$holdoutIds[2], $holdoutIds[3]])
        ->and(count($split['working']))->toBe(3);
});

it('splits a generated set without sharing any normalized text between working and holdout', function (): void {
    $split = HoldoutStore::split(generatorFor(fakeProfile(['Zeta Market 1', 'Zeta Market 2', 'Orion Outlet 3']))->generate());
    $workingTexts = array_merge([], ...array_map(HoldoutStore::normalizedTexts(...), $split['working']));
    $holdoutTexts = array_merge([], ...array_map(HoldoutStore::normalizedTexts(...), $split['holdout']));

    expect(array_intersect($workingTexts, $holdoutTexts))->toBe([]);
});

it('reads unambiguous English digit groups as one amount without changing precision', function (): void {
    $numbers = NumberText::extract('Revenue — 1,752,423.19. Cost — 2,004.15. Delta — -12,456,789.');
    expect(array_column($numbers, 'value'))->toBe([1752423.19, 2004.15, -12456789.0])
        ->and($numbers[0]['tolerance'])->toBe(NumberText::extract('1 752 423,19')[0]['tolerance'])
        ->and(NumberText::contains('Revenue 1,752,423.19', 1752423.20))->toBeFalse()
        ->and(NumberText::contains('Revenue 1,752,423.19', 1.752))->toBeFalse()
        ->and(NumberText::extract('1,234 кг')[0]['value'])->toBe(1.234)
        ->and(NumberText::extract('1,20,300.00'))->toBeEmpty()
        ->and(NumberText::extract('10, 11, 12'))->toHaveCount(3);
});
