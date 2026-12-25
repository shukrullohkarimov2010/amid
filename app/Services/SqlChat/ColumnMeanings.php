<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Support\Measures;

/**
 * Сопоставление колонок результата со смыслом из каталога.
 */
final class ColumnMeanings
{
    private const NUMERIC_TYPE = '/^(?:Nullable\()?(?:U?Int\d+|Float\d+|Decimal)/i';

    private const DATE_TYPE = '/^(?:Nullable\()?Date/i';

    /** Единица в конце подписи («Недостача, шт», «Продано (кг)») и в конце имени колонки («shortage_pcs»). */
    private const UNIT_IN_TITLE = '/[,(]\s*(шт|кг|дона|pcs|kg)\.?\s*\)?\s*$/iu';

    private const UNIT_IN_NAME = '/(?:^|_)(pcs|kg)$/i';

    private const KINDS = [
        ColumnMeaning::MONEY, ColumnMeaning::QUANTITY, ColumnMeaning::PERCENT, ColumnMeaning::COUNT,
        ColumnMeaning::NUMBER, ColumnMeaning::DATE, ColumnMeaning::LABEL,
    ];

    public function __construct(private readonly SemanticCatalog $catalog) {}

    /**
     * @return array<string, ColumnMeaning> имя колонки результата => смысл
     */
    public function resolve(SqlPlan $plan, SqlResult $result, ValidatedSql $sql): array
    {
        $declared = [];

        foreach ($plan->resultColumns as $column) {
            $declared[mb_strtolower($column['name'])] = $column;
        }

        $meanings = [];

        foreach ($result->columns as $index => $name) {
            $type = $result->types[$index] ?? '';
            $numeric = preg_match(self::NUMERIC_TYPE, $type) === 1;
            $date = preg_match(self::DATE_TYPE, $type) === 1;
            $plain = $declared[mb_strtolower($name)] ?? null;

            $info = $this->catalogInfo($name, $plain['source'] ?? null, $sql);
            $kind = $this->kindOf($plain['kind'] ?? null, $numeric, $date, $info, $result, (int) $index);
            $counted = in_array($kind, [ColumnMeaning::QUANTITY, ColumnMeaning::NUMBER], true) && ($info['unit'] ?? null) === null
                ? $this->countedUnit($name, $plain['title'] ?? null, $info, $sql)
                : null;
            $kind = $counted === null ? $kind : ColumnMeaning::QUANTITY;
            // Час суток — разрез, а не величина: его не складывают и не усредняют.
            $hour = preg_match(ColumnMeaning::HOUR_NAME, $name) === 1;
            $kind = $hour && $numeric ? ColumnMeaning::LABEL : $kind;

            $currency = $kind === ColumnMeaning::MONEY ? ($info['currency'] ?? (string) config('chat.sql.currency', 'сомони')) : null;
            $unit = $kind === ColumnMeaning::QUANTITY ? ($info['unit'] ?? $counted) : null;

            // Количество без единицы показывается итогом, только если результат разложен по единицам (есть колонка unit).
            $mixed = $numeric && $unit === null && ($info['mixed_units'] ?? false) === true && array_filter($result->columns, static fn (string $column): bool => preg_match('/(?:^|_)unit(?:_|$)/i', $column) === 1) === [];

            $meanings[$name] = new ColumnMeaning(
                name: $name,
                title: $hour && trim((string) ($plain['title'] ?? '')) === '' ? 'Час' : $this->titleOf($name, $plain['title'] ?? null),
                kind: $kind,
                currency: $currency,
                unit: $unit,
                mixedUnits: $mixed,
            );
        }

        return $meanings;
    }

    /**
     * Единица количества, у которого в каталоге её нет: сумма «штуки и килограммы вперемешку», взятая по одной единице, или
     * колонка, собранная в подзапросе. Единицу называет подпись или имя колонки, но верить ей можно, только если запрос
     * действительно считал в этой единице. Без единицы верное «100 871 шт» выглядело бы числом, которого в таблице нет.
     *
     * @param  array{currency: string|null, unit: string|null, mixed_units?: bool}|null  $info
     */
    private function countedUnit(string $name, ?string $title, ?array $info, ValidatedSql $sql): ?string
    {
        $named = array_map(static fn (string $word): string => match (mb_strtolower($word)) {
            'кг', 'kg' => 'кг',
            default => 'шт',
        }, array_filter([
            preg_match(self::UNIT_IN_TITLE, (string) $title, $found) === 1 ? $found[1] : null,
            preg_match(self::UNIT_IN_NAME, $name, $found) === 1 ? $found[1] : null,
        ]));
        $named = array_values(array_unique($named));
        $used = $this->unitsOf($sql);

        if (count($named) === 1) {
            return in_array($named[0], $used['all'], true) ? $named[0] : null;
        }

        return $named === [] && ($info['mixed_units'] ?? false) === true && count($used['filtered']) === 1 ? $used['filtered'][0] : null;
    }

    /**
     * В каких единицах считал запрос: по условию на единицу товара (`filtered`) и вместе с колонками, у которых она одна (`all`).
     *
     * @return array{filtered: list<string>, all: list<string>}
     */
    private function unitsOf(ValidatedSql $sql): array
    {
        preg_match_all("/\\bunit\\s*=\\s*'(шт|кг)'/u", $sql->sql, $found);
        $filtered = array_values(array_unique($found[1]));
        $all = $filtered;

        foreach ($sql->views as $view) {
            foreach ($this->catalog->columnsOf($view) as $column) {
                $unit = $this->catalog->measureInfo($view, $column)['unit'] ?? null;

                if (in_array($unit, ['шт', 'кг'], true) && ! in_array($unit, $all, true) && preg_match('/(?<![\w])'.preg_quote($column, '/').'(?![\w])/', $sql->sql) === 1) {
                    $all[] = $unit;
                }
            }
        }

        return ['filtered' => $filtered, 'all' => $all];
    }

    /**
     * @return array{currency: string|null, unit: string|null, mixed_units?: bool}|null
     */
    private function catalogInfo(string $name, ?string $source, ValidatedSql $sql): ?array
    {
        $views = $sql->views;

        if ($source !== null && str_contains($source, '.')) {
            [$view, $column] = explode('.', $source, 2);

            if (in_array($view, $views, true) && in_array($column, $this->catalog->columnsOf($view), true)) {
                return $this->catalog->measureInfo($view, $column);
            }
        }

        foreach ($sql->views as $view) {
            if (in_array($name, $this->catalog->columnsOf($view), true)) {
                return $this->catalog->measureInfo($view, $name);
            }
        }

        return null;
    }

    /**
     * @param  array{currency: string|null, unit: string|null}|null  $info
     */
    private function kindOf(?string $declared, bool $numeric, bool $date, ?array $info, SqlResult $result, int $index): string
    {
        if ($date) {
            return ColumnMeaning::DATE;
        }

        if (! $numeric) {
            return $this->looksLikeTime($result, $index) ? ColumnMeaning::DATE : ColumnMeaning::LABEL;
        }

        if ($declared === ColumnMeaning::PERCENT || $declared === ColumnMeaning::COUNT || $declared === ColumnMeaning::LABEL) {
            return $declared;
        }

        if ($info !== null && ($info['currency'] ?? null) !== null) {
            return ColumnMeaning::MONEY;
        }

        if ($info !== null && ($info['unit'] ?? null) === '%') {
            return ColumnMeaning::PERCENT;
        }

        if ($info !== null && in_array($info['unit'] ?? null, ['шт', 'кг', 'л', 'г'], true)) {
            return ColumnMeaning::QUANTITY;
        }

        $declared = in_array($declared, self::KINDS, true) ? $declared : null;

        return $declared !== null && in_array($declared, [ColumnMeaning::MONEY, ColumnMeaning::PERCENT, ColumnMeaning::COUNT, ColumnMeaning::QUANTITY], true)
            ? $declared
            : ColumnMeaning::NUMBER;
    }

    /**
     * Текстовая колонка, в которой лежат даты или месяцы («2026-11», «2026-11-03»).
     */
    private function looksLikeTime(SqlResult $result, int $index): bool
    {
        $name = $result->columns[$index] ?? '';
        $values = array_filter(array_map(static fn (array $row): mixed => $row[$name] ?? null, array_slice($result->rows, 0, 5)), 'is_string');

        return $values !== [] && array_filter($values, static fn (string $value): bool => preg_match('/^\d{4}-\d{2}(?:-\d{2})?(?:[ T].*)?$/', $value) !== 1) === [];
    }

    private function titleOf(string $name, ?string $declared): string
    {
        $declared = $declared === null ? '' : trim($declared);

        if ($declared !== '') {
            return $declared;
        }

        return $name === 'matches_total' ? 'Всего найдено' : Measures::title($name);
    }
}
