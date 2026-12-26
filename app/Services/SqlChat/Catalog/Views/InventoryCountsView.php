<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\StockCountColumns;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Инвентаризации бухгалтерской базы: часть магазинных пересчётов, проведённая в бухгалтерии.
 */
final class InventoryCountsView extends ViewSpec
{
    use CommonColumns;
    use StockCountColumns;

    public function name(): string
    {
        return 'inventory_counts';
    }

    public function title(): string
    {
        return 'Инвентаризации в бухгалтерии';
    }

    public function description(): string
    {
        return 'Только для инвентаризации бухгалтерии. НЕ складывать с recounts. Общие вопросы о недостачах направляй в recounts.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата документа'),
            new Column('document_id', 'String', 'номер документа'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->countColumns(),
        ];
    }

    public function sourceTable(): string
    {
        return 'inventory_counts';
    }

    public function caveats(array $usedColumns): array
    {
        return ['Инвентаризации загружены за ограниченный период: за его пределами данных нет.',
            'В бухгалтерию попадает только часть пересчётов, проведённых в магазинах.'];
    }

    protected function select(string $where): string
    {
        return $this->countSql('inventory_counts', $where);
    }
}
