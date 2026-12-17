<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\Services\Data\ClickHouseService;

final class CategoryProducts
{
    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly ClickHouseService $warehouse,
        private readonly AnalyticsSchema $schema,
        private readonly QueryCompiler $compiler,
        private readonly PeriodResolver $periods,
    ) {}

    /**
     * @param  array{category:string,source:string,start?:string,end?:string,page?:int,search?:string}  $input
     * @param  list<array<string,mixed>>  $filters
     * @return array{total:int,page:int,size:int,items:list<array<string,mixed>>}
     */
    public function page(array $input, array $filters = []): array
    {
        $table = $input['source'];
        $page = (int) ($input['page'] ?? 1);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE;
        $period = isset($input['start']) ? $this->periods->resolve(null, $input['start'], $input['end']) : null;
        $category = SqlEscaper::literal($input['category']);
        $selection = array_map(fn (array $filter): AnalyticsFilter => AnalyticsFilter::fromArray($filter, $this->schema, $table), $filters);
        $where = $this->compiler->compileWhere($table, $period, $selection);
        $source = $this->schema->qualifiedName($table);
        $catalog = $this->schema->qualifiedName('nomenclature');
        $catalogWhere = $table === 'nomenclature' ? $where : $this->compiler->compileWhere('nomenclature', null, []);
        $names = "SELECT sku, max(name) AS item_name, max(article) AS item_article, max(unit) AS item_unit
            FROM $catalog WHERE category = $category AND is_folder = 0 AND ($catalogWhere) GROUP BY sku";
        if ($table === 'nomenclature') {
            $products = $names;
        } else {
            $quantity = $this->schema->measureExpression($table, 'quantity');
            $name = $table === 'sales' ? 'argMax(product_name, tuple(date, product_name))' : 'max(product_name)';
            $products = "SELECT sku, sold_name AS item_name, item_article, item_unit, item_quantity FROM (
                SELECT sku, $name AS sold_name, $quantity AS item_quantity
                FROM $source WHERE category = $category AND ($where) GROUP BY sku
            ) AS grouped LEFT JOIN ($names) AS names USING (sku)";
        }
        $search = trim($input['search'] ?? '');
        $condition = '';
        if ($search !== '') {
            $term = SqlEscaper::literal($search);
            $condition = "WHERE positionCaseInsensitiveUTF8(concat(item_name, ' ', sku, ' ', item_article), $term) > 0";
        }
        $items = $this->warehouse->readQuery("SELECT *, count() OVER () AS product_count FROM ($products) $condition
            ORDER BY lowerUTF8(item_name), item_name, sku LIMIT $limit OFFSET $offset");
        $total = (int) ($items[0]['product_count'] ?? 0);
        if ($items === [] && $page > 1) {
            throw new \InvalidArgumentException('Выбранная страница недоступна. Обновите список.');
        }
        $rows = array_map(static fn (array $row): array => [
            'name' => (string) $row['item_name'], 'sku' => (string) $row['sku'],
            'article' => (string) $row['item_article'], 'unit' => (string) $row['item_unit'],
            'quantity' => isset($row['item_quantity']) ? (float) $row['item_quantity'] : null,
        ], $items);

        return ['total' => $total, 'page' => $page, 'size' => $limit, 'items' => $rows];
    }
}
