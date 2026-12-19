<?php

declare(strict_types=1);

namespace Tests\Support\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SemanticCatalog;

/**
 * Каталог представлений для тестов: «sales» с деньгами, количеством и маржой, «stock» без даты.
 */
final class FakeSqlCatalog implements SemanticCatalog
{
    public function __construct(
        public ?string $salesLast = '2026-12-18',
        public bool $salesLastComplete = true,
    ) {}

    public function promptText(): string
    {
        return "sales — продажи по строкам чеков: date, store, product, revenue (сомони), quantity (шт или кг), margin (только где cost_known)\nstock — остатки на момент выгрузки: store, product, quantity";
    }

    public function viewNames(): array
    {
        return ['sales', 'stock'];
    }

    public function columnsOf(string $view): array
    {
        return match ($view) {
            'sales' => ['date', 'store', 'product', 'revenue', 'quantity', 'margin', 'cost_known'],
            'stock' => ['store', 'product', 'quantity'],
            default => [],
        };
    }

    public function withClause(array $views, ?AccessScope $scope): string
    {
        return '';
    }

    public function caveatsFor(array $columnsByView): array
    {
        return in_array('margin', $columnsByView['sales'] ?? [], true)
            ? ['Маржа посчитана только по строкам, где известна себестоимость.']
            : [];
    }

    public function measureInfo(string $view, string $column): array
    {
        return match ($column) {
            'revenue', 'margin' => ['currency' => 'сомони', 'unit' => null],
            'quantity' => ['currency' => null, 'unit' => 'шт'],
            default => ['currency' => null, 'unit' => null],
        };
    }

    public function dataWindow(string $view): array
    {
        return $view === 'sales'
            ? ['last_date' => $this->salesLast, 'last_day_complete' => $this->salesLastComplete]
            : ['last_date' => null, 'last_day_complete' => true];
    }
}
