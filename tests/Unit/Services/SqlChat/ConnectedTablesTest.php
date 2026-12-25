<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\SqlChat\AnswerReview;
use App\Services\SqlChat\ColumnMeaning;
use App\Services\SqlChat\ColumnMeanings;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\EntityHints;
use App\Services\SqlChat\NumberCheck;
use App\Services\SqlChat\RefusalReview;
use App\Services\SqlChat\SqlPlan;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlPlanRequest;
use App\Services\SqlChat\UnsafeSqlException;
use App\Services\SqlChat\ViewAccess;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\Support\SqlChat\ScriptedLlm;
use Tests\TestCase;

/**
 * Заказы, пересчёты, движения, смены и бухгалтерия в каталоге чата: единицы, права разделов и подсказки модели.
 */
final class ConnectedTablesTest extends TestCase
{
    #[DataProvider('mixedQuantities')]
    public function test_pieces_and_kilograms_are_never_added_up_in_the_connected_views(string $sql): void
    {
        $this->expectException(UnsafeSqlException::class);
        $this->expectExceptionMessage('Не смешивай кг и штуки');

        app(SqlValidator::class)->validate($sql);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mixedQuantities(): array
    {
        return [
            'заказано' => ['SELECT sum(ordered) AS total FROM supplier_orders'],
            'поступило в разбивке без единицы' => ['SELECT supplier, sum(received) AS total FROM supplier_orders GROUP BY supplier'],
            'ушло' => ["SELECT sumIf(issued, document_kind = 'продажа') AS total FROM stock_movements"],
            'насчитали' => ['SELECT sum(quantity_fact - quantity_book) AS total FROM recounts'],
            'с псевдонимом источника' => ['SELECT sum(o.ordered) AS total FROM supplier_orders AS o'],
        ];
    }

    #[DataProvider('separateQuantities')]
    public function test_quantities_split_by_unit_or_item_are_accepted(string $sql): void
    {
        $this->assertNotSame([], app(SqlValidator::class)->validate($sql)->views);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function separateQuantities(): array
    {
        return [
            'по единице' => ['SELECT unit, sum(ordered) AS total FROM supplier_orders GROUP BY unit'],
            'раздельные колонки' => ['SELECT sum(ordered_pcs) AS pieces, sum(ordered_kg) AS kilos FROM supplier_orders'],
            'по товару с его единицей' => ['SELECT product_name, any(unit) AS item_unit, sum(received) AS total FROM stock_movements GROUP BY product_name'],
            'псевдоним подзапроса с тем же именем' => ['SELECT sum(ordered) AS total FROM (SELECT supplier, sum(ordered_pcs) AS ordered FROM supplier_orders GROUP BY supplier)'],
        ];
    }

    public function test_each_connected_view_belongs_to_its_section(): void
    {
        foreach (['recounts', 'inventory_counts', 'stock_surpluses', 'pending_differences', 'stock_movements'] as $view) {
            $this->assertSame([ViewAccess::WAREHOUSE], ViewAccess::permissionsFor([$view]), $view);
        }

        foreach (['supplier_orders', 'supplier_items', 'cash_shifts', 'customer_settlements'] as $view) {
            $this->assertSame([ViewAccess::ANALYTICS], ViewAccess::permissionsFor([$view]), $view);
        }

        $this->assertSame([ViewAccess::ANALYTICS, ViewAccess::WAREHOUSE], ViewAccess::permissionsFor(['store_supplies']));
        $this->assertSame([ViewAccess::ANALYTICS, ViewAccess::WAREHOUSE], ViewAccess::permissionsFor(['sales', 'recounts', 'products']));
        $this->assertContains('ledger', ViewAccess::ADMIN_VIEWS);
    }

    public function test_the_descriptions_warn_about_the_traps_of_the_source(): void
    {
        $text = app(SemanticCatalog::class)->promptText();

        foreach (['Расходов на доставку и транспорт в данных НЕТ', 'НЕ складывать с recounts', 'общие расходы центра проходят там дважды', 'Кассира, номера кассы, выручки и чеков смены в данных нет'] as $warning) {
            $this->assertStringContainsString($warning, $text);
        }
    }

    /**
     * @param  array<string, array{string|null, string|null, string|null}>  $columns  колонка => [подпись, источник, род]
     * @return array<string, ColumnMeaning>
     */
    private function meaningsOf(string $sql, array $columns, SqlResult $result): array
    {
        $declared = array_map(static fn (string $name, array $c): array => ['name' => $name, 'title' => $c[0], 'source' => $c[1], 'kind' => $c[2]], array_keys($columns), $columns);

        return (new ColumnMeanings(app(SemanticCatalog::class)))->resolve(new SqlPlan('Считаю.', $sql, null, [], [], $declared, null, null), $result, app(SqlValidator::class)->validate($sql));
    }

    public function test_a_quantity_counted_in_one_unit_keeps_that_unit_and_its_numbers_are_confirmed(): void
    {
        $result = new SqlResult(['store', 'shortage_pcs', 'shortage_kg'], ['String', 'Float64', 'Float64'], [['store' => 'Амид-13', 'shortage_pcs' => 100871, 'shortage_kg' => 6956.84]], 0.1, false);
        $meanings = $this->meaningsOf(
            "SELECT store, abs(sumIf(diff, unit = 'шт')) AS shortage_pcs, abs(sumIf(diff, unit = 'кг')) AS shortage_kg FROM (SELECT store, sku, unit, sum(quantity) AS diff FROM pending_differences GROUP BY store, sku, unit) GROUP BY store",
            ['store' => ['Магазин', 'pending_differences.store', 'label'], 'shortage_pcs' => ['Недостача, шт', 'pending_differences.quantity', 'quantity'], 'shortage_kg' => ['Недостача', 'pending_differences.quantity', 'quantity']],
            $result,
        );
        $check = static fn (string $text): array => (new NumberCheck)->check($text, $result, $meanings, 'где больше недостач', 1, 'ru')['bad'];

        $this->assertSame(['шт', 'кг'], [$meanings['shortage_pcs']->unit, $meanings['shortage_kg']->unit]);
        $this->assertFalse($meanings['shortage_pcs']->mixedUnits);
        $this->assertSame([], $check('Первым идёт Амид-13: 100 871 шт и 6 956,84 кг.'));
        $this->assertSame(['100 871'], $check('Первым идёт Амид-13: 100 871 кг.'));
    }

    public function test_a_column_gathered_in_a_subquery_takes_the_unit_from_its_title(): void
    {
        $result = new SqlResult(['total_pcs', 'total_kg'], ['Float64', 'Float64'], [['total_pcs' => 8395767, 'total_kg' => 980696.18]], 0.1, false);
        $meanings = $this->meaningsOf(
            'SELECT sum(p) AS total_pcs, sum(k) AS total_kg FROM (SELECT quantity_pcs AS p, quantity_kg AS k FROM store_supplies)',
            ['total_pcs' => ['Штучный товар, шт', null, 'quantity'], 'total_kg' => ['Весовой товар, кг', null, null]],
            $result,
        );

        $this->assertSame([ColumnMeaning::QUANTITY, 'шт'], [$meanings['total_pcs']->kind, $meanings['total_pcs']->unit]);
        $this->assertSame([ColumnMeaning::QUANTITY, 'кг'], [$meanings['total_kg']->kind, $meanings['total_kg']->unit]);
    }

    public function test_a_unit_in_the_title_is_not_believed_when_the_query_never_counted_in_it(): void
    {
        $result = new SqlResult(['store', 'positions'], ['String', 'UInt64'], [['store' => 'Амид-13', 'positions' => 1055]], 0.1, false);
        $meanings = $this->meaningsOf('SELECT store, count() AS positions FROM pending_differences GROUP BY store', ['positions' => ['Недостача, шт', null, 'quantity']], $result);

        $this->assertNull($meanings['positions']->unit);
    }

    public function test_the_meaning_review_knows_what_the_data_does_not_contain(): void
    {
        config(['chat.sql.review' => true]);
        $llm = new ScriptedLlm(['{"ok": true}']);
        $ledger = app(SemanticCatalog::class)->viewDescription('ledger');

        (new AnswerReview($llm))->complaint(new SqlPlanRequest('Сколько потратили на зарплату?', '2026-12-24', 'каталог'), new SqlPlan('Зарплата.', 'SELECT 1', null, [], [], [], null, null), 'SELECT 1', new SqlResult(['x'], [], [['x' => 1]], 0.01, false), 1, ['ledger — '.$ledger]);

        $this->assertStringContainsString('счёта 69 (страховые взносы) в данных нет', $llm->userOf(0));
        $this->assertStringContainsString('чего по нему в данных нет, не требуй', $llm->userOf(0));
    }

    public function test_a_question_about_a_connected_topic_leads_to_its_view(): void
    {
        $review = app(RefusalReview::class);

        $this->assertContains('recounts', $review->topicViews('какая недостача и какой излишек после пересчёта'));
        $this->assertContains('cash_shifts', $review->topicViews('когда открыли и закрыли кассовые смены'));
        $this->assertContains('ledger', $review->topicViews('бухгалтерские проводки по счетам'));
        $this->assertContains('supplier_orders', $review->topicViews('сколько заказали и сколько недовезли, недопоставка'));
    }

    public function test_the_word_customers_is_not_taken_for_a_supplier_of_that_name(): void
    {
        $words = (new ReflectionClassConstant(EntityHints::class, 'NOT_LOOKED_UP'))->getValue();

        foreach (['покупатели', 'клиенты', 'пересчёт', 'недостача', 'проводки'] as $word) {
            $this->assertNotSame([], array_filter($words, static fn (string $stem): bool => str_starts_with($word, $stem)), $word);
        }

        // Названия товаров и категорий по-прежнему ищутся.
        foreach (['сменные', 'расходные', 'бухгалтерские', 'сахар'] as $word) {
            $this->assertSame([], array_filter($words, static fn (string $stem): bool => str_starts_with($word, $stem)), $word);
        }
    }

    public function test_a_table_missing_from_the_mart_closes_only_its_own_view(): void
    {
        config(['services.clickhouse.readonly_username' => 'reader', 'services.clickhouse.readonly_password' => 'secret']);
        Http::fake(fn (Request $request) => str_contains($request->body(), '.ledger')
            ? Http::response('Code: 60. DB::Exception: Table analytics.ledger does not exist. (UNKNOWN_TABLE)', 404)
            : Http::response('{"last_date":"2026-12-22","first_date":"2026-09-01","complete":1}'));
        $catalog = app(SemanticCatalog::class);

        $this->assertFalse($catalog->dataWindow('ledger')['loaded'] ?? true);
        $this->assertSame('2026-12-22', $catalog->dataWindow('recounts')['last_date']);

        $prompt = app(SqlPlanner::class)->messages(new SqlPlanRequest(question: 'Проводки?', catalogText: 'каталог', today: '2026-12-24', windows: ['ledger' => $catalog->dataWindow('ledger')]))[0]['content'];
        $this->assertStringContainsString('ledger: НЕ ЗАГРУЖЕНО', $prompt);
    }

    public function test_a_broken_mart_is_still_reported_as_an_outage(): void
    {
        config(['services.clickhouse.readonly_username' => 'reader', 'services.clickhouse.readonly_password' => 'secret']);
        Http::fake(fn () => Http::response('Code: 241. DB::Exception: Memory limit exceeded. (MEMORY_LIMIT_EXCEEDED)', 500));

        $this->expectException(DataSourceUnavailableException::class);
        app(SemanticCatalog::class)->dataWindow('ledger');
    }

    public function test_views_with_the_same_data_window_are_named_together(): void
    {
        $window = ['last_date' => '2026-12-22', 'last_day_complete' => true, 'first_date' => '2026-09-01'];
        $request = new SqlPlanRequest(question: 'Сколько продали?', catalogText: 'каталог', today: '2026-12-24', windows: [
            'sales' => ['last_day_complete' => false] + $window, 'recounts' => $window, 'cash_shifts' => $window, 'products' => ['last_date' => null],
        ]);
        $prompt = app(SqlPlanner::class)->messages($request)[0]['content'];

        $this->assertStringContainsString('sales: данные с 2026-09-01 по 2026-12-22 (последний день загружен неполно); recounts, cash_shifts: данные с 2026-09-01 по 2026-12-22; products: без даты', $prompt);
    }
}
