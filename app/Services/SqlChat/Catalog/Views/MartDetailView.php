<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Документы и регистры 1С строка в строку: ордера, банк, заказы и приёмка, оплаты чеков, отчёты о продажах, бухгалтерские
 * документы. Общие вопросы отвечают основные представления, эти нужны, когда спрашивают о самих документах.
 */
final class MartDetailView extends ViewSpec
{
    use CommonColumns;

    /**
     * Таблица => название, описание, колонки. `goods` — артикул, товар, категория и единица; `store` — магазин.
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>}>
     */
    private const VIEWS = [
        'cash_in_documents' => ['Приходные кассовые ордера', 'Поступления в кассу по проведённым ордерам бухгалтерии. Для движения денег вычитай расходные ордера из приходных.', ['document_id', 'document_number', 'organization', 'cash_item', 'amount']],
        'cash_out_documents' => ['Расходные кассовые ордера', 'Выплаты из кассы по проведённым ордерам, сумма положительная. Не складывай с движениями регистра.', ['document_id', 'document_number', 'organization', 'cash_item', 'amount']],
        'accounting_sales_reports' => ['Отчёты о розничных продажах бухгалтерии', 'Суммы проведённых документов Accounting. Сравнивай итоги по дням с retail_sales_reports за общий период. Номера документов и названия складов двух баз могут различаться.', ['document_id', 'document_number', 'organization', 'accounting_warehouse', 'amount']],
        'retail_sales_reports' => ['Отчёты о розничных продажах розницы', 'Суммы проведённых документов Retail. Сверяй с бухгалтерией и чеками отдельно, не суммируй источники. Возвраты показаны справочно.', ['document_id', 'document_number', 'organization', 'store', 'amount', 'returns_amount', 'cash_amount']],
        'organization_stock' => ['Остатки по юридическим лицам', 'Снимок на дату выгрузки: чей товар по юридическим лицам и складам. Общий вопрос об остатках — stock, с ним не складывать.', ['organization', 'store', 'stock_location', 'goods', 'quantity']],
        'order_lines' => ['Заказы поставщикам по товарам', 'Строки заказов: номер документа, срок expected_date, цена и сумма заказанного. Общий вопрос о заказанном и недопоставках — supplier_orders. Чтобы сверить заказ с приёмкой по документам, сначала просуммируй order_lines и retail_receipt_lines по order_id и sku, потом соедини.', ['order_id', 'document_number', 'store', 'supplier', 'expected_date', 'is_closed', 'goods', 'quantity', 'price', 'amount']],
        'retail_receipt_lines' => ['Фактическая приёмка в рознице', 'Что принято по документам приёмки. Те же поступления, что в purchases: с ними не складывать. Для сверки с данными поставщика просуммируй обе стороны по document_id и sku. order_id = \'\' — приёмка без заказа.', ['document_id', 'document_number', 'order_id', 'store', 'supplier', 'goods', 'quantity', 'price', 'amount']],
        'supplier_declared_lines' => ['Поступления по данным поставщика', 'Сколько товара заявил поставщик в документах приёмки; принято на деле — retail_receipt_lines. Нет строки — поставщик не прислал данных, а не отгрузил ноль.', ['document_id', 'document_number', 'order_id', 'store', 'supplier', 'goods', 'quantity', 'price', 'amount']],
        'cost_documents' => ['Документы установки себестоимости', 'Цена из документа установки себестоимости по магазину, не фактическая закупочная цена.', ['document_id', 'document_number', 'store', 'goods', 'price']],
        'price_documents' => ['Документы установки цен', 'Сравнивай цены внутри одного вида цены и товара. Дата документа может отличаться от даты применения.', ['document_id', 'document_number', 'goods', 'price_type', 'price']],
        'check_payments' => ['Оплаты по чекам', 'Чем заплатили за чек: payment_method (наличные, карта и другие) и сумма, возвраты со знаком минус. У смешанной оплаты несколько строк на чек, поэтому чеки считай uniqExact(document_id). Доля способов оплаты — по amount. С выручкой sales не складывать.', ['document_id', 'store', 'payment_method', 'is_return', 'amount']],
        'bank_receipts' => ['Поступления на расчётный счёт', 'Сумма документа бухгалтерии. Не складывай с расшифровкой.', ['document_id', 'document_number', 'organization', 'amount']],
        'bank_receipt_lines' => ['Статьи поступлений на счёт', 'Строки банковского поступления. Не прибавляй НДС к сумме.', ['document_id', 'document_number', 'organization', 'cash_item', 'amount', 'vat']],
        'cash_in_lines' => ['Расшифровка приходных ордеров', 'Статьи платежей бухгалтерии, не итог ордера.', ['document_id', 'document_number', 'organization', 'cash_item', 'amount', 'vat']],
        'cash_out_lines' => ['Расшифровка расходных ордеров', 'Платежи бухгалтерии, расход положительный.', ['document_id', 'document_number', 'organization', 'cash_item', 'amount', 'vat']],
        'retail_cash_in' => ['Приходные ордера розницы', 'Сверяй с бухгалтерией отдельно.', ['document_id', 'document_number', 'organization', 'amount']],
        'retail_cash_out' => ['Расходные ордера розницы', 'Расход положительный. Не суммируй с бухгалтерией.', ['document_id', 'document_number', 'organization', 'amount']],
        'order_payment_schedule' => ['График оплаты заказов поставщикам', 'Когда и сколько запланировано заплатить поставщику по заказам (due_date — дата платежа). Это план, а не оплата: оплачено — supplier_payments.', ['document_id', 'document_number', 'store', 'supplier', 'due_date', 'amount']],
        'receipt_payment_schedule' => ['График оплаты поступлений', 'Когда и сколько запланировано заплатить поставщику по принятому товару (due_date — дата платежа). Это план, а не оплата. С планом по заказам не складывать.', ['document_id', 'document_number', 'store', 'supplier', 'due_date', 'amount']],
        'retail_report_cards' => ['Эквайринг отчётов розницы', 'Оплаты и комиссия по отчётам. Не суммируй с чеками.', ['document_id', 'document_number', 'organization', 'store', 'payment_method', 'amount', 'commission_amount']],
        'accounting_report_payments' => ['Оплаты отчётов бухгалтерии', 'Строки оплаты без детализации способа.', ['document_id', 'document_number', 'organization', 'amount']],
        'retail_supplier_returns' => ['Возвраты поставщикам из розницы', 'Возвраты поставщикам по документам розницы. Общий вопрос — supplier_returns, с ним не складывать.', ['document_id', 'document_number', 'organization', 'store', 'supplier', 'goods', 'quantity', 'price', 'amount']],
        'retail_inbound_surplus' => ['Оприходование товаров розницы', 'По документам, не прибавляй к бухгалтерскому оприходованию.', ['document_id', 'document_number', 'organization', 'store', 'goods', 'quantity', 'price', 'amount']],
        'retail_goods_sales' => ['Реализация товаров в рознице', 'Документы реализации отдельно от чеков. Не все являются оптовыми.', ['document_id', 'document_number', 'organization', 'store', 'goods', 'quantity', 'price', 'amount', 'auto_discount', 'manual_discount']],
        'accounting_goods_sales' => ['Реализация товаров и услуг', 'Товары в документах реализации бухгалтерии без услуг.', ['document_id', 'document_number', 'organization', 'accounting_code', 'acc_product', 'accounting_quantity', 'price', 'amount', 'vat']],
        'accounting_customer_returns' => ['Возвраты покупателей в бухгалтерии', 'Строки возвратов, не вычитай повторно из чеков.', ['document_id', 'document_number', 'organization', 'accounting_code', 'acc_product', 'accounting_quantity', 'price', 'amount', 'vat']],
        'accounting_transfers' => ['Перемещения в бухгалтерии', 'Количество по документам между складами.', ['document_id', 'document_number', 'organization', 'origin_location', 'destination_location', 'accounting_code', 'acc_product', 'accounting_quantity', 'price']],
        'material_issues' => ['Расход материалов', 'Требования-накладные бухгалтерии.', ['document_id', 'document_number', 'organization', 'accounting_warehouse', 'accounting_code', 'acc_product', 'accounting_quantity']],
        'price_applications' => ['Применение цен', 'Какие цены применены документом. Действующая цена — current_prices, история цен — price_history.', ['document_id', 'document_number', 'goods', 'price']],
        'assortment_changes' => ['Изменения ассортимента', 'Товары документа изменения, не действующий ассортимент.', ['document_id', 'document_number', 'goods', 'price_type']],
        'check_gifts' => ['Подарки в чеках', 'Сумма подарков не является выручкой.', ['document_id', 'document_number', 'store', 'goods', 'quantity', 'price', 'amount']],
        'retail_report_goods' => ['Товары отчётов розницы', 'Суммы строк отдельно от чеков и шапок отчётов.', ['document_id', 'document_number', 'organization', 'store', 'goods', 'quantity', 'price', 'amount', 'vat']],
        'accounting_report_goods' => ['Товары отчётов бухгалтерии', 'Сверяй суммы по дням, коды товаров двух баз не эквивалентны.', ['document_id', 'document_number', 'organization', 'accounting_code', 'acc_product', 'accounting_quantity', 'price', 'amount', 'vat']],
        'cash_in_transit' => ['Наличные к поступлению', 'Регистр оборотов, не фактические поступления в кассу.', ['organization', 'movement', 'amount']],
        'expected_goods' => ['Товары к поступлению', 'Приход и расход регистра ожиданий, не факт приёмки.', ['store', 'stock_location', 'movement', 'goods', 'quantity']],
        'customer_order_movements' => ['Заказы покупателей', 'Изменение количества в регистре, не продажи.', ['store', 'movement', 'goods', 'quantity']],
        'input_vat' => ['НДС предъявленный', 'Движения по организациям с раздельным налогом.', ['organization', 'movement', 'amount_without_vat', 'vat']],
        'organization_movements' => ['Движение товаров организаций', 'Обороты по юрлицу и складу. Не складывай с движениями складов.', ['organization', 'store', 'stock_location', 'movement', 'goods', 'quantity']],
        'sales_register' => ['Регистр продаж розницы', 'Суммы со знаком, отдельно от чеков. Скидка равна before_discounts минус amount.', ['store', 'goods', 'quantity', 'amount', 'before_discounts', 'vat']],
    ];

    private function __construct(private readonly string $table) {}

    /** @return list<self> */
    public static function all(): array
    {
        return array_map(static fn (string $name): self => new self($name), array_keys(self::VIEWS));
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

    /** @return list<string> */
    private function fields(): array
    {
        return self::VIEWS[$this->table][2];
    }

    public function caveats(array $usedColumns): array
    {
        return match ($this->table) {
            'order_payment_schedule', 'receipt_payment_schedule' => ['Это план оплат по датам, а не сами оплаты.'],
            'expected_goods', 'cash_in_transit' => ['Это ожидаемое поступление по учёту, а не фактическое.'],
            'organization_stock' => ['Остатки по юридическим лицам — снимок на дату выгрузки.'],
            'check_gifts' => ['Сумма подарков в выручку не входит.'],
            'retail_inbound_surplus' => array_intersect($usedColumns, ['amount', 'price']) !== []
                ? ['В розничных документах оприходования встречаются аномально большие суммы. Сверьте денежные показатели с первичными документами до использования.']
                : [],
            'supplier_declared_lines' => ['Показано то, что заявил поставщик, а не то, что принято.'],
            default => [],
        };
    }

    public function categoryColumn(): ?string
    {
        return in_array('goods', $this->fields(), true) ? 'category' : null;
    }

    public function storeColumns(): array
    {
        return in_array('store', $this->fields(), true) ? ['warehouse'] : [];
    }

    public function columns(): array
    {
        $labels = [
            'document_id' => 'идентификатор документа', 'document_number' => 'номер документа', 'organization' => 'юридическое лицо',
            'cash_item' => 'статья движения денежных средств из шапки ордера', 'accounting_warehouse' => 'склад бухгалтерии',
            'stock_location' => 'склад розницы', 'supplier' => 'поставщик', 'order_id' => 'ссылка на заказ поставщику',
            'expected_date' => 'плановая дата поступления ГГГГ-ММ-ДД или пусто', 'is_closed' => '1 — заказ закрыт',
            'price_type' => 'вид цены', 'payment_method' => 'способ оплаты', 'is_return' => '1 — возврат',
            'price' => 'цена за единицу', 'amount' => 'сумма', 'returns_amount' => 'сумма возвратов', 'cash_amount' => 'сумма наличными',
        ];
        $labels += [
            'movement' => 'Приход или Расход', 'amount_without_vat' => 'сумма без НДС', 'before_discounts' => 'до скидок',
            'accounting_code' => 'код бухгалтерии, не SKU', 'acc_product' => 'товар бухгалтерии', 'accounting_quantity' => 'количество в единицах бухгалтерии',
            'due_date' => 'дата платежа ГГГГ-ММ-ДД или пусто', 'origin_location' => 'склад отправителя', 'destination_location' => 'склад получателя',
            'vat' => 'НДС', 'commission_amount' => 'комиссия', 'manual_discount' => 'ручная скидка', 'auto_discount' => 'автоматическая скидка',
        ];
        $columns = [new Column('date', 'Date', 'дата')];
        foreach ($this->fields() as $field) {
            $group = match ($field) {
                'goods' => $this->goodsColumns(),
                'store' => $this->storeColumnsFor(),
                'quantity' => $this->quantityColumns(),
                'is_closed','is_return' => [new Column($field, 'UInt8', $labels[$field])],
                'accounting_quantity' => [new Column($field, 'Float64', $labels[$field])],
                'price','amount','returns_amount','cash_amount','vat','commission_amount','manual_discount','auto_discount','amount_without_vat','before_discounts' => [new Column($field, 'Float64', $labels[$field], isMoney: true)],
                default => [new Column($field, 'String', $labels[$field])],
            };
            array_push($columns, ...$group);
        }

        return $columns;
    }

    protected function select(string $where): string
    {
        $columns = ['t.date AS date'];
        foreach ($this->fields() as $field) {
            $columns[] = match ($field) {
                'goods' => "t.sku AS sku, t.product_name AS product_name, t.category AS category, nullIf(t.unit,'') AS unit",
                'store' => Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number',
                'quantity' => 't.quantity AS quantity, '.$this->quantitySplitSql('t.quantity'),
                default => "t.{$field} AS {$field}",
            };
        }

        return 'SELECT '.implode(', ', $columns).' FROM '.Fragments::table($this->table)." AS t WHERE {$where}";
    }
}
