<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use DateTimeImmutable;
use InvalidArgumentException;

final class MartDetails
{
    public const REGISTERS = [
        'cash_in_transit', 'expected_goods', 'customer_order_movements', 'input_vat', 'organization_movements', 'sales_register',
    ];

    public const EXPANSION = [
        'bank_receipts',
        'bank_receipt_lines',
        'cash_in_lines',
        'cash_out_lines',
        'retail_cash_in',
        'retail_cash_out',
        'order_payment_schedule',
        'receipt_payment_schedule',
        'retail_report_cards',
        'accounting_report_payments',
        'retail_supplier_returns',
        'retail_inbound_surplus',
        'retail_goods_sales',
        'accounting_goods_sales',
        'accounting_customer_returns',
        'accounting_transfers',
        'material_issues',
        'price_applications',
        'assortment_changes',
        'check_gifts',
        'retail_report_goods',
        'accounting_report_goods',
    ];

    public const ENTITIES = [
        'cash_in_documents', 'cash_out_documents', 'accounting_sales_reports', 'retail_sales_reports',
        'organization_stock', 'order_lines', 'retail_receipt_lines', 'supplier_declared_lines',
        'cost_documents', 'price_documents', 'check_payments',
        ...self::EXPANSION,
        ...self::REGISTERS,
    ];

    /** @return array<string, array<string, mixed>> */
    public static function definitions(string $db, string $r, string $a, string $goods, string $stores, callable $period): array
    {
        $definitions = [];
        $guid = static fn (string $field): string => "CONVERT(varchar(36), CONVERT(uniqueidentifier, {$field}))";
        $document = ['document_id' => 'LOWER('.$guid('d._IDRRef').')', 'document_number' => 'd._Number'];
        $accounting = ['organization' => "COALESCE(org._Description, '')"];
        $rows = static fn (string $table, string $id, string $section): string => "{$table}_Document{$id}_VT{$section} AS t JOIN {$table}_Document{$id}".(in_array($id, ['396', '445', '437', '1064'], true) ? '' : 'X1')." AS d ON d._IDRRef = t._Document{$id}_IDRRef";
        $supplier = ['supplier' => "COALESCE(sp._Description, '')"];
        $receipt = $document + ['store_ref' => $guid('d._Fld8566RRef'), 'order_id' => 'NULLIF('.$guid('d._Fld8571RRef').", '00000000-0000-0000-0000-000000000000')"] + $supplier;
        $receipt['order_id'] = "COALESCE({$receipt['order_id']}, '')";
        $receiptJoin = " LEFT JOIN {$r}_Reference145X1 AS sp ON sp._IDRRef = d._Fld8569RRef";
        $posted = 'd._Posted = 0x01 AND d._Marked = 0x00';
        $checks = config('one-c-exchange.sqlserver_retail.checks');
        $literal = static function (string $value): string {
            if (! preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $value)) {
                throw new InvalidArgumentException('Неверный идентификатор операции чека.');
            }

            return "'{$value}'";
        };
        $sale = $literal($checks['operation_sale']);
        $return = $literal($checks['operation_return']);
        $statuses = implode(', ', array_map($literal, $checks['valid_statuses']));
        $operation = $guid('d._Fld10248RRef');
        $sources = [
            'cash_in_documents' => [
                "{$a}_Document991X1 AS d LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef = d._Fld29666RRef LEFT JOIN {$a}_Reference603X1 AS cf ON cf._IDRRef = d._Fld29687RRef",
                $document + $accounting + ['cash_item' => "COALESCE(cf._Description, '')", 'amount' => 'd._Fld29667'],
            ],
            'cash_out_documents' => [
                "{$a}_Document999X1 AS d LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef = d._Fld30055RRef LEFT JOIN {$a}_Reference603X1 AS cf ON cf._IDRRef = d._Fld30069RRef",
                $document + $accounting + ['cash_item' => "COALESCE(cf._Description, '')", 'amount' => 'd._Fld30060'],
            ],
            'accounting_sales_reports' => [
                "{$a}_Document928X1 AS d LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef = d._Fld26449RRef LEFT JOIN {$a}_Reference562X1 AS wh ON wh._IDRRef = d._Fld26450RRef",
                $document + $accounting + ['accounting_warehouse' => "COALESCE(wh._Description, '')", 'amount' => 'd._Fld26456'],
            ],
            'retail_sales_reports' => [
                "{$r}_Document377X1 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef = d._Fld7930RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld7924RRef'), 'amount' => 'd._Fld7922', 'returns_amount' => 'd._Fld7923', 'cash_amount' => 'd._Fld7933'],
            ],
            'organization_stock' => [
                "{$r}_AccumRgT18168 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef = d._Fld18159RRef LEFT JOIN {$r}_Reference248 AS wh ON wh._IDRRef = d._Fld18158RRef",
                $accounting + ['store_ref' => 'COALESCE('.$guid('wh._Fld4554RRef').", '')", 'stock_location' => "COALESCE(wh._Description, '')", 'nom_ref' => $guid('d._Fld18156RRef'), 'quantity' => 'd._Fld18163'],
            ],
            'order_lines' => [
                $rows($r, '337', '6509X1')." LEFT JOIN {$r}_Reference145X1 AS sp ON sp._IDRRef = d._Fld6485RRef",
                $supplier + ['order_id' => $guid('d._IDRRef'), 'document_number' => 'd._Number', 'store_ref' => $guid('d._Fld6484RRef'),
                    'expected_date' => "CASE WHEN d._Fld6489 >= '2001-01-02' THEN CONVERT(varchar(10), DATEADD(year,-2000,d._Fld6489),23) ELSE '' END",
                    'is_closed' => 'CASE WHEN d._Fld6491=0x01 THEN 1 ELSE 0 END', 'nom_ref' => $guid('t._Fld6511RRef'), 'quantity' => 't._Fld6513', 'price' => 't._Fld6516', 'amount' => 't._Fld6517'],
            ],
            'retail_receipt_lines' => [
                $rows($r, '393', '8589X1').$receiptJoin,
                $receipt + ['nom_ref' => $guid('t._Fld8591RRef'), 'quantity' => 't._Fld8593', 'price' => 't._Fld8594', 'amount' => 't._Fld8595'],
            ],
            'supplier_declared_lines' => [
                $rows($r, '393', '8609X1').$receiptJoin,
                $receipt + ['nom_ref' => $guid('t._Fld8611RRef'), 'quantity' => 't._Fld8615', 'price' => 't._Fld8616', 'amount' => 't._Fld8617'],
            ],
            'cost_documents' => [
                $rows($r, '437', '9952'),
                $document + ['store_ref' => $guid('d._Fld9948RRef'), 'nom_ref' => $guid('t._Fld9954RRef'), 'price' => 't._Fld9956'],
            ],
            'price_documents' => [
                $rows($r, '438', '9963X1')." LEFT JOIN {$r}_Reference88 AS pt ON pt._IDRRef=t._Fld9968RRef",
                $document + ['nom_ref' => $guid('t._Fld9965RRef'), 'price_type' => "COALESCE(pt._Description, '')", 'price' => 't._Fld9969'],
            ],
            'check_payments' => [
                $rows($r, '445', '10317')." LEFT JOIN {$r}_Reference86 AS pm ON pm._IDRRef=t._Fld10319RRef",
                ['document_id' => $document['document_id'], 'store_ref' => $guid('d._Fld10260RRef'), 'payment_method' => "COALESCE(pm._Description, '')",
                    'is_return' => "CASE WHEN {$operation} = {$return} THEN 1 ELSE 0 END",
                    'amount' => "CASE WHEN {$operation} = {$return} THEN -t._Fld10321 ELSE t._Fld10321 END"],
            ],
            'bank_receipts' => [
                "{$a}_Document979X1 AS d LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld28620RRef",
                $document + $accounting + ['amount' => 'd._Fld28630'],
            ],
            'bank_receipt_lines' => [
                $rows($a, '979', '28668X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld28620RRef LEFT JOIN {$a}_Reference603X1 AS casRef ON casRef._IDRRef=t._Fld28679RRef",
                $document + $accounting + ['cash_item' => "COALESCE(casRef._Description, '')", 'amount' => 't._Fld28673', 'vat' => 't._Fld28677'],
            ],
            'cash_in_lines' => [
                $rows($a, '991', '29705X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld29666RRef LEFT JOIN {$a}_Reference603X1 AS casRef ON casRef._IDRRef=t._Fld29716RRef",
                $document + $accounting + ['cash_item' => "COALESCE(casRef._Description, '')", 'amount' => 't._Fld29710', 'vat' => 't._Fld29714'],
            ],
            'cash_out_lines' => [
                $rows($a, '999', '30108X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld30055RRef LEFT JOIN {$a}_Reference603X1 AS casRef ON casRef._IDRRef=t._Fld30118RRef",
                $document + $accounting + ['cash_item' => "COALESCE(casRef._Description, '')", 'amount' => 't._Fld30113', 'vat' => 't._Fld30117'],
            ],
            'retail_cash_in' => [
                "{$r}_Document397X1 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld8732RRef",
                $document + $accounting + ['amount' => 'd._Fld8741'],
            ],
            'retail_cash_out' => [
                "{$r}_Document401X1 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld8908RRef",
                $document + $accounting + ['amount' => 'd._Fld8924'],
            ],
            'order_payment_schedule' => [
                $rows($r, '337', '6499X1')." LEFT JOIN {$r}_Reference145X1 AS supRef ON supRef._IDRRef=d._Fld6485RRef",
                $document + ['store_ref' => $guid('d._Fld6484RRef'), 'supplier' => "COALESCE(supRef._Description, '')", 'due_date' => "CASE WHEN t._Fld6502 >= '2001-01-02' THEN CONVERT(varchar(10), DATEADD(year,-2000,t._Fld6502),23) ELSE '' END", 'amount' => 't._Fld6501'],
            ],
            'receipt_payment_schedule' => [
                $rows($r, '393', '8633X1')." LEFT JOIN {$r}_Reference145X1 AS supRef ON supRef._IDRRef=d._Fld8569RRef",
                $document + ['store_ref' => $guid('d._Fld8566RRef'), 'supplier' => "COALESCE(supRef._Description, '')", 'due_date' => "CASE WHEN t._Fld8636 >= '2001-01-02' THEN CONVERT(varchar(10), DATEADD(year,-2000,t._Fld8636),23) ELSE '' END", 'amount' => 't._Fld8635'],
            ],
            'retail_report_cards' => [
                $rows($r, '377', '7961X1')." LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld7930RRef LEFT JOIN {$r}_Reference86 AS payRef ON payRef._IDRRef=t._Fld7963RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld7924RRef'), 'payment_method' => "COALESCE(payRef._Description, '')", 'amount' => 't._Fld7964', 'commission_amount' => 't._Fld7966'],
            ],
            'accounting_report_payments' => [
                $rows($a, '928', '26510X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld26449RRef",
                $document + $accounting + ['amount' => 't._Fld26516'],
            ],
            'retail_supplier_returns' => [
                $rows($r, '329', '6108X1')." LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld6090RRef LEFT JOIN {$r}_Reference145X1 AS supRef ON supRef._IDRRef=d._Fld6087RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld6084RRef'), 'supplier' => "COALESCE(supRef._Description, '')", 'nom_ref' => $guid('t._Fld6110RRef'), 'quantity' => 't._Fld6112', 'price' => 't._Fld6116', 'amount' => 't._Fld6117'],
            ],
            'retail_inbound_surplus' => [
                $rows($r, '363', '7421X1')." LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld7411RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld7410RRef'), 'nom_ref' => $guid('t._Fld7423RRef'), 'quantity' => 't._Fld7425', 'price' => 't._Fld7429', 'amount' => 't._Fld7430'],
            ],
            'retail_goods_sales' => [
                $rows($r, '404', '9039X1')." LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld9020RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld9005RRef'), 'nom_ref' => $guid('t._Fld9041RRef'), 'quantity' => 't._Fld9043', 'price' => 't._Fld9046', 'amount' => 't._Fld9050', 'auto_discount' => 't._Fld9053', 'manual_discount' => 't._Fld9054'],
            ],
            'accounting_goods_sales' => [
                $rows($a, '1003', '30303X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld30228RRef LEFT JOIN {$a}_Reference345 AS item ON item._IDRRef=t._Fld30305RRef",
                $document + $accounting + ['accounting_code' => "COALESCE(item._Code, '')", 'acc_product' => "COALESCE(item._Description, '')", 'accounting_quantity' => 't._Fld30309', 'price' => 't._Fld30310', 'amount' => 't._Fld30311', 'vat' => 't._Fld30313'],
            ],
            'accounting_customer_returns' => [
                $rows($a, '777', '19434X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld19397RRef LEFT JOIN {$a}_Reference345 AS item ON item._IDRRef=t._Fld19436RRef",
                $document + $accounting + ['accounting_code' => "COALESCE(item._Code, '')", 'acc_product' => "COALESCE(item._Description, '')", 'accounting_quantity' => 't._Fld19437', 'price' => 't._Fld19439', 'amount' => 't._Fld19440', 'vat' => 't._Fld19442'],
            ],
            'accounting_transfers' => [
                $rows($a, '958', '27843X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld27826RRef LEFT JOIN {$a}_Reference562X1 AS oriRef ON oriRef._IDRRef=d._Fld27828RRef LEFT JOIN {$a}_Reference562X1 AS desRef ON desRef._IDRRef=d._Fld27830RRef LEFT JOIN {$a}_Reference345 AS item ON item._IDRRef=t._Fld27845RRef",
                $document + $accounting + ['origin_location' => "COALESCE(oriRef._Description, '')", 'destination_location' => "COALESCE(desRef._Description, '')", 'accounting_code' => "COALESCE(item._Code, '')", 'acc_product' => "COALESCE(item._Description, '')", 'accounting_quantity' => 't._Fld27849', 'price' => 't._Fld27850'],
            ],
            'material_issues' => [
                $rows($a, '1064', '33806')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld33779RRef LEFT JOIN {$a}_Reference562X1 AS accRef ON accRef._IDRRef=d._Fld33780RRef LEFT JOIN {$a}_Reference345 AS item ON item._IDRRef=t._Fld33808RRef",
                $document + $accounting + ['accounting_warehouse' => "COALESCE(accRef._Description, '')", 'accounting_code' => "COALESCE(item._Code, '')", 'acc_product' => "COALESCE(item._Description, '')", 'accounting_quantity' => 't._Fld33812'],
            ],
            'price_applications' => [
                $rows($r, '396', '8724'),
                $document + ['nom_ref' => $guid('t._Fld8726RRef'), 'price' => 't._Fld8729'],
            ],
            'assortment_changes' => [
                $rows($r, '347', '6784X1')." LEFT JOIN {$r}_Reference88 AS priRef ON priRef._IDRRef=t._Fld6788RRef",
                $document + ['nom_ref' => $guid('t._Fld6786RRef'), 'price_type' => "COALESCE(priRef._Description, '')"],
            ],
            'check_gifts' => [
                $rows($r, '445', '10339'),
                $document + ['store_ref' => $guid('d._Fld10260RRef'), 'nom_ref' => $guid('t._Fld10342RRef'), 'quantity' => 't._Fld10344', 'price' => 't._Fld10345', 'amount' => 't._Fld10346'],
            ],
            'retail_report_goods' => [
                $rows($r, '377', '7934X1')." LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld7930RRef",
                $document + $accounting + ['store_ref' => $guid('d._Fld7924RRef'), 'nom_ref' => $guid('t._Fld7936RRef'), 'quantity' => 't._Fld7938', 'price' => 't._Fld7939', 'amount' => 't._Fld7940', 'vat' => 't._Fld7942'],
            ],
            'accounting_report_goods' => [
                $rows($a, '928', '26471X1')." LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld26449RRef LEFT JOIN {$a}_Reference345 AS item ON item._IDRRef=t._Fld26473RRef",
                $document + $accounting + ['accounting_code' => "COALESCE(item._Code, '')", 'acc_product' => "COALESCE(item._Description, '')", 'accounting_quantity' => 't._Fld26474', 'price' => 't._Fld26475', 'amount' => 't._Fld26476', 'vat' => 't._Fld26478'],
            ],
        ];
        $direction = "CASE WHEN d._RecordKind=0 THEN N'Приход' ELSE N'Расход' END";
        $location = ['store_ref' => 'COALESCE('.$guid('wh._Fld4554RRef').", '')", 'stock_location' => "COALESCE(wh._Description, '')"];
        $sources += [
            'cash_in_transit' => [
                "{$r}_AccumRg17852 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld17853RRef",
                $accounting + ['movement' => $direction, 'amount' => 'd._Fld17856'],
            ],
            'expected_goods' => [
                "{$r}_AccumRg18133 AS d LEFT JOIN {$r}_Reference248 AS wh ON wh._IDRRef=d._Fld18135RRef",
                $location + ['movement' => $direction, 'nom_ref' => $guid('d._Fld18136RRef'), 'quantity' => 'd._Fld18138'],
            ],
            'customer_order_movements' => [
                "{$r}_AccumRg17869 AS d",
                ['store_ref' => $guid('d._Fld17870RRef'), 'movement' => $direction, 'nom_ref' => $guid('d._Fld17873RRef'), 'quantity' => 'd._Fld17875'],
            ],
            'input_vat' => [
                "{$a}_AccumRg54906 AS d LEFT JOIN {$a}_Reference378 AS org ON org._IDRRef=d._Fld54907RRef",
                $accounting + ['movement' => $direction, 'amount_without_vat' => 'd._Fld54916', 'vat' => 'd._Fld54917'],
            ],
            'organization_movements' => [
                "{$r}_AccumRg18155 AS d LEFT JOIN {$r}_Reference188 AS org ON org._IDRRef=d._Fld18159RRef LEFT JOIN {$r}_Reference248 AS wh ON wh._IDRRef=d._Fld18158RRef",
                $accounting + $location + ['movement' => $direction, 'nom_ref' => $guid('d._Fld18156RRef'), 'quantity' => 'd._Fld18163'],
            ],
            'sales_register' => [
                "{$r}_AccumRg17973 AS d",
                ['store_ref' => $guid('d._Fld17974RRef'), 'nom_ref' => $guid('d._Fld17976RRef'), 'quantity' => 'd._Fld17981', 'amount' => 'd._Fld17982', 'before_discounts' => 'd._Fld17983', 'vat' => 'd._Fld17984'],
            ],
        ];
        foreach ($sources as $name => [$source,$fields]) {
            $snapshot = $name === 'organization_stock';
            $register = in_array($name, self::REGISTERS, true);
            $dateField = $register ? 'd._Period' : 'd._Date_Time';
            $filter = $register ? 'd._Active = 0x01' : $posted;
            if (str_starts_with($source, $a)) {
                $filter .= ' AND d._Fld2324=0';
            }
            if (in_array($name, ['check_payments', 'check_gifts'], true)) {
                $filter .= " AND {$operation} IN ({$sale}, {$return}) AND ".$guid('d._Fld10274RRef')." IN ({$statuses})";
            }
            if ($snapshot) {
                $filter = "d._Period='5999-11-01T00:00:00' AND d._Fld18163 <> 0";
            }
            $date = $snapshot ? 'CONVERT(varchar(10), GETDATE(), 23)' : "CONVERT(varchar(10), DATEADD(year,-2000,{$dateField}),23)";
            $select = [];
            $stage = [];
            $columns = [];
            $build = [];
            $joins = '';
            $keys = [];
            $checksums = [['строки', 'count()', 'count()']];
            foreach (['d' => $date] + $fields as $field => $expression) {
                $type = match ($field) {
                    'd' => 'Date',
                    'quantity','amount','cash_amount','returns_amount','price','vat','commission_amount','manual_discount','auto_discount','accounting_quantity','amount_without_vat','before_discounts' => 'Float64',
                    'is_return','is_closed' => 'UInt8',
                    default => 'String',
                };
                $select[] = "{$expression} AS {$field}";
                $stage[$field] = "{$field} {$type}";
                if ($field === 'store_ref') {
                    $columns[] = 'warehouse String';
                    $build[] = "ifNull(st.name, '')";
                    $joins .= " LEFT JOIN {$stores} AS st ON st.ref_key=x.store_ref";
                    $keys[] = 'warehouse';
                } elseif ($field === 'nom_ref') {
                    $columns[] = 'sku String, product_name String, category String, unit String';
                    $build[] = "ifNull(n.sku,''), ifNull(n.name,''), ifNull(n.category,''), ifNull(n.unit,'')";
                    $joins .= " LEFT JOIN {$goods} AS n ON n.ref_key=x.nom_ref";
                    $keys[] = 'sku';
                } else {
                    $columns[] = ($field === 'd' ? 'date' : $field)." {$type}";
                    $build[] = "x.{$field}";
                }
                if ($type === 'Float64') {
                    $checksums[] = [$field, "sum(round({$field} * 10000))", "sum(round({$field} * 10000))"];
                }
            }
            $sql = 'SELECT '.implode(', ', $select)." FROM {$source} WHERE {$filter}";
            $definitions[$name] = [
                'columns' => implode(', ', $columns),
                'storage' => 'ENGINE = MergeTree PARTITION BY toYYYYMM(date) ORDER BY date',
                'stage' => implode(', ', $stage), 'stage_columns' => array_keys($stage),
                'chunk' => $snapshot ? 'once' : 'month', 'windowed' => ! $snapshot, 'date_column' => $snapshot ? null : 'd',
                'query' => static fn (DateTimeImmutable $from, DateTimeImmutable $to): string => $sql.($snapshot ? '' : ' AND '.$period($dateField, $from, $to)),
                'build' => "INSERT INTO {$db}.{$name}_new SELECT ".implode(', ', $build)." FROM {$db}.xsrc_{$name} AS x".$joins,
                'keys' => $keys, 'checks' => $checksums,
                'virtual' => $snapshot ? ['quantity'] : [],
            ];
        }

        return $definitions;
    }
}
