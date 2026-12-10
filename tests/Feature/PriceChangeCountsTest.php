<?php

declare(strict_types=1);

use App\Services\Tools\PriceChangeTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * «Сколько товаров подорожало в ноябре» отвечалось самым подорожавшим товаром: числа позиций, выросших в цене, в результате не было.
 * Теперь число подорожавших, подешевевших и не изменившихся посчитано инструментом и стоит в первой фразе вывода.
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

    Http::fake(function (Request $request) {
        $now = str_contains($request->body(), "'2026-11-01'");

        // Цена позиции — выручка, делённая на количество; в каждом периоде продано по десять штук.
        $rows = $now
            ? [['sku' => 'A', 'title' => 'Рис', 'sold_revenue' => 120, 'sold_quantity' => 10],
                ['sku' => 'B', 'title' => 'Мука', 'sold_revenue' => 80, 'sold_quantity' => 10],
                ['sku' => 'C', 'title' => 'Соль', 'sold_revenue' => 50, 'sold_quantity' => 10],
                ['sku' => 'D', 'title' => 'Чай', 'sold_revenue' => 240, 'sold_quantity' => 10],
                ['sku' => 'E', 'title' => 'Картофель кг', 'sold_revenue' => 200, 'sold_quantity' => 80.008]]
            : [['sku' => 'A', 'title' => 'Рис', 'sold_revenue' => 100, 'sold_quantity' => 10],
                ['sku' => 'B', 'title' => 'Мука', 'sold_revenue' => 100, 'sold_quantity' => 10],
                ['sku' => 'C', 'title' => 'Соль', 'sold_revenue' => 50, 'sold_quantity' => 10],
                ['sku' => 'D', 'title' => 'Чай', 'sold_revenue' => 200, 'sold_quantity' => 10],
                ['sku' => 'E', 'title' => 'Картофель кг', 'sold_revenue' => 100, 'sold_quantity' => 40.004]];

        return Http::response(implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        )));
    });
});

it('counts how many products rose, fell and stayed the same, and says it first', function (): void {
    $result = app(PriceChangeTool::class)->execute([
        'direction' => 'up',
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ]);

    $data = $result['data'];

    // Картофель продан по весу с той же ценой за килограмм: округление количества до сотых не должно сделать его «подешевевшим».
    expect($data['compared'])->toBe(5)
        ->and($data['risen_count'])->toBe(2)
        ->and($data['fallen_count'])->toBe(1)
        ->and($data['unchanged_count'])->toBe(2)
        ->and($data['conclusion'])->toStartWith('Сравнено 5 позиций: подорожало 2, подешевело 1, без изменения 2.');
});

it('counts the products that rose or fell by more than the asked percent', function (): void {
    $data = app(PriceChangeTool::class)->execute([
        'direction' => 'up',
        'min_change_percent' => 10,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ])['data'];

    // Рис и Чай подорожали на 20%, Мука подешевела на 20%; соль и картофель не менялись.
    expect($data['threshold'])->toBe(['min_change_percent' => 10.0, 'risen_count' => 2, 'fallen_count' => 1])
        ->and($data['conclusion'])->toStartWith('Подорожало больше чем на 10%: 2 позиций, подешевело больше чем на 10%: 1 (из 5 сравнённых).');

    $strict = app(PriceChangeTool::class)->execute([
        'direction' => 'up',
        'min_change_percent' => 25,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ])['data'];

    expect($strict['threshold']['risen_count'])->toBe(0)
        ->and($strict['threshold']['fallen_count'])->toBe(0);
});
