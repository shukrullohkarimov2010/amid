<?php

declare(strict_types=1);

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\StoreDirectoryTool;
use App\Support\PlaceMatcher;
use Illuminate\Support\Facades\Cache;

/**
 * Справочник магазинов: тип «все» не сводится к формату центра из текста, итоги справочника
 * называются всегда, а выборка умеет фильтр по дате открытия.
 *
 * Эталон живой витрины: 38 точек = 36 магазинов + 2 распределительных центра;
 * открытых с 2020 года среди магазинов — 16. Здесь та же логика на малом справочнике.
 */

/**
 * @return list<array<string, mixed>>
 */
function directoryScopeStores(): array
{
    $row = static fn (string $code, string $name, string $city, string $format, ?string $opened, bool $center = false): array => [
        'code' => $code, 'name' => $name, 'city' => $city, 'format' => $format,
        'area_m2' => 1000, 'opened' => $opened, 'is_distribution_center' => $center ? 1 : 0,
    ];

    return [
        $row('S1', 'Гипермаркет Москва Северный', 'Москва', 'Гипермаркет', '2017-04-26'),
        $row('S2', 'Супермаркет Москва Заречный', 'Москва', 'Супермаркет', '2020-01-01'),
        $row('S3', 'Экспресс Москва Парковый', 'Москва', 'Экспресс', '2023-06-07'),
        $row('S4', 'Гипермаркет Омск Северный', 'Омск', 'Гипермаркет', null),
        $row('S5', 'Супермаркет Омск Южный', 'Омск', 'Супермаркет', '2019-12-31'),
        $row('DC1', 'РЦ Центральный', 'Домодедово', 'Распределительный центр', '2012-05-01', true),
        $row('DC2', 'РЦ Северный', 'Омск', 'Распределительный центр', '2021-03-03', true),
    ];
}

/**
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function directoryScopeCall(array $arguments): array
{
    Cache::flush();

    $warehouse = new class extends ClickHouseService
    {
        public function __construct() {}

        public function readQuery(string $query): array
        {
            return str_contains($query, '.stores') ? directoryScopeStores() : [];
        }
    };

    $schema = new AnalyticsSchema;
    $tool = new StoreDirectoryTool(
        $schema,
        new QueryCompiler($schema),
        new PeriodResolver,
        $warehouse,
        new DataFreshnessProbe($warehouse, $schema),
    );

    $result = $tool->execute(['action' => 'list'] + $arguments);

    expect($result['success'])->toBeTrue((string) ($result['error'] ?? ''));

    return $result['data'];
}

test('kind all with the words "распределительных центров" counts every point of the directory', function (): void {
    $data = directoryScopeCall([
        'kind' => 'all',
        'question' => 'сколько у нас магазинов и сколько распределительных центров',
    ]);

    expect($data['count'])->toBe(7)
        ->and($data['scope']['kind'])->toBe('all')
        ->and($data['scope']['formats'])->toBe([]);
});

test('kind stores ignores the format of distribution centers named in the text', function (): void {
    $data = directoryScopeCall([
        'kind' => 'stores',
        'question' => 'сколько магазинов, не считая распределительных центров',
    ]);

    expect($data['count'])->toBe(5)
        ->and($data['scope']['formats'])->toBe([]);
});

test('without an explicit kind the center format named in the text still means the centers', function (): void {
    $data = directoryScopeCall(['question' => 'покажи распределительные центры']);

    expect($data['scope']['kind'])->toBe('distribution_centers')
        ->and($data['count'])->toBe(2);
});

test('the instrumental case of the center format is recognised as the format', function (): void {
    $data = directoryScopeCall(['question' => 'что с распределительными центрами']);

    expect($data['scope']['formats'])->toBe(['Распределительный центр'])
        ->and($data['scope']['kind'])->toBe('distribution_centers')
        ->and($data['count'])->toBe(2);
});

test('place matcher takes the instrumental and feminine endings', function (string $name, string $question): void {
    expect(PlaceMatcher::mentions(PlaceMatcher::tokens($question), $name))->toBeTrue();
})->with([
    'творительный множественного' => ['Распределительный центр', 'с распределительными центрами'],
    'творительный на -ими' => ['Большой магазин', 'с большими магазинами'],
    'женский на -ая' => ['Северный', 'северная'],
    'женский на -ую' => ['Северный', 'в северную'],
]);

test('directory totals are always present and cover the whole directory', function (): void {
    $data = directoryScopeCall(['question' => 'сколько у нас магазинов']);

    expect($data['directory_totals'])->toBe(['stores' => 5, 'distribution_centers' => 2, 'total' => 7])
        ->and($data['conclusion'])->toContain('5 магазинов')
        ->toContain('2 распределительных центров')
        ->toContain('всего 7');
});

test('directory totals do not shrink under a city or a format filter', function (): void {
    $byCity = directoryScopeCall(['question' => 'магазины в Омске']);
    $byFormat = directoryScopeCall(['question' => 'сколько гипермаркетов']);

    expect($byCity['count'])->toBe(2)
        ->and($byCity['directory_totals'])->toBe(['stores' => 5, 'distribution_centers' => 2, 'total' => 7])
        ->and($byFormat['count'])->toBe(2)
        ->and($byFormat['directory_totals'])->toBe(['stores' => 5, 'distribution_centers' => 2, 'total' => 7]);
});

test('directory totals are given even when nothing matches the conditions', function (): void {
    $data = directoryScopeCall(['question' => 'магазины', 'opened_from' => '2030-01-01']);

    expect($data['found'])->toBeFalse()
        ->and($data['directory_totals'])->toBe(['stores' => 5, 'distribution_centers' => 2, 'total' => 7])
        ->and($data['conclusion'])->toContain('назови оба числа');
});

test('opened_from keeps the points opened on or after the date and drops the undated ones', function (): void {
    $data = directoryScopeCall(['question' => 'магазины', 'opened_from' => '2020-01-01']);

    expect($data['count'])->toBe(2)
        ->and(array_column($data['stores'], 'code'))->toEqualCanonicalizing(['S2', 'S3'])
        ->and($data['scope']['opened_from'])->toBe('2020-01-01');
});

test('opened_to is inclusive and the undated point stays out', function (): void {
    $data = directoryScopeCall(['question' => 'магазины', 'opened_to' => '2019-12-31']);

    expect(array_column($data['stores'], 'code'))->toEqualCanonicalizing(['S1', 'S5'])
        ->and($data['scope']['opened_to'])->toBe('2019-12-31');
});

test('opened_from and opened_to together make a range and the centers stay out of stores', function (): void {
    $range = directoryScopeCall(['question' => 'магазины', 'opened_from' => '2019-01-01', 'opened_to' => '2020-12-31']);
    $withCenters = directoryScopeCall(['kind' => 'all', 'question' => 'всё', 'opened_from' => '2020-01-01']);

    expect(array_column($range['stores'], 'code'))->toEqualCanonicalizing(['S2', 'S5'])
        ->and(array_column($withCenters['stores'], 'code'))->toEqualCanonicalizing(['S2', 'S3', 'DC2']);
});

test('a malformed date is ignored instead of filtering', function (): void {
    $data = directoryScopeCall(['question' => 'магазины', 'opened_from' => '2020-13-45']);

    expect($data['count'])->toBe(5)
        ->and($data['scope'])->not->toHaveKey('opened_from');
});

test('the tool schema describes opened_from and opened_to', function (): void {
    $schema = new AnalyticsSchema;
    $warehouse = new class extends ClickHouseService
    {
        public function __construct() {}
    };
    $tool = new StoreDirectoryTool($schema, new QueryCompiler($schema), new PeriodResolver, $warehouse, new DataFreshnessProbe($warehouse, $schema));

    $properties = $tool->definition()->inputSchema['properties'];

    expect($properties['opened_from']['type'])->toBe('string')
        ->and($properties['opened_from']['description'])->toContain('ГГГГ-ММ-ДД')
        ->and($properties['opened_to']['type'])->toBe('string');
});
