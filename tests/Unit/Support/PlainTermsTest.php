<?php

use App\Services\SqlChat\Catalog\AmidSemanticCatalog;
use App\Services\SqlChat\Catalog\ViewSpec;
use App\Support\Measures;
use App\Support\PlainTerms;
use Tests\TestCase;

uses(TestCase::class);

it('has a Russian title for every column of every data view', function (): void {
    $untitled = [];

    $views = (new ReflectionProperty(AmidSemanticCatalog::class, 'views'))->getValue(app(AmidSemanticCatalog::class));

    foreach (glob(app_path('Services/SqlChat/Catalog/Views/*.php')) as $file) {
        $class = 'App\\Services\\SqlChat\\Catalog\\Views\\'.basename($file, '.php');

        expect(array_filter($views, fn (ViewSpec $view): bool => $view::class === $class))->not->toBeEmpty("{$class} не подключён к каталогу");
    }

    foreach ($views as $view) {
        foreach ($view->columns() as $column) {
            if (Measures::title($column->name) === $column->name) {
                $untitled[] = $view->name().'.'.$column->name;
            }
        }
    }

    expect($untitled)->toBe([]);
});

it('says filters in words, never by column name', function (string $column, string $op, string $value, string $expected): void {
    expect(PlainTerms::condition($column, $op, $value))->toBe($expected);
})->with([
    ['is_shortage', '=', '1', 'только то, чего не хватает'],
    ['is_internal_supplier', '=', '0', 'без внутренних поставок от РЦ'],
    ['is_active', '=', '1', 'только действующие товары'],
    ['has_sales', '=', '0', 'есть продажи: нет'],
    ['store_number', '!=', 'NULL', 'только магазины, без складов'],
    ['store_number', '!=', 'NULL (только магазины, без складов)', 'только магазины, без складов'],
    ['daily_sales', '>', '5', 'продажи в день больше 5'],
    ['days_without_sales', '>=', '30', 'дней без продаж не меньше 30'],
    ['store_kind', '!=', 'склад', 'тип точки кроме: склад'],
    ['last_sale_date', 'is null', '', 'последняя продажа: значения нет'],
    ['hour', '>=', '18', 'час продажи не меньше 18'],
    ['hour', 'is not null', '', 'час продажи: значение есть'],
    ['some_model_alias', '=', '1', 'дополнительное условие: 1'],
]);

it('removes internal names from the answer and keeps the SQL block, links and file names', function (): void {
    $text = "**Как получено.** Отбор: store_number IS NOT NULL, is_shortage = 1.\n\n"
        ."Проверено: отбор — category != Соусы, category contains булоч, brand_known = 1.\n"
        ."отбор — час продажи IS NOT NULL.\n"
        ."Отбор: category IN Сок, Вода; brand NOT IN Амид.\n"
        ."Фильтр по `sku_count` и days_without_sales недоступен.\n"
        ."[Открыть](/chat?from_store=1) файл price_list.xlsx от ivan_petrov@mail.ru\n\n"
        ."```sqlquery\nSELECT store_number FROM sales WHERE is_shortage = 1\n```";

    $clean = PlainTerms::clean($text);

    expect($clean)
        ->toContain('Отбор: только магазины, без складов, только то, чего не хватает.')
        ->toContain('отбор — категория кроме: Соусы, категория содержит: булоч, только товары с определённым брендом.')
        ->toContain('отбор — час продажи: значение есть.')
        ->toContain('Отбор: категория: Сок, Вода; бренд кроме: Амид.')
        ->toContain('Фильтр по артикулов и дней без продаж недоступен.')
        ->toContain('[Открыть](/chat?from_store=1) файл price_list.xlsx от ivan_petrov@mail.ru')
        ->toContain("```sqlquery\nSELECT store_number FROM sales WHERE is_shortage = 1\n```");
});

it('renames raw field names in stored widgets but keeps the data keys and product names', function (): void {
    $meta = PlainTerms::meta([
        'widgets' => [
            ['type' => 'bar', 'title' => 'Данные · confidence', 'datasets' => [['label' => 'confidence', 'data' => [1]], ['label' => 'Calve 400 мл', 'data' => [2]]]],
            ['type' => 'heat-table', 'title' => 'Все показатели', 'columns' => ['label', 'revenue_per_day'], 'column_titles' => ['label' => 'Товар']],
            ['type' => 'kpi', 'title' => 'sales_rows_in_data', 'value' => 5],
        ],
        'chart' => ['datasets' => [['label' => 'margin_per_day']]],
    ]);

    expect($meta['widgets'][0]['datasets'][0])->toBe(['label' => 'confidence', 'data' => [1], 'title' => 'Достоверность'])
        ->and($meta['widgets'][0]['datasets'][1])->not->toHaveKey('title')
        ->and($meta['widgets'][0]['title'])->toBe('Данные · Достоверность')
        ->and($meta['widgets'][1]['column_titles'])->toBe(['label' => 'Товар', 'revenue_per_day' => 'Выручка в день'])
        ->and($meta['widgets'][2]['title'])->toBe('Строк продаж')
        ->and($meta['chart']['datasets'][0]['title'])->toBe('Маржа в день');
});
