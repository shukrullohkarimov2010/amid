<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Движения товара: сколько пришло и ушло по дням, магазинам и видам документов.
 *
 * Названий видов в источнике нет, только код. Смысл кодов установлен сверкой с уже известными таблицами витрины по дню,
 * магазину и артикулу (продажи, закупки, возвраты, перемещения, оприходования), приёмка на РЦС1 — по итогам закупок этого
 * склада, сборка — по составу (сладости уходят, подарочные наборы приходят); что не сверено, названо прочим.
 */
final class StockMovementsView extends ViewSpec
{
    use CommonColumns;

    /** @var array<string, string> код вида документа 1С => смысл */
    private const KINDS = [
        '00000179' => 'продажа',
        '00000189' => 'поступление от поставщика',
        '00000180' => 'перемещение',
        '0000016F' => 'внутри магазина',
        '0000016B' => 'оприходование излишков',
        '00000148' => 'возврат от покупателя',
        '00000149' => 'возврат поставщику',
        '0000018E' => 'приёмка на РЦС1',
        '00000197' => 'сборка и фасовка',
    ];

    public function name(): string
    {
        return 'stock_movements';
    }

    public function title(): string
    {
        return 'Движения товара (пришло и ушло)';
    }

    public function description(): string
    {
        return 'Все движения товара: received — пришло, issued — ушло, document_kind — почему: '.implode(', ', array_map(static fn (string $kind): string => "'{$kind}'", self::kinds())).'. '
            .'Нужна для вопросов «сколько всего пришло и ушло», «куда делся товар», «движение товара X». «внутри магазина» — перекладывание (приход равен расходу): '
            .'из оборота исключай, но для всех движений регистра включай в приход и расход. Это количество, без денег, и НЕ остаток (остаток — stock). Об одной причине отвечай её таблицей: продажи — sales, закупки — purchases, списания — writeoffs. '
            .'Количество бери из *_pcs и *_kg.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата движения'),
            ...$this->storeColumnsFor(),
            ...$this->goodsColumns(),
            new Column('document_kind', 'String', 'причина движения (список значений — в описании)'),
            new Column('received', 'Float64', 'пришло (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('issued', 'Float64', 'ушло (штуки ИЛИ килограммы), только с GROUP BY unit'),
            new Column('received_pcs', 'Float64', 'пришло штучных товаров', 'шт'),
            new Column('received_kg', 'Float64', 'пришло весовых товаров', 'кг'),
            new Column('issued_pcs', 'Float64', 'ушло штучных товаров', 'шт'),
            new Column('issued_kg', 'Float64', 'ушло весовых товаров', 'кг'),
        ];
    }

    public function sourceTable(): string
    {
        return 'stock_movements';
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Движения товара загружены за ограниченный период. Это количество, а не деньги и не остаток.'];

        if (in_array('document_kind', $usedColumns, true)) {
            $notes[] = 'Вид «прочее» — документы, названия которых в учёте не расшифрованы. Закупки на склады в движениях видны не полностью: их объём точнее в закупках.';
        }

        return $notes;
    }

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return [...array_values(self::KINDS), 'списание', 'прочее'];
    }

    protected function select(string $where): string
    {
        $kind = "multiIf(t.document_type = 'Списание товаров', 'списание'";

        foreach (self::KINDS as $code => $meaning) {
            $kind .= ", endsWith(t.document_type, ' {$code}'), '{$meaning}'";
        }

        return 'SELECT date, store, store_number, sku, product_name, category, unit, document_kind, received, issued, '
            ."if(unit = 'шт', received, 0) AS received_pcs, if(unit = 'кг', received, 0) AS received_kg, "
            ."if(unit = 'шт', issued, 0) AS issued_pcs, if(unit = 'кг', issued, 0) AS issued_kg "
            .'FROM (SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            .'t.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit, '
            .$kind.", 'прочее') AS document_kind, t.received AS received, t.issued AS issued "
            .'FROM '.Fragments::table('stock_movements')." AS t WHERE {$where})";
    }
}
