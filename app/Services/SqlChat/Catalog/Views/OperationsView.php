<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Регистры и справочники 1С, у которых колонки представления повторяют колонки таблицы. Таблицы со скрытым смыслом
 * (поступления в магазины, проводки, смены, пересчёты и другие) описаны отдельными классами рядом.
 */
final class OperationsView extends ViewSpec
{
    use CommonColumns;

    /**
     * Таблица => название, описание, колонки таблицы. `goods` — артикул, товар, категория и единица; `store` — магазин.
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private const VIEWS = [
        'cash_movements' => ['Наличные в кассах магазинов по статьям', 'Приход и расход наличных по регистру розницы: movement и статья cash_flow_item. Остаток кассы не показывает. Повторяет кассовые ордера: с ними не складывать.', ['date', 'store', 'cash_desk', 'movement', 'cash_flow_item', 'amount']],
        'cash_register_money' => ['Деньги в кассовых аппаратах (ККМ)', 'Приход и расход денег по кассовым аппаратам, не остаток и не выручка. Приход и расход показывай раздельно.', ['date', 'cash_register', 'movement', 'amount']],
        'bonus_points' => ['Бонусные баллы по дням', 'Баллы, а не деньги: сколько начислено и сколько к списанию за день. Число карт cards за разные дни не складывать: одна карта считается каждый день заново.', ['date', 'movement', 'accrued', 'to_deduct', 'cards', 'records']],
        'assortment' => ['Ассортимент магазинов (что разрешено продавать и закупать)', 'Последнее решение по каждой паре магазин — товар: sales_allowed и purchases_allowed, 1 — разрешено. date — с какого дня решение действует, период в запросе не нужен. Наличие товара — stock.', ['date', 'store', 'goods', 'purchases_allowed', 'sales_allowed', 'price_type']],
        'assortment_quotas' => ['Квоты ассортимента', 'Сколько позиций категории и марки положено магазину. Сравнивать можно с числом разных sku в assortment.', ['date', 'store', 'category', 'brand', 'quota', 'deviation_percent']],
        'product_segments' => ['Сегменты товаров', 'Какой товар в какой подборке. Один товар может входить в несколько сегментов: товары считай uniqExact(sku).', ['segment', 'goods']],
        'current_prices' => ['Действующие цены товаров', 'Цена товара по магазину или виду цены pricing_object, date — с какого дня действует. Цены не складывать. Прошлые цены — price_history.', ['date', 'pricing_object', 'goods', 'price']],
        'barcodes' => ['Штрихкоды товаров', 'У товара бывает несколько штрихкодов, это текст: ведущие нули сохраняй. Ищи по barcode = \'…\' или по названию товара.', ['barcode', 'goods']],
        'packaging' => ['Упаковки товаров', 'Сколько единиц товара в упаковке (coefficient), её вес и объём. Сравнивай упаковки одного товара, по товарам не складывай.', ['package', 'goods', 'weight', 'coefficient', 'volume']],
        'assembly' => ['Сборка наборов', 'Строка — составляющая набора. produced_quantity повторяется в каждой строке документа: выпуск набора бери any(produced_quantity) по document_id и sku, а не sum. Своей категории у строк нет.', ['date', 'document_id', 'store', 'sku', 'product_name', 'produced_quantity', 'component_sku', 'component_name', 'component_quantity']],
        'transfer_orders' => ['Заказы на перемещение между магазинами', 'Что заказано переместить (план). Перемещено на деле — transfers.', ['date', 'document_id', 'from_store', 'to_store', 'goods', 'quantity']],
        'warehouse_orders' => ['Ордера на перемещение товаров', 'Складские ордера с ценой и суммой. Оформляют те же перемещения, что в transfers: с ними не складывать.', ['date', 'document_id', 'store', 'from_store', 'to_store', 'goods', 'quantity', 'price', 'amount']],
        'store_schedules' => ['График работы магазинов', 'Рабочий ли день у магазина: working_day = 1. Часов открытия нет.', ['date', 'store', 'working_day']],
        'accounting_writeoffs' => ['Списания по бухгалтерии', 'Списания, проведённые в бухгалтерии: сумма в ценах учёта и себестоимость. Общий вопрос о списаниях — writeoffs, с ним не складывать. Названия складов бухгалтерские и могут отличаться от розничных.', ['date', 'document_id', 'store', 'reason', 'goods', 'quantity', 'price', 'amount', 'cost']],
        'vat_sales_book' => ['Книга продаж (НДС)', 'Сумма без НДС и налог по покупателям и кодам операций. Это налоговый учёт, а не выручка магазинов.', ['date', 'buyer', 'operation_code', 'amount_without_vat', 'vat']],
        'accounting_returns' => ['Возвраты товаров по бухгалтерскому регистру', 'Только количество по товарам и дням, без суммы и магазина. Не складывать с accounting_customer_returns. Общий вопрос о возвратах покупателей — customer_returns.', ['date', 'movement', 'goods', 'quantity']],
    ];

    private const TYPES = [
        'date' => 'Date', 'purchases_allowed' => 'UInt8', 'sales_allowed' => 'UInt8', 'working_day' => 'UInt8', 'cards' => 'UInt32', 'records' => 'UInt32',
        'accrued' => 'Float64', 'to_deduct' => 'Float64', 'quota' => 'Float64', 'deviation_percent' => 'Float64', 'price' => 'Float64', 'amount' => 'Float64',
        'cost' => 'Float64', 'vat' => 'Float64', 'amount_without_vat' => 'Float64', 'weight' => 'Float64', 'coefficient' => 'Float64', 'volume' => 'Float64',
        'produced_quantity' => 'Float64', 'component_quantity' => 'Float64',
    ];

    private const LABELS = [
        'date' => 'дата', 'movement' => 'направление: Приход или Расход', 'cash_desk' => 'касса магазина', 'cash_register' => 'кассовый аппарат (ККМ)',
        'cash_flow_item' => 'статья движения денег', 'amount' => 'сумма', 'accrued' => 'начислено баллов', 'to_deduct' => 'баллов к списанию',
        'cards' => 'число карт за день', 'records' => 'число записей', 'purchases_allowed' => '1 — закупать разрешено', 'sales_allowed' => '1 — продавать разрешено',
        'price_type' => 'вид цены', 'category' => 'категория', 'brand' => 'марка', 'quota' => 'сколько позиций положено', 'deviation_percent' => 'допустимое отклонение, процент',
        'segment' => 'сегмент (подборка)', 'pricing_object' => 'магазин или вид цены, для которого действует цена', 'price' => 'цена за единицу', 'barcode' => 'штрихкод',
        'package' => 'название упаковки', 'weight' => 'вес упаковки', 'coefficient' => 'сколько единиц товара в упаковке', 'volume' => 'объём упаковки',
        'document_id' => 'номер документа', 'sku' => 'артикул набора', 'product_name' => 'набор', 'produced_quantity' => 'сколько наборов собрано по документу',
        'component_sku' => 'артикул составляющей', 'component_name' => 'составляющая', 'component_quantity' => 'количество составляющей (штуки ИЛИ килограммы): разные товары не складывать',
        'working_day' => '1 — рабочий день', 'reason' => 'причина списания', 'cost' => 'себестоимость списанного', 'buyer' => 'покупатель', 'operation_code' => 'код вида операции',
        'amount_without_vat' => 'сумма без НДС', 'vat' => 'НДС',
    ];

    private const MONEY = ['amount', 'cost', 'price', 'vat', 'amount_without_vat'];

    private const STORES = ['store' => 'warehouse', 'from_store' => 'from_warehouse', 'to_store' => 'to_warehouse'];

    private function __construct(private readonly string $table) {}

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return array_map(static fn (string $table): self => new self($table), array_keys(self::VIEWS));
    }

    public function name(): string
    {
        return $this->table;
    }

    public function sourceTable(): string
    {
        return $this->table;
    }

    public function title(): string
    {
        return self::VIEWS[$this->table][0];
    }

    public function description(): string
    {
        return self::VIEWS[$this->table][1];
    }

    public function sourceDateColumn(): ?string
    {
        return in_array('date', $this->fields(), true) ? 'date' : null;
    }

    public function categoryColumn(): ?string
    {
        return array_intersect(['goods', 'category'], $this->fields()) !== [] ? 'category' : null;
    }

    public function storeColumns(): array
    {
        return array_values(array_intersect_key(self::STORES, array_flip($this->fields())));
    }

    public function columns(): array
    {
        $columns = [];

        foreach ($this->fields() as $field) {
            array_push($columns, ...match ($field) {
                'store' => $this->storeColumnsFor(),
                'from_store' => $this->storeColumnsFor('from_'),
                'to_store' => $this->storeColumnsFor('to_'),
                'goods' => $this->goodsColumns(),
                'quantity' => $this->quantityColumns(),
                'movement' => [new Column($field, 'String', $this->table === 'accounting_returns' ? 'тип документа: Возврат от покупателя или Не определено' : self::LABELS[$field])],
                default => [new Column($field, self::TYPES[$field] ?? 'String', self::LABELS[$field], isMoney: in_array($field, self::MONEY, true))],
            });
        }

        return $columns;
    }

    protected function select(string $where): string
    {
        $columns = [];

        foreach ($this->fields() as $field) {
            $columns[] = match ($field) {
                'store', 'from_store', 'to_store' => Fragments::storeName('t.'.self::STORES[$field])." AS {$field}, ".Fragments::storeNumber('t.'.self::STORES[$field])." AS {$field}_number",
                'goods' => 't.sku AS sku, t.product_name AS product_name, t.category AS category, '.Fragments::unit('t.sku').' AS unit',
                'quantity' => 't.quantity AS quantity, '.$this->quantitySplitSql('t.quantity'),
                default => "t.{$field} AS {$field}",
            };
        }

        return 'SELECT '.implode(', ', $columns).' FROM '.Fragments::table($this->table)." AS t WHERE {$where}";
    }

    /**
     * @return list<string>
     */
    private function fields(): array
    {
        return self::VIEWS[$this->table][2];
    }
}
