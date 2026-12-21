<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Catalog\ProductNameParts;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\NumberFormat;

/**
 * Охват признаков, выделенных из наименования товара: у скольких наименований бренд, объём или вкус определились.
 *
 * Признак из названия — вывод по правилам, а не поле данных. Читателю нужно видеть, на какой части ассортимента он стоит: «бренд определён у
 * 412 из 450 наименований, на них 97 % выручки». Код считает охват вторым запросом по тем же источникам и отборам, что и запрос модели, а не берёт
 * цифры из текста модели.
 */
final class AttributeCoverage
{
    /** Сколько признаков описывать в ответе. */
    private const MAX_ATTRIBUTES = 2;

    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * Признаки справочника товаров, выведенные из наименования и использованные в запросе (brand_known считается брендом).
     *
     * @return list<string>
     */
    public static function attributesUsed(ValidatedSql $validated): array
    {
        $used = array_intersect(ProductNameParts::COLUMNS, $validated->columns['products'] ?? []);

        return array_values(array_unique(array_map(static fn (string $column): string => $column === 'brand_known' ? 'brand' : $column, array_values($used))));
    }

    /**
     * @return list<string>
     */
    public function notes(SqlPlan $plan, ValidatedSql $validated, SqlResult $result, ?AccessScope $scope, string $language): array
    {
        $attributes = array_slice(self::attributesUsed($validated), 0, self::MAX_ATTRIBUTES);

        if ($attributes === [] || $plan->forecast !== null || $result->isEmpty()) {
            return [];
        }

        $query = $this->query($validated, $attributes);

        if ($query === null) {
            return [];
        }

        try {
            $row = $this->executor->run($this->validator->validate($query['sql']), $scope)->rows[0] ?? null;
        } catch (\Throwable) {
            return [];
        }

        if ($row === null || ! is_numeric($row['names_total'] ?? null) || (float) $row['names_total'] <= 0.0) {
            return [];
        }

        $notes = [];
        $total = (int) $row['names_total'];

        foreach ($attributes as $index => $attribute) {
            $known = (int) ($row['names_known_'.$index] ?? 0);
            $values = [
                'attribute' => self::label($attribute, $language),
                'known' => $known,
                'total' => $total,
                'percent' => NumberFormat::number(round(100 * $known / $total, 1), 1, $language, "\u{00A0}"),
            ];

            if ($query['measure'] !== null && is_numeric($row['value_total'] ?? null) && (float) $row['value_total'] > 0.0) {
                $notes[] = __('Признак «:attribute» определён у :known из :total наименований (:percent %); на них приходится :share % :measure.', $values + [
                    'share' => NumberFormat::number(round(100 * (float) ($row['value_known_'.$index] ?? 0) / (float) $row['value_total'], 1), 1, $language, "\u{00A0}"),
                    'measure' => $query['measure'] === 'revenue' ? __('выручки', [], $language) : __('суммы закупок', [], $language),
                ], $language);

                continue;
            }

            $notes[] = __('Признак «:attribute» определён у :known из :total наименований (:percent %).', $values, $language);
        }

        return $notes;
    }

    /**
     * Запрос без условий модели по самим признакам из названия («p.brand_known = 1», «p.volume_l IS NOT NULL»): охват считается по тому,
     * что было бы без отбора по признаку, иначе он всегда выходил бы сто процентов.
     */
    private function withoutAttributeConditions(string $sql): string
    {
        $parsed = SqlClauses::parse($sql);

        if ($parsed === null || ! $parsed['splittable']) {
            return $sql;
        }

        $columns = implode('|', array_map('preg_quote', ProductNameParts::COLUMNS));

        for ($index = count($parsed['conditions']) - 1; $index >= 0; $index--) {
            if (preg_match('/(?:^|[\s(.])(?:'.$columns.')(?:[\s)=!<>]|$)/u', $parsed['conditions'][$index]['text']) === 1) {
                $sql = SqlClauses::withoutCondition($sql, $index) ?? $sql;
            }
        }

        return $sql;
    }

    /**
     * Подпись признака для оговорки.
     */
    public static function label(string $attribute, string $language): string
    {
        return match ($attribute) {
            'brand' => __('бренд', [], $language),
            'volume_l' => __('объём', [], $language),
            'weight_g' => __('вес', [], $language),
            'flavor' => __('вкус', [], $language),
            'package' => __('тара', [], $language),
            default => __('процент в названии', [], $language),
        };
    }

    /**
     * Запрос охвата: только справочник товаров либо тот же FROM и WHERE, что у запроса модели, когда справочник соединён с фактом по sku.
     *
     * @param  list<string>  $attributes
     * @return array{sql: string, measure: 'revenue'|'amount'|null}|null
     */
    private function query(ValidatedSql $validated, array $attributes): ?array
    {
        $from = SqlClauses::fromClause($validated->sql);
        $where = SqlClauses::whereText($this->withoutAttributeConditions($validated->sql));
        $filter = $where === null ? '' : ' WHERE '.$where;

        if ($from === null) {
            return null;
        }

        if ($validated->joins === 0) {
            if ($validated->views !== ['products']) {
                return null;
            }

            $counts = ['count() AS names_total'];

            foreach ($attributes as $index => $attribute) {
                $counts[] = 'countIf('.ProductNameParts::knownConditions()[$attribute].') AS names_known_'.$index;
            }

            return ['sql' => 'SELECT '.implode(', ', $counts).' FROM products'.$filter, 'measure' => null];
        }

        $directory = null;
        $fact = null;

        foreach ($validated->joinSources as $source) {
            if ($source['text'] === 'products' && $directory === null) {
                $directory = $source;
            } elseif ($fact === null && in_array('sku', $source['cols'], true)) {
                $fact = $source;
            }
        }

        if ($directory === null || $fact === null) {
            return null;
        }

        $money = in_array('revenue', $fact['cols'], true) ? 'revenue' : (in_array('amount', $fact['cols'], true) ? 'amount' : null);
        $counts = ["uniqExact({$fact['alias']}.sku) AS names_total"];

        if ($money !== null) {
            $counts[] = "sum({$fact['alias']}.{$money}) AS value_total";
        }

        foreach ($attributes as $index => $attribute) {
            $condition = ProductNameParts::knownConditions($directory['alias'].'.')[$attribute];
            $counts[] = "uniqExactIf({$fact['alias']}.sku, {$condition}) AS names_known_{$index}";

            if ($money !== null) {
                $counts[] = "sumIf({$fact['alias']}.{$money}, {$condition}) AS value_known_{$index}";
            }
        }

        return ['sql' => 'SELECT '.implode(', ', $counts).' FROM '.$from.$filter, 'measure' => $money];
    }
}
