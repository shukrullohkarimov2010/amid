<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ProductNameParts;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Справочник товаров (номенклатура): одна строка — товар.
 */
final class ProductsView extends ViewSpec
{
    public function name(): string
    {
        return 'products';
    }

    public function title(): string
    {
        return 'Справочник товаров';
    }

    public function description(): string
    {
        return 'Одна строка — товар (артикул) из справочника без дат. Единица unit — штука или килограмм; list_price — справочная цена '
            .'за единицу, близкая к фактической цене продажи. Товар в справочнике не значит «продавался» или «есть в наличии»: '
            .'продажи — в sales, остатки — в stock. «Не продавался за период»: NOT IN (SELECT sku FROM sales WHERE …). '
            .'Бренд, объём, вес, вкус, тара и процент жирности или крепости отдельных полей не имеют: они выведены из наименования колонками brand, volume_l, '
            .'weight_g, flavor, package, name_percent — для вопросов о брендах и фасовке соединяй факты (sales и др.) с products по sku.';
    }

    public function columns(): array
    {
        return [
            new Column('sku', 'String', 'артикул'),
            new Column('product_name', 'String', 'наименование товара'),
            new Column('category', 'String', 'категория'),
            new Column('unit', 'Nullable(String)', "единица измерения: 'шт' или 'кг'"),
            new Column('list_price', 'Nullable(Float64)', 'справочная цена за единицу; NULL, если не задана', isMoney: true),
            new Column('article', 'String', 'артикул поставщика'),
            new Column('is_active', 'UInt8', '1 — товар активен в справочнике'),
            new Column('brand', 'String', "бренд из наименования (в кавычках либо слова между видом товара и размером); 'не определён', если выделить нельзя"),
            new Column('brand_known', 'UInt8', '1 — бренд выделен из наименования; для рейтинга брендов отбирай brand_known = 1'),
            new Column('volume_l', 'Nullable(Float64)', 'объём упаковки из наименования (500мл = 0.5); NULL, если в названии нет', 'л'),
            new Column('weight_g', 'Nullable(Float64)', 'вес упаковки из наименования (1кг = 1000); NULL, если в названии нет', 'г'),
            new Column('name_percent', 'Nullable(Float64)', 'число с процентом из наименования: жирность молочного, крепость; NULL, если нет', '%'),
            new Column('flavor', 'String', "вкус из наименования по словарю (яблоко, апельсин, мохито…); 'не определён', если слова нет в словаре"),
            new Column('package', 'String', "тара из наименования (ПЭТ, стекло, ж/б, тетрапак…); 'не определён', если не названа"),
        ];
    }

    public function sourceTable(): string
    {
        return 'nomenclature';
    }

    public function sourceDateColumn(): ?string
    {
        return null;
    }

    public function storeColumns(): array
    {
        return [];
    }

    public function isNetworkLevel(): bool
    {
        return true;
    }

    public function caveats(array $usedColumns): array
    {
        $notes = in_array('list_price', $usedColumns, true)
            ? ['Справочная цена — установленная цена за единицу (штуку или килограмм), а не цена фактических продаж.']
            : [];

        if (array_intersect($usedColumns, ProductNameParts::COLUMNS) !== []) {
            $notes[] = 'Бренд, объём, вес, вкус, тара и процент выделены из наименования товара по правилам, отдельных полей в данных нет: '
                .'где признак в названии не назван, он «не определён», а одна марка в разных написаниях («Tropic» и «Тропик») остаётся двумя значениями.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        $directory = 'SELECT t.sku AS sku, argMax(t.name, t.updated_at) AS product_name, argMax(t.category, t.updated_at) AS category, '
            .'argMax(t.unit, t.updated_at) AS unit_raw, argMax(t.price, t.updated_at) AS list_price_raw, '
            .'argMax(t.article, t.updated_at) AS article, argMax(t.is_active, t.updated_at) AS is_active '
            .'FROM '.Fragments::table('nomenclature')." AS t WHERE t.is_folder = 0 AND {$where} GROUP BY t.sku";

        return 'SELECT sku, product_name, category, unit, list_price, article, is_active, '.ProductNameParts::derivedColumns().' '
            .'FROM (SELECT sku, product_name, category, nullIf(unit_raw, \'\') AS unit, nullIf(list_price_raw, 0) AS list_price, article, is_active, '
            .ProductNameParts::helperColumns().' FROM ('.$directory.'))';
    }
}
