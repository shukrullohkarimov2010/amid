<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Излишки и недостачи после пересчётов, которые ещё не оформлены документами. Приход регистра — выявленный излишек или
 * списанная недостача, расход — выявленная недостача или оприходованный излишек.
 */
final class PendingDifferencesView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'pending_differences';
    }

    public function title(): string
    {
        return 'Неоформленные излишки и недостачи';
    }

    public function description(): string
    {
        return 'Что после пересчёта ещё не оформлено оприходованием или списанием. Сложи quantity по товару и магазину за весь загруженный период: '
            .'плюс — излишек ждёт оприходования, минус — недостача ждёт списания, ноль — всё оформлено. Отдельные строки смысла не имеют, поэтому сначала '
            .'round(sum(quantity), 3) с GROUP BY store, sku, unit, и только потом считай плюсы и минусы раздельно. Только количество, сумм нет. Выявленное в деньгах — recounts.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата движения'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            ...$this->quantityColumns('разница (плюс — излишек, минус — недостача)'),
        ];
    }

    public function sourceTable(): string
    {
        return 'pending_surplus_shortage';
    }

    public function caveats(array $usedColumns): array
    {
        return ['Неоформленные разницы посчитаны по движениям с начала загруженного периода: что осталось неоформленным раньше, в данных не видно.'];
    }

    protected function select(string $where): string
    {
        return 'SELECT date, store, store_number, sku, product_name, category, unit, quantity, '.$this->quantitySplitSql().' '
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            ."if(t.movement = 'Приход', t.to_acts, -t.to_acts) AS quantity "
            .'FROM '.Fragments::table('pending_surplus_shortage')." AS t WHERE {$where})";
    }
}
