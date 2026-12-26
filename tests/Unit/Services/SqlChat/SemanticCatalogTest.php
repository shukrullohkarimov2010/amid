<?php

declare(strict_types=1);

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\SqlAccessDeniedException;
use Tests\TestCase;

uses(TestCase::class);

it('explains differences between accounting sources without technical column names', function (): void {
    $notes = app(SemanticCatalog::class)->caveatsFor(['stock' => ['quantity'], 'purchases' => ['amount'], 'supplier_receipts' => ['amount']]);
    expect(implode(' ', $notes))->toContain('накладным', 'остаток')->not->toContain('quantity_real', 'supplier_receipts', '(purchases)');
});

/**
 * Каталог представлений без витрины: состав, колонки, права роли в определениях, оговорки и единицы.
 */
it('describes every view with columns, money in somoni and no rouble sign', function (): void {
    $catalog = app(SemanticCatalog::class);
    $names = $catalog->viewNames();

    expect($names)->toContain('sales', 'checks', 'stock', 'purchases', 'supplier_settlements', 'supplier_receipts', 'transfers', 'writeoffs', 'price_history', 'customer_returns', 'stores', 'products')
        ->and($names)->toHaveCount(count(array_unique($names)));

    foreach ($names as $view) {
        $columns = $catalog->columnsOf($view);
        $definition = $catalog->withClause([$view], null);

        expect($columns)->not->toBeEmpty($view)
            ->and($definition)->toStartWith('WITH '.$view.' AS (')->not->toContain('₽')->not->toContain('analytics_retail');

        foreach ($columns as $column) {
            expect($definition)->toContain($column);
        }
    }

    expect($catalog->columnsOf('missing_view'))->toBe([])->and($catalog->withClause([], null))->toBe('');
});

it('puts the role limits inside every definition and fails closed', function (): void {
    $catalog = app(SemanticCatalog::class);
    $scope = new AccessScope(['Молоко'], ['Магазин Амид- 5 (19 мкр.)']);

    foreach (['sales', 'checks', 'stock', 'stock_coverage', 'purchases', 'supplier_receipts', 'supplier_returns', 'customer_returns', 'writeoffs', 'cost_history',
        'supplier_orders', 'supplier_items', 'store_supplies', 'recounts', 'inventory_counts', 'stock_surpluses', 'pending_differences', 'stock_movements'] as $view) {
        $sql = $catalog->withClause([$view], $scope);

        expect($sql)->toContain("t.category IN ('Молоко')", "t.warehouse IN ('Магазин Амид- 5 (19 мкр.)')");
    }

    expect($catalog->withClause(['stores'], $scope))->toContain("t.name IN ('Магазин Амид- 5 (19 мкр.)')")->not->toContain('t.category')
        ->and($catalog->withClause(['products'], $scope))->toContain("t.category IN ('Молоко')")->not->toContain('t.warehouse')
        ->and($catalog->withClause(['price_history'], $scope))->toContain("t.category IN ('Молоко')")
        ->and($catalog->withClause(['sales'], new AccessScope(categories: [])))->toContain('(1 = 0)')
        ->and($catalog->withClause(['sales'], AccessScope::unrestricted()))->toContain('WHERE 1)')
        ->and($catalog->withClause(['sales'], null))->toContain('WHERE 1)');

    // Без категорий и без магазинов в данных они закрыты при соответствующем ограничении.
    foreach (['supplier_settlements', 'supplier_payments', 'suppliers', 'supplier_contracts', 'card_payments', 'cash_shifts', 'customer_settlements', 'ledger'] as $view) {
        expect(fn () => $catalog->withClause([$view], new AccessScope(categories: ['Молоко'])))->toThrow(SqlAccessDeniedException::class);
    }

    foreach (['supplier_payments', 'suppliers', 'supplier_contracts', 'discount_card_sales', 'ledger'] as $view) {
        expect(fn () => $catalog->withClause([$view], new AccessScope(stores: ['Магазин'])))->toThrow(SqlAccessDeniedException::class);
    }

    expect($catalog->withClause(['supplier_settlements'], new AccessScope(stores: ['Магазин'])))->toContain("t.warehouse IN ('Магазин')")
        ->and($catalog->withClause(['cash_shifts'], new AccessScope(stores: ['Магазин'])))->toContain("t.warehouse IN ('Магазин')")
        // Чужой магазин-отправитель закрыт, как и в перемещениях; у поставки от поставщика отправителя нет.
        ->and($catalog->withClause(['store_supplies'], new AccessScope(stores: ['Магазин'])))->toContain("(t.source_warehouse = '' OR t.source_warehouse IN ('Магазин'))");
});

it('escapes the allowed values so a name cannot break out of the definition', function (): void {
    $sql = app(SemanticCatalog::class)->withClause(['sales'], new AccessScope(["x') OR 1 = 1 --"], ["O'Reilly\\"]));

    expect($sql)->toContain("t.category IN ('x\\') OR 1 = 1 --')")->toContain("t.warehouse IN ('O\\'Reilly\\\\')");
});

it('gives units and currency per view column', function (): void {
    $catalog = app(SemanticCatalog::class);

    expect($catalog->measureInfo('sales', 'revenue'))->toBe(['currency' => 'сомони', 'unit' => null, 'mixed_units' => false])
        ->and($catalog->measureInfo('sales', 'quantity_kg'))->toBe(['currency' => null, 'unit' => 'кг', 'mixed_units' => false])
        ->and($catalog->measureInfo('sales', 'quantity_pcs'))->toBe(['currency' => null, 'unit' => 'шт', 'mixed_units' => false])
        ->and($catalog->measureInfo('sales', 'quantity'))->toBe(['currency' => null, 'unit' => null, 'mixed_units' => true])
        ->and($catalog->measureInfo('supplier_contracts', 'payment_term_days'))->toBe(['currency' => null, 'unit' => 'дн.', 'mixed_units' => false])
        ->and($catalog->measureInfo('sales', 'nonexistent'))->toBe(['currency' => null, 'unit' => null, 'mixed_units' => false])
        ->and($catalog->measureInfo('nonexistent', 'revenue'))->toBe(['currency' => null, 'unit' => null, 'mixed_units' => false]);
});

it('adds short caveats without numbers for the columns that need them', function (): void {
    $catalog = app(SemanticCatalog::class);

    $margin = $catalog->caveatsFor(['sales' => ['margin', 'revenue']]);
    $quantity = $catalog->caveatsFor(['sales' => ['quantity']]);
    $grouped = $catalog->caveatsFor(['sales' => ['quantity', 'unit']]);
    $debt = $catalog->caveatsFor(['supplier_settlements' => ['debt_delta', 'supplier']]);
    $stock = $catalog->caveatsFor(['stock' => ['quantity', 'value_at_price']]);
    $retail = $catalog->caveatsFor(['supplier_returns' => ['retail_amount']]);
    $surplus = $catalog->caveatsFor(['retail_inbound_surplus' => ['amount']]);

    expect(implode(' ', $margin))->toContain('Себестоимость заведена не во всех строках')
        ->and(implode(' ', $retail))->toContain('Нулевая розничная сумма')
        ->and(implode(' ', $surplus))->toContain('аномально большие суммы')
        ->and(implode(' ', $catalog->caveatsFor(['stock_surpluses' => ['amount']])))->toContain('бухгалтерии')
        ->and(implode(' ', $catalog->caveatsFor(['supplier_returns' => ['amount']])))->not->toContain('Нулевая розничная сумма')
        ->and(implode(' ', $quantity))->toContain('штуках')
        ->and(implode(' ', $grouped))->not->toContain('штуках')
        ->and(implode(' ', $debt))->toContain('Остатка долга на дату в данных нет')->toContain('Амид РЦ')
        ->and(implode(' ', $stock))->toContain('условные слои')->toContain('отрицательные');

    foreach ($catalog->viewNames() as $view) {
        foreach ($catalog->caveatsFor([$view => $catalog->columnsOf($view)]) as $caveat) {
            expect(str_replace('1С', '', $caveat))->not->toMatch('/\d/', $view)->and(mb_strlen($caveat))->toBeLessThan(260);
        }
    }
});

it('fits the prompt into the model budget and states the rules', function (): void {
    $text = app(SemanticCatalog::class)->promptText();

    expect(mb_strlen($text))->toBeLessThan(41000)
        ->and($text)->toContain('сомони', "date >= '2026-11-01' AND date < '2026-12-01'", 'cost_known = 0', 'quantity_pcs', 'GROUP BY unit', 'store_number = 5', 'is_virtual_layer', 'debt_delta')
        ->and($text)->not->toContain('₽');
});
