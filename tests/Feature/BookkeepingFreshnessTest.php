<?php

declare(strict_types=1);

use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * Оплаты с расчётного счёта ходят по своим датам: бухгалтерская база заполняется с отставанием и кончается 30 ноября, когда чеки
 * уже загружены по 4 декабря. Вопрос «сколько заплатили в декабре» отвечался нулём («Итог: 0,00») без единой оговорки:
 * свежесть считалась по продажам. Ноль оплат и отсутствие данных — разные утверждения.
 */

beforeEach(function (): void {
    Cache::flush();

    Cache::put('analytics:data-freshness', [
        'sales_first_date' => '2026-09-06',
        'sales_last_date' => '2026-12-04',
        'sales_rows' => 100,
        'stock_updated_at' => null,
        'stock_balance_date' => null,
        'lag_days' => 0,
        'checked_at' => '2026-12-04 10:00:00',
        'available' => true,
    ], 300);

    Cache::put('analytics:table-range:supplier_payments', ['first' => '2026-09-07', 'last' => '2026-11-30'], 300);
    Cache::put('analytics:table-range:ledger', ['first' => '2026-09-05', 'last' => '2026-12-09'], 300);

    $this->queries = [];

    Http::fake(function (Request $request) {
        $body = $request->body();
        $this->queries[] = $body;

        $rows = match (true) {
            str_contains($body, 'FROM analytics.supplier_payments') => [['m_paid_amount' => 7268041.11, 'm_documents_count' => 65]],
            str_contains($body, 'FROM analytics.ledger') => [['m_ledger_amount' => 1013108624.2]],
            str_contains($body, 'FROM analytics.contracts') => [['m_avg_payment_term_days' => null, 'm_terms_set_count' => 0, 'm_contracts_count' => 7415]],
            default => [],
        };

        return Http::response(implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        )));
    });
});

it('does not answer zero payments for days the accounting base has not reached, and shows the last loaded month instead', function (): void {
    $data = app(PivotQueryTool::class)->execute([
        'table' => 'supplier_payments',
        'measures' => ['paid_amount', 'documents_count'],
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-04',
    ])['data'];

    expect($data['no_data_for_period'])->toBeTrue()
        ->and($data)->not->toHaveKey('totals')
        ->and($data['data_last_available_date'])->toBe('2026-11-30')
        ->and($data['period_warning'])->toContain('2026-11-30')
        ->and($data['answer_guidance'])->toContain('оплат не было')->not->toContain('продаж')
        ->and($data['latest_loaded_period']['end'])->toBe('2026-11-30')
        ->and($data['latest_loaded_period']['rows'][0]['paid_amount'])->toBe(7268041.11);
});

it('answers a payments period inside the loaded part as usual, without a warning', function (): void {
    $data = app(PivotQueryTool::class)->execute([
        'table' => 'supplier_payments',
        'measures' => ['paid_amount'],
        'period_start' => '2026-10-01',
        'period_end' => '2026-10-31',
    ])['data'];

    expect($data)->not->toHaveKey('no_data_for_period')
        ->and($data['period_warning'])->toBeNull()
        ->and($data['data_last_available_date'])->toBe('2026-11-30');
});

it('measures the ledger by its own last date, which is later than the checks', function (): void {
    $data = app(PivotQueryTool::class)->execute([
        'table' => 'ledger',
        'measures' => ['ledger_amount'],
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ])['data'];

    expect($data['data_last_available_date'])->toBe('2026-12-09');
});

it('gives no average payment term as a number when no contract has one', function (): void {
    $data = app(PivotQueryTool::class)->execute([
        'table' => 'contracts',
        'measures' => ['avg_payment_term_days', 'terms_set_count', 'contracts_count'],
    ])['data'];

    expect($data['rows'][0]['avg_payment_term_days'])->toBeNull()
        ->and($data['rows'][0]['terms_set_count'])->toBe(0.0)
        ->and($data['rows'][0]['contracts_count'])->toBe(7415.0)
        ->and(implode(' ', $this->queries))->toContain('countIf(payment_term_set = 1) = 0');
});
