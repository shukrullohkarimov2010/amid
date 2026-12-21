<?php

declare(strict_types=1);

use App\Services\Analytics\ProductAttributeExtractor;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\SqlChat\AttributeCoverage;
use App\Services\SqlChat\Catalog\ProductNameParts;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\SqlPlan;

/**
 * Признаки из наименования на живой витрине: выражения ClickHouse совпадают с разбором на PHP, а бренды категории и их охват — с
 * независимым расчётом по сырым таблицам. Без витрины тесты пропускаются.
 */
beforeEach(function (): void {
    if (! app(ClickHouseHealthCheck::class)->isAvailable()) {
        $this->markTestSkipped('Витрина недоступна.');
    }
});

function nameRows(string $query): array
{
    return app(ClickHouseService::class)->readQuery($query);
}

/**
 * Категория напитков с наибольшим числом проданных товаров за ноябрь, у наименований которой есть «Газированный напиток».
 */
function beverageCategory(): string
{
    return (string) nameRows("SELECT category FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND positionCaseInsensitiveUTF8(product_name, 'газированный напиток') > 0 GROUP BY category ORDER BY uniqExact(sku) DESC LIMIT 1")[0]['category'];
}

it('reads brand, volume, weight, percent, flavor and package from real names the way the PHP extractor does', function (): void {
    $names = [
        'Газированный напиток RC 1,5л Зелёное Яблоко п/б', 'Газированный напиток Fanta 1,5л апельсин п/б', 'Газированный напиток Sprite 1л п/б',
        'Газированный напиток Сан-Славия Фиеста 1,5л Мохито п/б', 'Газированный напиток Mersi Baku 500мл Лимон п/б', 'Газированный напиток Аль Кавсар 1,5л Дюшес п/б',
        'Столовая вода Ширин 33 5л п/б', 'Молоко «Милава» 2,5% 1л', 'Лимонад "Криница" 1л', 'Сок Добрый 1л Мультифрукт т/п .', 'Молоко Коррект 930мл 3,2%',
        'Вода питьевая Бон Аква 1,5л', 'Сок яблочный 1л', 'Хлеб белый', 'Вода 0,5 л Родник', 'Конфеты Сладкая 200г', "Негазированный напиток A'SU 500мл манго п/б",
        'Газированный напиток Donavi 330мл с витаминами С,В5,В6 с/б', 'Масло Растительное Анко 500мл Подсолнечное РД', 'Йогурт «Тирол» 2,5% 250г',
    ];
    $list = implode(', ', array_map(static fn (string $name): string => "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $name)."'", $names));
    $rows = nameRows('SELECT product_name, '.ProductNameParts::derivedColumns().' FROM (SELECT product_name, '.ProductNameParts::helperColumns()." FROM (SELECT arrayJoin([{$list}]) AS product_name))");
    $extractor = new ProductAttributeExtractor;
    $number = static fn (?string $label): ?float => $label === null ? null : (float) $label;

    expect($rows)->toHaveCount(count($names));

    foreach ($rows as $row) {
        $expected = $extractor->extract($row['product_name']);

        expect($row['brand'])->toBe($expected['brand'] ?? ProductNameParts::UNKNOWN, $row['product_name'])
            ->and($row['volume_l'] === null ? null : (float) $row['volume_l'])->toEqual($number($expected['volume']), $row['product_name'])
            ->and($row['weight_g'] === null ? null : (float) $row['weight_g'])->toEqual($number($expected['weight']), $row['product_name'])
            ->and($row['name_percent'] === null ? null : (float) $row['name_percent'])->toEqual($number($expected['percent']), $row['product_name'])
            ->and($row['flavor'])->toBe($expected['flavour'] ?? ProductNameParts::UNKNOWN, $row['product_name'])
            ->and($row['package'])->toBe($expected['pack'] ?? ProductNameParts::UNKNOWN, $row['product_name']);
    }

    $byName = array_column($rows, 'brand', 'product_name');
    expect($byName['Газированный напиток RC 1,5л Зелёное Яблоко п/б'])->toBe('RC')
        ->and($byName['Газированный напиток Fanta 1,5л апельсин п/б'])->toBe('Fanta')
        ->and($byName['Газированный напиток Sprite 1л п/б'])->toBe('Sprite')
        ->and($byName['Газированный напиток Сан-Славия Фиеста 1,5л Мохито п/б'])->toBe('Сан-Славия Фиеста')
        ->and($byName['Газированный напиток Аль Кавсар 1,5л Дюшес п/б'])->toBe('Аль Кавсар')
        ->and($byName['Газированный напиток Mersi Baku 500мл Лимон п/б'])->toBe('Mersi Baku')
        ->and($byName['Столовая вода Ширин 33 5л п/б'])->toBe('Ширин 33')
        ->and($byName['Молоко «Милава» 2,5% 1л'])->toBe('Милава');
});

it('lists the brands of a category with revenue that match an independent PHP calculation over the raw tables', function (): void {
    $category = beverageCategory();
    $escaped = str_replace("'", "''", $category);

    $result = app(SqlExecutor::class)->run(app(SqlValidator::class)->validate(
        "SELECT ifNull(p.brand, 'не определён') AS brand_name, uniqExact(s.sku) AS names_count, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s LEFT JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.category = '{$escaped}' GROUP BY brand_name ORDER BY total_revenue DESC LIMIT 1000",
    ), null);

    $revenue = array_column(nameRows("SELECT sku, sum(revenue) AS total FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category = '{$escaped}' GROUP BY sku"), 'total', 'sku');
    $skus = implode(',', array_map(static fn (string $sku): string => "'".str_replace("'", "''", $sku)."'", array_keys($revenue)));
    $names = array_column(nameRows("SELECT sku, argMax(name, updated_at) AS name FROM analytics.nomenclature WHERE is_folder = 0 AND sku IN ({$skus}) GROUP BY sku"), 'name', 'sku');
    $extractor = new ProductAttributeExtractor;
    $expected = [];

    foreach ($revenue as $sku => $total) {
        $brand = isset($names[$sku]) ? ($extractor->extract($names[$sku])['brand'] ?? ProductNameParts::UNKNOWN) : ProductNameParts::UNKNOWN;
        $expected[$brand]['revenue'] = ($expected[$brand]['revenue'] ?? 0) + (float) $total;
        $expected[$brand]['names'] = ($expected[$brand]['names'] ?? 0) + 1;
    }

    expect(count($result->rows))->toBe(count($expected))->and(count($expected))->toBeGreaterThan(3);

    foreach ($result->rows as $row) {
        expect($expected)->toHaveKey($row['brand_name'])
            ->and((float) $row['total_revenue'])->toEqualWithDelta(round($expected[$row['brand_name']]['revenue'], 2), 0.02)
            ->and((int) $row['names_count'])->toBe($expected[$row['brand_name']]['names']);
    }

    $known = array_filter($expected, static fn (string $brand): bool => $brand !== ProductNameParts::UNKNOWN, ARRAY_FILTER_USE_KEY);
    $validated = app(SqlValidator::class)->validate("SELECT ifNull(p.brand, 'не определён') AS brand_name, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s LEFT JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.category = '{$escaped}' GROUP BY brand_name");
    $plan = new SqlPlan('Бренды.', $validated->sql, null, [], [], [], null, null);
    $notes = (new AttributeCoverage(app(SqlValidator::class), app(SqlExecutor::class)))->notes($plan, $validated, $result, null, 'ru');
    $knownNames = array_sum(array_column($known, 'names'));
    $share = round(100 * array_sum(array_column($known, 'revenue')) / array_sum(array_column($expected, 'revenue')), 1);

    expect($notes[0])->toContain("определён у {$knownNames} из ".array_sum(array_column($expected, 'names')).' наименований')
        ->and($notes[0])->toContain(str_replace('.', ',', (string) $share));
});

it('reads the pack volume of a category from the names and matches the PHP calculation', function (): void {
    $category = beverageCategory();
    $escaped = str_replace("'", "''", $category);

    $result = app(SqlExecutor::class)->run(app(SqlValidator::class)->validate(
        "SELECT p.volume_l AS pack_volume, round(sum(s.revenue), 2) AS total_revenue FROM sales AS s INNER JOIN products AS p ON s.sku = p.sku WHERE s.date >= '2026-11-01' AND s.date < '2026-12-01' AND s.category = '{$escaped}' AND p.volume_l IS NOT NULL GROUP BY p.volume_l ORDER BY total_revenue DESC LIMIT 1000",
    ), null);

    $revenue = array_column(nameRows("SELECT sku, sum(revenue) AS total FROM analytics.sales WHERE date >= '2026-11-01' AND date < '2026-12-01' AND category = '{$escaped}' GROUP BY sku"), 'total', 'sku');
    $skus = implode(',', array_map(static fn (string $sku): string => "'".str_replace("'", "''", $sku)."'", array_keys($revenue)));
    $names = array_column(nameRows("SELECT sku, argMax(name, updated_at) AS name FROM analytics.nomenclature WHERE is_folder = 0 AND sku IN ({$skus}) GROUP BY sku"), 'name', 'sku');
    $extractor = new ProductAttributeExtractor;
    $expected = [];

    foreach ($revenue as $sku => $total) {
        $volume = isset($names[$sku]) ? $extractor->extract($names[$sku])['volume'] : null;

        if ($volume !== null) {
            $key = (string) (float) $volume;
            $expected[$key] = ($expected[$key] ?? 0) + (float) $total;
        }
    }

    expect(count($result->rows))->toBe(count($expected))->and(count($expected))->toBeGreaterThan(1);

    foreach ($result->rows as $row) {
        expect($expected)->toHaveKey((string) (float) $row['pack_volume'])
            ->and((float) $row['total_revenue'])->toEqualWithDelta(round($expected[(string) (float) $row['pack_volume']], 2), 0.02);
    }
});
