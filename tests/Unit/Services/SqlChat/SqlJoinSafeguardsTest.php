<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Catalog\JoinGraph;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\CostProbe;
use App\Services\SqlChat\Diagnostics\EmptyResultDiagnostics;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\JoinCheck;
use App\Services\SqlChat\SqlAccessDeniedException;
use App\Services\SqlChat\SqlAnswerComposer;
use App\Services\SqlChat\SqlExecutionException;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\SqlRun;
use App\Services\SqlChat\SqlRunLoop;
use App\Services\SqlChat\UnsafeSqlException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\SqlChat\FakeSqlCatalog;
use Tests\Support\SqlChat\FakeSqlExecutor;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Соединения между представлениями: граф ключей в подсказке модели, что видит валидатор, контрольная сверка размножения строк,
 * пустое соединение и общее окно данных нескольких представлений. Без витрины: исполнитель заменён заготовленными ответами.
 */
const JOIN_MONTHLY = "SELECT a.month AS month, a.purchase_amount AS purchase_amount, b.return_amount AS return_amount FROM (SELECT toStartOfMonth(date) AS month, sum(amount) AS purchase_amount FROM purchases WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month) AS a LEFT JOIN (SELECT toStartOfMonth(date) AS month, sum(amount) AS return_amount FROM supplier_returns WHERE date >= '2026-09-01' AND date < '2026-12-01' GROUP BY month) AS b ON a.month = b.month";

const JOIN_DIRECT = "SELECT p.supplier AS supplier, sum(p.amount) AS purchase_amount FROM purchases AS p INNER JOIN suppliers AS s ON p.supplier = s.supplier WHERE p.date >= '2026-11-01' AND p.date < '2026-12-01' AND p.category = 'Молоко' GROUP BY supplier";

/**
 * Исполнитель, который запоминает, что ему отправили, и отдаёт заготовленные результаты по очереди.
 */
function recordingExecutor(array $results): SqlExecutor
{
    return new class($results) implements SqlExecutor
    {
        /** @var list<string> */
        public array $seen = [];

        public function __construct(private array $results) {}

        public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
        {
            $this->seen[] = $sql->sql;
            $next = array_shift($this->results) ?? throw new LogicException('Нет заготовленного результата.');

            if ($next instanceof Throwable) {
                throw $next;
            }

            return $next;
        }
    };
}

function countResult(int $rows): SqlResult
{
    return FakeSqlExecutor::result(['rows_count'], ['UInt64'], [['rows_count' => (string) $rows]]);
}

function keysResult(array $values): SqlResult
{
    return FakeSqlExecutor::result(['key_value'], ['String'], array_map(static fn (string $value): array => ['key_value' => $value], $values));
}

it('allows only declared pairs of keys and gives the model the graph', function (): void {
    expect(JoinGraph::allowsPair('sku', 'sku'))->toBeTrue()
        ->and(JoinGraph::allowsPair('month', 'month'))->toBeTrue()
        ->and(JoinGraph::allowsPair('store_number', 'to_store_number'))->toBeTrue()
        ->and(JoinGraph::allowsPair('to_store_number', 'from_store_number'))->toBeTrue()
        ->and(JoinGraph::allowsPair('sku', 'category'))->toBeFalse()
        ->and(JoinGraph::allowsPair('amount', 'amount'))->toBeFalse()
        ->and(JoinGraph::allowsPair('store_number', 'sku'))->toBeFalse()
        ->and(JoinGraph::dimensionKey('products'))->toBe('sku')
        ->and(JoinGraph::dimensionKey('sales'))->toBeNull();

    $text = app(SemanticCatalog::class)->promptText();

    expect($text)->toContain('КЛЮЧИ СОЕДИНЕНИЯ', 'КРАТНОСТЬ', 'GROUP BY ровно по ключам соединения', 'Не больше 3 JOIN');
});

it('hands the validated join to the next stages with the many side marked', function (): void {
    $direct = app(SqlValidator::class)->validate(JOIN_DIRECT);
    $monthly = app(SqlValidator::class)->validate(JOIN_MONTHLY);

    expect($direct->joins)->toBe(1)
        ->and(array_column($direct->joinSources, 'many', 'alias'))->toBe(['p' => true, 's' => false])
        ->and(array_column($direct->joinSources, 'type', 'alias'))->toBe(['p' => 'first', 's' => 'inner'])
        ->and($direct->joinSources[0]['keys'])->toBe(['supplier'])
        ->and($direct->views)->toContain('purchases', 'suppliers')
        ->and($monthly->joins)->toBe(1)
        ->and(array_column($monthly->joinSources, 'many', 'alias'))->toBe(['a' => false, 'b' => false])
        ->and($monthly->views)->toContain('purchases', 'supplier_returns');
});

it('detects that a join multiplied the rows of the many side and strips the other sides conditions from the base count', function (): void {
    $executor = recordingExecutor([countResult(12), countResult(10)]);
    $check = new JoinCheck(app(SqlValidator::class), $executor);

    $result = $check->multiplication(app(SqlValidator::class)->validate(JOIN_DIRECT), null);

    expect($result)->toBe(['joined' => 12, 'base' => 10, 'source' => 'p'])
        ->and($executor->seen)->toHaveCount(2)
        ->and($executor->seen[0])->toContain('INNER JOIN suppliers AS s')
        ->and(substr_count($executor->seen[0], 'WHERE'))->toBe(1)
        ->and($executor->seen[1])->toContain('FROM purchases WHERE')->and($executor->seen[1])->not->toContain('JOIN');
});

it('does not call a join multiplied when the row counts agree or the check cannot run', function (): void {
    $validator = app(SqlValidator::class);
    $joined = $validator->validate(JOIN_DIRECT);

    expect((new JoinCheck($validator, recordingExecutor([countResult(10), countResult(10)])))->multiplication($joined, null))->toBeNull()
        ->and((new JoinCheck($validator, recordingExecutor([countResult(7), countResult(10)])))->multiplication($joined, null))->toBeNull()
        ->and((new JoinCheck($validator, recordingExecutor([new SqlExecutionException('таймаут')])))->multiplication($joined, null))->toBeNull();

    $silent = recordingExecutor([]);
    expect((new JoinCheck($validator, $silent))->multiplication($validator->validate('SELECT sum(revenue) AS total FROM sales'), null))->toBeNull()
        ->and((new JoinCheck($validator, $silent))->multiplication($validator->validate(JOIN_MONTHLY), null))->toBeNull()
        ->and($silent->seen)->toBe([], 'без соединения и без стороны «много» проверка ничего не запускает');
});

it('skips the check where a left join can legitimately add rows to a many side that is not first', function (): void {
    $validator = app(SqlValidator::class);
    $sql = "SELECT pr.category AS category, sum(p.amount) AS purchase_amount FROM products AS pr LEFT JOIN purchases AS p ON pr.sku = p.sku WHERE p.date >= '2026-11-01' GROUP BY category";
    $executor = recordingExecutor([]);

    expect((new JoinCheck($validator, $executor))->multiplication($validator->validate($sql), null))->toBeNull()
        ->and($executor->seen)->toBe([]);
});

/**
 * Цикл ответа с настоящим валидатором: соединение размножает строки (счётчики подменены), модель получает замечание и один раз исправляет запрос.
 */
function joinLoop(array $replies, array $results): array
{
    $llm = new ScriptedLlm($replies);
    $executor = recordingExecutor($results);
    $validator = app(SqlValidator::class);
    // Список категорий — из кеша, чтобы тест не зависел от того, что сейчас лежит в витрине.
    Cache::put('sqlchat.category_names', ['Молоко'], 600);
    $catalog = app(SemanticCatalog::class);
    $loop = new SqlRunLoop(new SqlPlanner($llm), $validator, $executor, $catalog, null, new CostProbe($validator, $executor), new FilterProbes($validator, $executor, $catalog), new JoinCheck($validator, $executor));
    $generator = $loop->run(new SqlPlanRequest('закупки молока по поставщикам за ноябрь', '2026-12-19', 'purchases'), null);

    foreach ($generator as $ignored) {
        // этапы нужны только потоку
    }

    return [$generator->getReturn(), $llm, $executor];
}

function joinPlan(string $sql): string
{
    return (string) json_encode(['interpretation' => 'Закупки молока по поставщикам.', 'sql' => $sql, 'period' => ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026']], JSON_UNESCAPED_UNICODE);
}

it('returns a multiplying join to the model and accepts the aggregated rewrite', function (): void {
    $total = FakeSqlExecutor::result(['supplier', 'purchase_amount'], ['String', 'Float64'], [['supplier' => 'Азизи', 'purchase_amount' => '300']]);
    $rewritten = "SELECT supplier, sum(amount) AS purchase_amount FROM purchases WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category = 'Молоко' GROUP BY supplier";

    [$run, $llm] = joinLoop([joinPlan(JOIN_DIRECT), joinPlan($rewritten)], [$total, countResult(12), countResult(10), $total]);

    expect($run)->toBeInstanceOf(SqlRun::class)
        ->and($run->joinFailure)->toBeNull()
        ->and($run->result)->not->toBeNull()
        ->and($run->problems[0]['kind'])->toBe('join')
        ->and(json_encode($llm->calls[1], JSON_UNESCAPED_UNICODE))->toContain('Соединение размножило строки', 'Сначала агрегируй каждую сторону');
});

it('says it cannot count reliably when the rewrite multiplies the rows again', function (): void {
    $total = FakeSqlExecutor::result(['supplier', 'purchase_amount'], ['String', 'Float64'], [['supplier' => 'Азизи', 'purchase_amount' => '300']]);
    $attempt = [$total, countResult(12), countResult(10)];

    [$run] = joinLoop([joinPlan(JOIN_DIRECT), joinPlan(JOIN_DIRECT), joinPlan(JOIN_DIRECT)], [...$attempt, ...$attempt, ...$attempt]);

    expect($run->joinFailure)->toContain('Соединение размножило строки')
        ->and($run->result)->toBeNull();
});

it('explains an empty join by counting each side and showing key examples', function (): void {
    $validator = app(SqlValidator::class);
    $sql = "SELECT a.supplier AS supplier, a.purchase_amount AS purchase_amount, b.return_amount AS return_amount FROM (SELECT supplier, sum(amount) AS purchase_amount FROM purchases WHERE date >= '2026-11-01' GROUP BY supplier) AS a INNER JOIN (SELECT supplier, sum(amount) AS return_amount FROM supplier_returns WHERE date >= '2026-11-01' GROUP BY supplier) AS b ON a.supplier = b.supplier";
    $executor = recordingExecutor([countResult(0), countResult(5), keysResult(['Азизи', 'Бахор']), countResult(7), keysResult(['Азизи  ', 'Вахдат'])]);
    $empty = new SqlResult(['supplier', 'purchase_amount', 'return_amount'], ['String', 'Float64', 'Float64'], [], 0.01, false);

    $facts = (new EmptyResultDiagnostics($validator, $executor, app(SemanticCatalog::class)))->diagnose($validator->validate($sql), $empty, null);

    expect($facts[0])->toContain('Каждая сторона соединения даёт строки по отдельности', 'подзапрос a: 5', 'подзапрос b: 7', 'ключ записан по-разному')
        ->and(implode(' ', $facts))->toContain('Примеры ключа «supplier» у «подзапрос a»: «Азизи», «Бахор»', 'у «подзапрос b»: «Азизи  », «Вахдат»');
});

it('names the side that gives no rows on its own and stays silent when the join itself has rows', function (): void {
    $validator = app(SqlValidator::class);
    $catalog = app(SemanticCatalog::class);
    $sql = "SELECT p.supplier AS supplier, sum(p.amount) AS purchase_amount FROM purchases AS p INNER JOIN suppliers AS s ON p.supplier = s.supplier WHERE p.date >= '2026-11-01' AND s.code = 'нет такого' GROUP BY supplier";
    $empty = new SqlResult(['supplier', 'purchase_amount'], ['String', 'Float64'], [], 0.01, false);

    $facts = (new EmptyResultDiagnostics($validator, recordingExecutor([countResult(0), countResult(40), keysResult(['Азизи']), countResult(0)]), $catalog))->diagnose($validator->validate($sql), $empty, null);
    $other = (new EmptyResultDiagnostics($validator, recordingExecutor([countResult(3)]), $catalog))->diagnose($validator->validate($sql), $empty, null);

    expect(implode(' ', $facts))->toContain('Источник «', 'сам по себе не даёт строк')
        ->and(implode(' ', $other))->not->toContain('по ключу они не пересекаются');
});

it('takes the shortest data window of the joined views as the common one and names the difference', function (): void {
    Carbon::setTestNow('2026-12-19 10:00:00');
    $catalog = new FakeSqlCatalog('2026-12-10', true, '2026-09-07', ['stock' => ['last_date' => '2026-12-05']]);
    $sql = 'SELECT a.store_number AS store_number, a.revenue_total AS revenue_total, b.stock_quantity AS stock_quantity FROM sales AS a';
    $plan = new SqlPlan('Выручка и остатки.', $sql, ['start' => '2026-11-01', 'end' => '2026-11-30', 'named' => 'ноябрь 2026'], [], [], [
        ['name' => 'store_number', 'source' => null, 'kind' => 'label', 'title' => 'Магазин'],
        ['name' => 'revenue_total', 'source' => 'sales.revenue', 'kind' => 'money', 'title' => 'Выручка'],
    ], null, null);
    $result = new SqlResult(['store_number', 'revenue_total'], ['UInt16', 'Float64'], [['store_number' => 1, 'revenue_total' => '100']], 0.1, false);
    $run = new SqlRun($plan, new ValidatedSql($sql.' LIMIT 200', ['sales', 'stock'], ['sales' => ['revenue'], 'stock' => ['quantity']], 200), $result);
    $composer = new SqlAnswerComposer(new ScriptedLlm(['Магазин 1: выручка 100 сомони.']), $catalog);

    $answer = $composer->compose('выручка и остатки по магазинам', $run, (new ColumnMeanings($catalog))->resolve($plan, $result, $run->validated), 'ru');
    Carbon::setTestNow();

    expect($answer->content)->toContain('Данные загружены не по одну дату', 'по 5 декабря 2026 (самое короткое', 'по 10 декабря 2026');
});

it('keeps the role limits on every view of a join, a union and a subquery', function (string $sql, array $views): void {
    Http::fake(['*' => Http::response(['meta' => [['name' => 'total', 'type' => 'Float64']], 'data' => [['total' => 5]]])]);
    $validated = app(SqlValidator::class)->validate($sql);

    app(SqlExecutor::class)->run($validated, new AccessScope(['Молоко'], ['Магазин Амид-1']));

    expect($validated->views)->toEqualCanonicalizing($views);
    Http::assertSent(function (Request $request) use ($views): bool {
        $body = $request->body();

        return substr_count($body, "t.category IN ('Молоко')") >= count($views)
            && substr_count($body, "t.warehouse IN ('Магазин Амид-1')") >= count($views);
    });
})->with([
    'join of two aggregated subqueries' => ['SELECT sum(a.amount_total) AS total FROM (SELECT supplier, sum(amount) AS amount_total FROM purchases GROUP BY supplier) AS a INNER JOIN (SELECT supplier, sum(amount) AS return_total FROM supplier_returns GROUP BY supplier) AS b ON a.supplier = b.supplier', ['purchases', 'supplier_returns']],
    'union of two views' => ['SELECT sum(amount) AS total FROM (SELECT amount FROM purchases UNION ALL SELECT amount FROM supplier_returns)', ['purchases', 'supplier_returns']],
    'subquery in from' => ['SELECT sum(x.amount_total) AS total FROM (SELECT sum(amount) AS amount_total FROM purchases) AS x', ['purchases']],
]);

it('refuses a join with a view the limited role may not see before anything is sent', function (): void {
    Http::fake(['*' => Http::response(['meta' => [['name' => 'total', 'type' => 'Float64']], 'data' => [['total' => 5]]])]);
    $sql = 'SELECT sum(a.purchase_amount) AS total FROM (SELECT supplier, sum(amount) AS purchase_amount FROM purchases GROUP BY supplier) AS a INNER JOIN (SELECT supplier, sum(payment_amount) AS paid FROM supplier_payments GROUP BY supplier) AS b ON a.supplier = b.supplier';
    $validated = app(SqlValidator::class);

    expect(fn () => app(SqlExecutor::class)->run($validated->validate($sql), new AccessScope(stores: ['Магазин Амид-1'])))
        ->toThrow(SqlAccessDeniedException::class, 'не делятся по магазинам');
    Http::assertNothingSent();
});

it('sends back an alias that repeats a column name of another source before the warehouse reads it as the column', function (string $sql): void {
    expect(fn () => app(SqlValidator::class)->validate($sql))->toThrow(UnsafeSqlException::class, 'совпадает с именем колонки источника');
})->with([
    'dimension column grouped by its own name' => "SELECT p.supplier AS supplier, pr.category AS category, sum(p.amount) AS total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY supplier, category",
    'dimension name grouped by its own name' => "SELECT pr.product_name AS product_name, sum(p.amount) AS total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY product_name",
    'ordered by the repeated name in a grouped query' => "SELECT pr.category AS category, sum(p.amount) AS total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY pr.category ORDER BY category",
    'computed value named like a source column' => 'SELECT a.store_number AS store_number, round(a.revenue_total, 2) AS revenue_total FROM (SELECT store_number, sum(revenue) AS revenue_total FROM sales GROUP BY store_number) AS a INNER JOIN (SELECT store_number, sum(amount) AS purchase_total FROM purchases GROUP BY store_number) AS b ON a.store_number = b.store_number GROUP BY a.store_number, revenue_total',
]);

it('lets through the aliases the warehouse resolves to the same thing', function (string $sql): void {
    expect(app(SqlValidator::class)->validate($sql)->joins)->toBe(1);
})->with([
    'qualified group by' => "SELECT p.supplier AS supplier, pr.category AS category, sum(p.amount) AS total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY p.supplier, pr.category",
    'alias of the first source column' => "SELECT p.supplier AS supplier, sum(p.amount) AS total FROM purchases AS p INNER JOIN suppliers AS s ON p.supplier = s.supplier WHERE p.date >= '2026-11-01' GROUP BY supplier ORDER BY supplier",
    'alias with another name' => "SELECT pr.category AS product_category, sum(p.amount) AS total FROM purchases AS p INNER JOIN products AS pr ON p.sku = pr.sku WHERE p.date >= '2026-11-01' GROUP BY product_category ORDER BY total DESC",
    'repeated name without grouping' => 'SELECT a.month AS month, b.return_amount AS return_amount FROM (SELECT toStartOfMonth(date) AS month, sum(amount) AS purchase_amount FROM purchases GROUP BY month) AS a LEFT JOIN (SELECT toStartOfMonth(date) AS month, sum(amount) AS return_amount FROM supplier_returns GROUP BY month) AS b ON a.month = b.month ORDER BY month',
]);

it('says in how many shops the asked goods were sold when the question names no shop', function (): void {
    $sql = "SELECT s.product_name AS product_title, sum(s.quantity_kg) AS sold_kg, sum(s.quantity_pcs * p.weight_g) AS packed FROM sales AS s LEFT JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND positionCaseInsensitiveUTF8(s.product_name, 'зефир') > 0 GROUP BY product_title";
    $executor = recordingExecutor([FakeSqlExecutor::result([], [], [['probe_store' => 'Амид-4', 'probe_receipts' => '1', 'probe_stores' => '1', 'probe_total' => '1']])]);
    $validator = app(SqlValidator::class);
    $result = FakeSqlExecutor::result(['sold_kg'], ['Float64'], [['sold_kg' => 0.148]]);
    $notes = (new FilterProbes($validator, $executor, app(SemanticCatalog::class)))->notes(SqlPlanner::parse(joinPlan($sql)), $validator->validate($sql), $result, null, 'ru');

    expect($notes)->toBe(['Продавалось только в одном магазине: Амид-4. Чеков: 1.'])
        ->and($executor->seen[0])->toContain("positionCaseInsensitiveUTF8 ( product_name , 'зефир' )", 'GROUP BY probe_store');
});

it('keeps silent about shops for a ranking and for a breakdown by shop', function (string $sql): void {
    $executor = recordingExecutor([]);
    $validator = app(SqlValidator::class);
    $result = FakeSqlExecutor::result(['total'], ['Float64'], [['total' => 1]]);
    $notes = (new FilterProbes($validator, $executor, app(SemanticCatalog::class)))->notes(SqlPlanner::parse(joinPlan($sql)), $validator->validate($sql), $result, null, 'ru');

    expect(implode(' ', $notes))->not->toContain('магазин')
        ->and(implode(' ', $executor->seen))->not->toContain('probe_store');
})->with([
    'ranking that only leaves out bags' => ["SELECT product_name, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND positionCaseInsensitiveUTF8(product_name, 'Пакет') = 0 GROUP BY product_name ORDER BY total DESC LIMIT 5"],
    'already broken down by shop' => ["SELECT store, sum(revenue) AS total FROM sales WHERE date >= '2026-11-01' AND product_name = 'Сыр' GROUP BY store"],
]);
