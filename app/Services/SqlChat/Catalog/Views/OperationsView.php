<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

final class OperationsView extends ViewSpec
{
    use CommonColumns;

    /** @var array<string, array{string, string, string}> */
    private const VIEWS = [
        'stock_movements' => ['Движения товаров по складам', 'Приход и расход в единицах товара по виду документа. Не суммируй разные единицы.', 'date Date, warehouse String, sku String, product_name String, category String, document_type String, received Float64, issued Float64, lines UInt32'],
        'supplier_orders' => ['Движение заказов поставщикам', 'Регистр, а не строки заказа. Разделяй приход и расход.', 'date Date, warehouse String, supplier String, sku String, product_name String, category String, movement String, quantity Float64'],
        'delivery_cost' => ['Стоимость доставки', 'По магазину и исходному складу.', 'date Date, warehouse String, source_warehouse String, sku String, product_name String, category String, quantity Float64, amount Float64'],
        'supplier_items' => ['Артикулы поставщика', 'Последняя приёмка и цена по товару и магазину.', 'last_receipt_date Date, warehouse String, supplier String, sku String, product_name String, category String, supplier_article String, price Float64'],
        'recounts' => ['Пересчёты', 'Отклонение равно факту минус учёт.', 'date Date, document_id String, warehouse String, sku String, product_name String, category String, quantity_book Float64, quantity_fact Float64, amount_book Float64, amount_fact Float64'],
        'stock_surpluses' => ['Оприходование излишков бухгалтерии', 'Отдельно от розничных документов.', 'date Date, document_id String, warehouse String, sku String, product_name String, category String, quantity Float64, price Float64, amount Float64, retail_amount Float64'],
        'inventory_counts' => ['Инвентаризации', 'Сравни факт с учётом по документу и товару.', 'date Date, document_id String, warehouse String, sku String, product_name String, category String, quantity_fact Float64, quantity_book Float64, price Float64, amount_fact Float64, amount_book Float64'],
        'customer_settlements' => ['Расчёты с покупателями', 'Обороты по направлению, не остаток долга.', 'date Date, warehouse String, movement String, amount Float64, records UInt32'],
        'pending_surplus_shortage' => ['Неоформленные излишки и недостачи', 'Разделяй направления движения.', 'date Date, warehouse String, sku String, product_name String, category String, movement String, to_acts Float64, to_orders Float64'],
        'cash_shifts' => ['Кассовые смены', 'Чеки, фискальные документы и неотправленные документы.', 'date Date, warehouse String, cash_register String, shift_number Float64, opened_at Nullable(DateTime), closed_at Nullable(DateTime), receipts Float64, fiscal_documents Float64, unsent_documents Float64'],
        'cash_movements' => ['Движение наличных по статьям', 'Приход минус расход. Не суммируй с ордерами.', 'date Date, warehouse String, cash_desk String, movement String, cash_flow_item String, amount Float64'],
        'cash_register_money' => ['Деньги касс ККМ', 'Обороты по кассам и направлению, не остаток.', 'date Date, cash_register String, movement String, amount Float64'],
        'bonus_points' => ['Бонусные баллы', 'Баллы, не деньги. Число карт не суммируй по дням.', 'date Date, movement String, accrued Float64, to_deduct Float64, cards UInt32, records UInt32'],
        'assortment' => ['Ассортимент магазинов', 'Флаги разрешения продажи и закупки.', 'date Date, warehouse String, sku String, product_name String, category String, purchases_allowed UInt8, sales_allowed UInt8, price_type String'],
        'assortment_quotas' => ['Квоты ассортимента', 'По магазину, категории и бренду.', 'date Date, warehouse String, category String, brand String, quota Float64, deviation_percent Float64'],
        'product_segments' => ['Сегменты товаров', 'Один товар может входить в несколько сегментов.', 'segment String, sku String, product_name String, category String'],
        'current_prices' => ['Последние цены', 'По объекту ценообразования. Дата установки цены.', 'date Date, pricing_object String, sku String, product_name String, category String, price Float64'],
        'barcodes' => ['Штрихкоды товаров', 'У товара бывает несколько кодов. Сохраняй ведущие нули.', 'barcode String, sku String, product_name String, category String'],
        'packaging' => ['Упаковки товаров', 'Сравнивай коэффициенты внутри товара.', 'package String, sku String, product_name String, category String, weight Float64, coefficient Float64, volume Float64'],
        'assembly' => ['Комплектация', 'Строки комплектующих. Выпуск комплекта не суммируй по компонентам.', 'date Date, document_id String, warehouse String, sku String, product_name String, produced_quantity Float64, component_sku String, component_name String, component_quantity Float64'],
        'transfer_orders' => ['Заказы на перемещение', 'План, фактические перемещения в transfers.', 'date Date, document_id String, from_warehouse String, to_warehouse String, sku String, product_name String, category String, quantity Float64'],
        'warehouse_orders' => ['Складские ордера', 'Ордера отдельно от фактического перемещения.', 'date Date, document_id String, warehouse String, from_warehouse String, to_warehouse String, sku String, product_name String, category String, quantity Float64, price Float64, amount Float64'],
        'store_schedules' => ['График магазинов', 'Рабочий день обозначен единицей.', 'date Date, warehouse String, working_day UInt8'],
        'accounting_writeoffs' => ['Бухгалтерские списания', 'Не складывай со списаниями розницы.', 'date Date, document_id String, warehouse String, reason String, sku String, product_name String, category String, quantity Float64, price Float64, amount Float64, cost Float64'],
        'vat_sales_book' => ['Книга продаж НДС', 'Оборот без НДС и налог раздельно.', 'date Date, buyer String, operation_code String, amount_without_vat Float64, vat Float64'],
        'accounting_returns' => ['Движения возвратов бухгалтерии', 'Количество по направлению движения.', 'date Date, movement String, sku String, product_name String, category String, quantity Float64'],
        'ledger' => ['Бухгалтерские проводки', 'Дебет и кредит одной проводки не складывай. Для числа проводок используй sum(entries).', 'date Date, debit_account String, debit_account_name String, credit_account String, credit_account_name String, organization String, department String, amount Float64, quantity_debit Float64, quantity_credit Float64, entries UInt32'],
    ];

    private const LABELS = [
        'date' => 'дата',
        'warehouse' => 'магазин',
        'sku' => 'артикул',
        'product_name' => 'товар',
        'category' => 'категория',
        'document_type' => 'вид документа',
        'received' => 'приход',
        'issued' => 'расход',
        'lines' => 'строк регистра',
        'supplier' => 'поставщик',
        'movement' => 'Приход или Расход',
        'quantity' => 'количество',
        'source_warehouse' => 'склад-источник',
        'amount' => 'сумма',
        'last_receipt_date' => 'дата последней приёмки',
        'supplier_article' => 'артикул поставщика',
        'price' => 'цена',
        'document_id' => 'ссылка документа',
        'quantity_book' => 'количество по учёту',
        'quantity_fact' => 'фактическое количество',
        'amount_book' => 'сумма по учёту',
        'amount_fact' => 'сумма по факту',
        'retail_amount' => 'розничная сумма',
        'records' => 'число записей',
        'to_acts' => 'к оформлению актов',
        'to_orders' => 'к оформлению ордеров',
        'cash_register' => 'касса ККМ',
        'shift_number' => 'номер смены',
        'opened_at' => 'открытие',
        'closed_at' => 'закрытие',
        'receipts' => 'чеков',
        'fiscal_documents' => 'фискальных документов',
        'unsent_documents' => 'неотправленных документов',
        'cash_desk' => 'касса',
        'cash_flow_item' => 'статья движения денег',
        'accrued' => 'начислено баллов',
        'to_deduct' => 'баллов к списанию',
        'cards' => 'карт',
        'purchases_allowed' => 'закупки разрешены',
        'sales_allowed' => 'продажи разрешены',
        'price_type' => 'вид цены',
        'brand' => 'бренд',
        'quota' => 'квота',
        'deviation_percent' => 'процент отклонения',
        'segment' => 'сегмент',
        'pricing_object' => 'объект цены',
        'barcode' => 'штрихкод',
        'package' => 'упаковка',
        'weight' => 'вес',
        'coefficient' => 'коэффициент',
        'volume' => 'объём',
        'produced_quantity' => 'выпущено',
        'component_sku' => 'артикул компонента',
        'component_name' => 'компонент',
        'component_quantity' => 'количество компонента',
        'from_warehouse' => 'склад отправителя',
        'to_warehouse' => 'склад получателя',
        'working_day' => 'рабочий день',
        'reason' => 'причина',
        'cost' => 'себестоимость',
        'buyer' => 'покупатель',
        'operation_code' => 'код операции',
        'amount_without_vat' => 'сумма без НДС',
        'vat' => 'НДС',
        'debit_account' => 'счёт дебета',
        'debit_account_name' => 'название счёта дебета',
        'credit_account' => 'счёт кредита',
        'credit_account_name' => 'название счёта кредита',
        'organization' => 'организация',
        'department' => 'подразделение',
        'quantity_debit' => 'количество по дебету',
        'quantity_credit' => 'количество по кредиту',
        'entries' => 'число проводок',
    ];

    private const MONEY = ['amount', 'amount_book', 'amount_fact', 'retail_amount', 'cost', 'price', 'vat', 'amount_without_vat'];

    /** @var array<string,string> */
    private array $fields = [];

    private function __construct(private readonly string $table)
    {
        foreach (explode(', ', self::VIEWS[$table][2]) as $declaration) {
            [$key,$type] = explode(' ', $declaration);
            $this->fields[$key] = $type;
        }
    }

    /** @return list<self> */
    public static function all(): array
    {
        return array_map(static fn (string $key): self => new self($key), array_keys(self::VIEWS));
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
        return isset($this->fields['date']) ? 'date' : (isset($this->fields['last_receipt_date']) ? 'last_receipt_date' : null);
    }

    public function categoryColumn(): ?string
    {
        return isset($this->fields['category']) ? 'category' : null;
    }

    public function storeColumns(): array
    {
        return array_values(array_intersect(['warehouse', 'source_warehouse', 'from_warehouse', 'to_warehouse'], array_keys($this->fields)));
    }

    public function columns(): array
    {
        $columns = [];
        foreach ($this->fields as $field => $type) {
            if ($field === 'warehouse') {
                array_push($columns, ...$this->storeColumnsFor());
            } else {
                $columns[] = new Column($field, $type, self::LABELS[$field], isMoney: in_array($field, self::MONEY, true));
            }
        }

        return $columns;
    }

    protected function select(string $where): string
    {
        $columns = [];
        foreach (array_keys($this->fields) as $field) {
            $columns[] = $field === 'warehouse'
                ? Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number'
                : "t.{$field} AS {$field}";
        }

        return 'SELECT '.implode(', ', $columns).' FROM '.Fragments::table($this->table)." AS t WHERE {$where}";
    }
}
