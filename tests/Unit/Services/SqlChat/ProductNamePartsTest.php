<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\AttributeCoverage;
use App\Services\SqlChat\Catalog\ProductNameParts;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlRun;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Признаки товара из наименования (бренд, объём, вес, вкус, тара, процент): колонки справочника товаров, охват и первая строка ответа.
 */
const BRANDS_BY_CATEGORY = "SELECT ifNull(p.brand, 'не определён') AS brand_name, uniqExact(s.sku) AS names_count, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s LEFT JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.category IN ('Колы') GROUP BY brand_name ORDER BY total_revenue DESC";

it('gives the products directory the name-derived columns and says in the catalog what they are', function (): void {
    $catalog = app(SemanticCatalog::class);
    $columns = $catalog->columnsOf('products');
    $definition = $catalog->withClause(['products'], null);

    expect($columns)->toContain(...ProductNameParts::COLUMNS)
        ->and($catalog->promptText())->toContain('brand_known', 'volume_l', 'выведены из наименования')
        ->and($definition)->toContain(' AS brand', ' AS volume_l', ' AS flavor', ' AS package', 'splitByWhitespace')
        ->and($catalog->caveatsFor(['products' => ['brand']])[0])->toContain('выделены из наименования')
        ->and($catalog->caveatsFor(['products' => ['sku', 'category']]))->toBe([]);
});

it('lets the model group facts by a name-derived attribute through the key join', function (string $sql): void {
    $validated = app(SqlValidator::class)->validate($sql);

    expect($validated->joins)->toBe(1)
        ->and($validated->views)->toContain('sales', 'products')
        ->and(AttributeCoverage::attributesUsed($validated))->toBe(['brand']);
})->with([
    'brands with the revenue of a category' => BRANDS_BY_CATEGORY,
    'qualified group by' => "SELECT p.brand AS brand_name, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s INNER JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND p.brand_known = 1 GROUP BY p.brand ORDER BY total_revenue DESC LIMIT 10",
]);

it('reads the coverage of an attribute from the same sources and filters as the query and shows the revenue it covers', function (): void {
    $validated = app(SqlValidator::class)->validate(BRANDS_BY_CATEGORY);
    $row = FakeSqlExecutor::result(['names_total', 'value_total', 'names_known_0', 'value_known_0'], ['UInt64', 'Float64', 'UInt64', 'Float64'], [['names_total' => 450, 'value_total' => 2000000, 'names_known_0' => 412, 'value_known_0' => 1940000]]);
    $executor = recordingProbeExecutor([$row]);
    $plan = new SqlPlan('Бренды.', BRANDS_BY_CATEGORY, ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'], [], [], [], null, null);
    $result = new SqlResult(['brand_name'], ['String'], [['brand_name' => 'Fanta']], 0.1, false);

    $notes = (new AttributeCoverage(app(SqlValidator::class), $executor))->notes($plan, $validated, $result, null, 'ru');

    expect($notes)->toHaveCount(1)
        ->and($notes[0])->toContain('«бренд» определён у 412 из 450 наименований (91,6', 'на них приходится 97,0 % выручки')
        ->and($executor->seen[0])->toContain('uniqExact ( s.sku )', 'uniqExactIf ( s.sku , p.brand_known = 1 )', "s.category IN ( 'Колы' )")
        ->and(substr_count($executor->seen[0], 'WHERE'))->toBe(1);
});

it('counts the names of the directory itself when the attribute is read from the directory alone', function (): void {
    $sql = "SELECT brand, count() AS names_count FROM products WHERE category = 'Колы' GROUP BY brand ORDER BY names_count DESC";
    $validated = app(SqlValidator::class)->validate($sql);
    $executor = recordingProbeExecutor([FakeSqlExecutor::result(['names_total', 'names_known_0'], ['UInt64', 'UInt64'], [['names_total' => 40, 'names_known_0' => 38]])]);
    $plan = new SqlPlan('Бренды.', $sql, null, [], [], [], null, null);
    $result = new SqlResult(['brand'], ['String'], [['brand' => 'Fanta']], 0.1, false);

    $notes = (new AttributeCoverage(app(SqlValidator::class), $executor))->notes($plan, $validated, $result, null, 'ru');

    expect($notes[0])->toContain('определён у 38 из 40 наименований (95')
        ->and($executor->seen[0])->toContain('countIf ( brand_known = 1 )', 'FROM products WHERE')
        ->and((new AttributeCoverage(app(SqlValidator::class), recordingProbeExecutor([])))->notes($plan, app(SqlValidator::class)->validate('SELECT sum(revenue) AS total FROM sales'), $result, null, 'ru'))->toBe([]);
});

it('puts the derived-from-name statement into the first line of the answer', function (): void {
    $catalog = new FakeSqlCatalog('2026-12-10', true, '2026-09-07');
    $plan = new SqlPlan('Бренды.', 'SELECT 1 FROM sales', ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'], [], [], [
        ['name' => 'brand_name', 'source' => null, 'kind' => 'label', 'title' => 'Бренд'],
        ['name' => 'total_revenue', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка'],
    ], null, null);
    $result = new SqlResult(['brand_name', 'total_revenue'], ['String', 'Float64'], [['brand_name' => 'Fanta', 'total_revenue' => '100'], ['brand_name' => 'не определён', 'total_revenue' => '20']], 0.1, false);
    $validated = new ValidatedSql('SELECT 1 LIMIT 200', ['sales', 'products'], ['sales' => ['revenue'], 'products' => ['brand', 'volume_l']], 200);
    $run = new SqlRun($plan, $validated, $result, notes: ['Признак «бренд» определён у 412 из 450 наименований (91,6 %).']);

    $answer = (new SqlAnswerComposer(new ScriptedLlm(['Fanta — 100 сомони, не определён — 20 сомони.']), $catalog))->compose('бренды газированных напитков', $run, (new ColumnMeanings($catalog))->resolve($plan, $result, $validated), 'ru');

    expect($answer->content)->toStartWith('Выделено из названия товара (отдельных полей в данных нет): бренд, объём.')
        ->and($answer->content)->toContain('не определён — 20', 'определён у 412 из 450');
});

function recordingProbeExecutor(array $results): SqlExecutor
{
    return new class($results) implements SqlExecutor
    {
        /** @var list<string> */
        public array $seen = [];

        public function __construct(private array $results) {}

        public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
        {
            $this->seen[] = $sql->sql;

            return array_shift($this->results) ?? throw new LogicException('Нет заготовленного результата.');
        }
    };
}

it('counts the coverage without the models own condition on the attribute, which would make it always complete', function (): void {
    $sql = "SELECT p.brand AS brand_name, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s INNER JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.category IN ('Колы') AND p.brand_known = 1 GROUP BY p.brand ORDER BY total_revenue DESC LIMIT 5";
    $validated = app(SqlValidator::class)->validate($sql);
    $row = FakeSqlExecutor::result(['names_total', 'value_total', 'names_known_0', 'value_known_0'], ['UInt64', 'Float64', 'UInt64', 'Float64'], [['names_total' => 50, 'value_total' => 1000, 'names_known_0' => 45, 'value_known_0' => 900]]);
    $executor = recordingProbeExecutor([$row]);
    $plan = new SqlPlan('Бренды.', $sql, null, [], [], [], null, null);
    $result = new SqlResult(['brand_name'], ['String'], [['brand_name' => 'Fanta']], 0.1, false);

    $notes = (new AttributeCoverage(app(SqlValidator::class), $executor))->notes($plan, $validated, $result, null, 'ru');

    expect($notes[0])->toContain('определён у 45 из 50')
        ->and($executor->seen[0])->toContain("s.category IN ( 'Колы' )", "s.date >= '2026-11-01'")
        ->and(substr($executor->seen[0], (int) strpos($executor->seen[0], 'WHERE')))->not->toContain('p.brand_known');
});
