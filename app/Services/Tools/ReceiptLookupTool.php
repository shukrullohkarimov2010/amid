<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Support\NumberFormat;

/**
 * Показать чек: из каких товаров он состоит.
 *
 * «Покажи один чек на сумму больше 1500, что за товары покупал» — просьба показать покупку, а не посчитать, сколько
 * таких чеков. Прежде вопрос с суммой чека всегда становился счётчиком, и пользователь получал число «3044» вместо чека.
 *
 * Чек выбирается правилом, которое названо в ответе: из подходящих берётся ближайший по сумме к порогу вопроса (без порога — к
 * среднему чеку), при равенстве — более поздний, затем по номеру; число подходящих чеков за период называется рядом. Позиции чека — те, что видны пользователю
 * по его закреплённым категориям и магазинам: у ограниченной роли чек показан частично, и об этом сказано.
 * Числа считает витрина, текст ответа собирает приложение.
 */
final class ReceiptLookupTool extends AnalyticsBaseTool
{
    private const DEFAULT_RECEIPTS = 1;

    private const MAX_RECEIPTS = 20;

    /** Столько чеков показывается с товарами; остальные — одной строкой: дата, магазин, сумма, число позиций. */
    private const RECEIPTS_WITH_LINES = 5;

    /** Как выбираются чеки: ближайшие к порогу (по умолчанию), самые крупные или самые мелкие. */
    private const ORDERS = ['closest', 'largest', 'smallest'];

    /** Позиций одного чека в ответе; чек длиннее показывается начатым, и об этом сказано. */
    private const MAX_LINES = 40;

    /** Окно по умолчанию, когда период в вопросе не назван. */
    private const DEFAULT_PERIOD = 'last_30_days';

    /**
     * Оба запроса инструмента (выбор чеков и их позиции) идут через QueryCompiler::compileWhere, который ставит условия
     * по закреплённым категориям и магазинам; то, что их обошло бы, останавливает ClickHouseService. Подтверждено ReceiptLookupToolTest.
     */
    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    public function enforcesStoreScope(): bool
    {
        return true;
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'show_receipt',
            description: 'Показать чек (или несколько): дата, магазин, сумма и список товаров. Отвечает на «покажи один чек '
                .'на сумму больше 1500, что за товары покупал», «что было в чеке», «покажи чек за ноябрь». Это НЕ счётчик: '
                .'сколько чеков — run_pivot_query с orders_count. Пороги суммы чека: total_gt, total_gte, total_lt, total_lte.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'total_gt' => ['type' => 'number', 'description' => 'Сумма чека строго больше.'],
                    'total_gte' => ['type' => 'number', 'description' => 'Сумма чека не меньше.'],
                    'total_lt' => ['type' => 'number', 'description' => 'Сумма чека строго меньше.'],
                    'total_lte' => ['type' => 'number', 'description' => 'Сумма чека не больше.'],
                    'warehouse' => ['type' => 'string', 'description' => 'Только чеки одного магазина (название как в данных).'],
                    'warehouses' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Только чеки этих магазинов (названия как в данных).'],
                    'period' => ['type' => 'string', 'description' => 'Именованный период, например last_30_days; по умолчанию последние 30 дней.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => ['type' => 'integer', 'description' => 'Сколько чеков показать, от 1 до '.self::MAX_RECEIPTS.'.'],
                    'order' => ['type' => 'string', 'enum' => self::ORDERS, 'description' => 'Какие чеки показывать: closest — ближайшие к порогу (по умолчанию), largest — самые крупные по сумме («топ 5 больших чеков»), smallest — самые мелкие.'],
                ],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $explicit = $this->stringOrNull($arguments['period'] ?? null) !== null || $this->stringOrNull($arguments['period_start'] ?? null) !== null;
            $period = $explicit ? $this->resolvePeriod($arguments) : $this->periods->resolve(self::DEFAULT_PERIOD);

            $filters = [];
            $warehouse = $this->stringOrNull($arguments['warehouse'] ?? null);

            $several = array_values(array_filter((array) ($arguments['warehouses'] ?? []), static fn (mixed $name): bool => is_string($name) && $name !== ''));

            if ($warehouse !== null) {
                $filters[] = new AnalyticsFilter('warehouse', 'eq', [$warehouse]);
            } elseif ($several !== []) {
                $filters[] = new AnalyticsFilter('warehouse', 'in', $several);
            }

            // Ограничение по категориям и магазинам пользователя ставит сам сборщик условия: чек виден только в его пределах.
            $where = $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, $filters);
            $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES);
            $having = $this->having($arguments);
            $limit = max(1, min(self::MAX_RECEIPTS, (int) ($arguments['limit'] ?? self::DEFAULT_RECEIPTS)));

            // «Один чек на сумму больше 1500» — обычный чек чуть выше порога, а не самый крупный за период: берётся ближайший к
            // порогу (между порогами — к середине, без порога — к среднему чеку), при равенстве — более поздний, затем по номеру.
            $order = $this->orderOf($arguments);
            $ranking = match ($order) {
                'largest' => 'total DESC',
                'smallest' => 'total ASC',
                default => 'abs(total - '.SqlEscaper::number($this->referenceTotal($arguments, $table, $where, $having)).') ASC',
            };

            $receipts = $this->fetch(sprintf(
                "SELECT document_id, min(date) AS day, any(warehouse) AS store, round(sum(revenue), 2) AS total, count() AS lines FROM %s WHERE %s AND document_id != '' GROUP BY document_id %s ORDER BY %s, day DESC, document_id ASC LIMIT %d",
                $table,
                $where,
                $having,
                $ranking,
                $limit,
            ));

            $matched = (int) $this->floatOrZero($this->fetch(sprintf(
                "SELECT count() AS n FROM (SELECT document_id FROM %s WHERE %s AND document_id != '' GROUP BY document_id %s)",
                $table,
                $where,
                $having,
            ))[0]['n'] ?? 0);

            if ($receipts === []) {
                return $this->success(
                    [
                        'found' => false,
                        'matched_receipts' => 0,
                        'conclusion' => 'За период '.$period['label'].' чеков'.$this->conditionWords($arguments).' нет. Это достоверный результат: '
                            .'сообщи об этом и не описывай покупки по памяти.',
                    ] + $this->sourceMeta($period),
                    'Подходящих чеков нет',
                );
            }

            $ids = array_map(static fn (array $row): string => (string) $row['document_id'], array_slice($receipts, 0, self::RECEIPTS_WITH_LINES));
            $lines = $this->fetch(sprintf(
                'SELECT document_id, product_name, round(sum(quantity), 3) AS quantity, round(sum(revenue), 2) AS revenue FROM %s WHERE %s AND document_id IN (%s) GROUP BY document_id, product_name ORDER BY document_id ASC, revenue DESC, product_name ASC LIMIT 1000',
                $table,
                $where,
                implode(', ', array_map(SqlEscaper::literal(...), $ids)),
            ));

            $shown = [];
            foreach ($receipts as $position => $row) {
                $id = (string) $row['document_id'];
                $own = $position < self::RECEIPTS_WITH_LINES ? array_values(array_filter($lines, static fn (array $line): bool => (string) $line['document_id'] === $id)) : [];
                $items = array_map(fn (array $line): array => [
                    'product' => (string) $line['product_name'],
                    // Количество без округления до сотых: у весового товара 35,836 — не 35,84.
                    'quantity' => (float) $line['quantity'],
                    'revenue' => (float) $line['revenue'],
                    // Цена за единицу в данных не хранится: это сумма строки, делённая на количество.
                    'unit_price' => (float) $line['quantity'] != 0.0 ? round((float) $line['revenue'] / (float) $line['quantity'], 2) : null,
                ], array_slice($own, 0, self::MAX_LINES));

                $shown[] = [
                    'document_id' => $id,
                    'date' => (string) $row['day'],
                    'store' => (string) $row['store'],
                    'total' => $this->floatOrZero($row['total']),
                    'lines_count' => (int) $this->floatOrZero($row['lines']),
                    'products_shown' => count($items),
                    'products_total' => $position < self::RECEIPTS_WITH_LINES ? count($own) : (int) $this->floatOrZero($row['lines']),
                    'with_lines' => $position < self::RECEIPTS_WITH_LINES,
                    'lines' => $items,
                ];
            }

            return $this->success(
                [
                    'found' => true,
                    'matched_receipts' => $matched,
                    'receipts' => $shown,
                    'selection_rule' => $this->selectionRule($order, $limit, $arguments),
                    'catalog_answer' => true,
                    'conclusion' => $this->conclusion($shown, $matched, $arguments),
                ] + $this->sourceMeta($period),
                'Чек показан',
            );
        });
    }

    private function capitalized(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function orderOf(array $arguments): string
    {
        $order = $this->stringOrNull($arguments['order'] ?? null);

        return $order !== null && in_array($order, self::ORDERS, true) ? $order : 'closest';
    }

    /**
     * Правило отбора словами: оно называется в ответе, чтобы читатель знал, почему показаны именно эти чеки.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function selectionRule(string $order, int $shown, array $arguments): string
    {
        $many = $shown > 1;

        return match ($order) {
            'largest' => ($many ? 'показаны '.$shown.' самых крупных' : 'показан самый крупный').' по сумме из подходящих чеков (при равенстве — более поздний)',
            'smallest' => ($many ? 'показаны '.$shown.' самых мелких' : 'показан самый мелкий').' по сумме из подходящих чеков (при равенстве — более поздний)',
            default => ($many ? 'показаны '.$shown.' чеков, ближайших по сумме' : 'показан чек, сумма которого ближе всего').' к '.$this->referenceWords($arguments).' (при равенстве — более поздний)',
        };
    }

    /**
     * Сумма, к которой выбирается чек: порог, середина между порогами или средний чек выборки.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function referenceTotal(array $arguments, string $table, string $where, string $having): float
    {
        $lower = $this->boundOf($arguments, ['total_gt', 'total_gte']);
        $upper = $this->boundOf($arguments, ['total_lt', 'total_lte']);

        if ($lower !== null && $upper !== null) {
            return round(($lower + $upper) / 2, 2);
        }

        if ($lower !== null || $upper !== null) {
            return (float) ($lower ?? $upper);
        }

        $average = $this->fetch(sprintf(
            "SELECT round(avg(total), 2) AS value FROM (SELECT sum(revenue) AS total FROM %s WHERE %s AND document_id != '' GROUP BY document_id %s)",
            $table,
            $where,
            $having,
        ))[0]['value'] ?? 0;

        return (float) $average;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $keys
     */
    private function boundOf(array $arguments, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($arguments[$key]) && is_numeric($arguments[$key])) {
                return (float) $arguments[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function referenceWords(array $arguments): string
    {
        $lower = $this->boundOf($arguments, ['total_gt', 'total_gte']);
        $upper = $this->boundOf($arguments, ['total_lt', 'total_lte']);

        return match (true) {
            $lower !== null && $upper !== null => 'середине названного диапазона',
            $lower !== null || $upper !== null => 'названному порогу',
            default => 'среднему чеку за период',
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function having(array $arguments): string
    {
        $conditions = [];

        foreach (['total_gt' => '>', 'total_gte' => '>=', 'total_lt' => '<', 'total_lte' => '<='] as $key => $operator) {
            if (isset($arguments[$key]) && is_numeric($arguments[$key])) {
                $conditions[] = 'round(sum(revenue), 2) '.$operator.' '.SqlEscaper::number((float) $arguments[$key]);
            }
        }

        return $conditions === [] ? '' : 'HAVING '.implode(' AND ', $conditions);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function conditionWords(array $arguments): string
    {
        $words = [];

        foreach (['total_gt' => 'больше', 'total_gte' => 'не меньше', 'total_lt' => 'меньше', 'total_lte' => 'не больше'] as $key => $word) {
            if (isset($arguments[$key]) && is_numeric($arguments[$key])) {
                $words[] = $word.' '.NumberFormat::money((float) $arguments[$key], 0);
            }
        }

        return $words === [] ? '' : ' на сумму '.implode(' и ', $words);
    }

    /**
     * Количество для текста: «350», «35,84». Единица — «ед.»: у весовых товаров это килограммы, у штучных — штуки.
     *
     * Дробная часть не длиннее двух знаков: запятая и ровно три цифры («35,836») в ответах читаются как разряды тысяч
     * («35 836» — в тысячу раз больше), поэтому такая запись не выпускается. Точное значение остаётся в данных результата.
     */
    private function quantityText(float $quantity): string
    {
        if ($quantity == floor($quantity)) {
            return NumberFormat::number($quantity, 0);
        }

        // Совсем малое количество — четыре знака: «0,0040», а не «0».
        if (abs($quantity) < 0.01) {
            return NumberFormat::number($quantity, 4);
        }

        $text = NumberFormat::number($quantity, 2);
        $separator = NumberFormat::decimalSeparator();

        return rtrim(rtrim($text, '0'), $separator);
    }

    /** Ширина кассовой ленты в знаках: как узкая лента кассы, и в окне чата строка не уходит за край. */
    private const TAPE_WIDTH = 34;

    /**
     * Чек, как его печатает касса: магазин, номер, дата, позиции «количество × цена … сумма» и итог.
     *
     * Только то, что есть в данных: ни кассира, ни НДС, ни способа оплаты, ни покупателя здесь нет, и выдумывать их нельзя.
     * Цена за единицу — расчётная: сумма строки, делённая на количество.
     *
     * @param  array<string, mixed>  $receipt
     */
    private function tape(array $receipt): string
    {
        $width = self::TAPE_WIDTH;
        $rule = str_repeat('-', $width);
        $out = [];

        foreach ($this->wrapText(mb_strtoupper((string) $receipt['store']), $width) as $line) {
            $out[] = $this->centered($line, $width);
        }

        $out[] = $this->centered('ЧЕК', $width);

        // Номер — длинная строка без пробелов: режется по знакам и продолжается на следующей строке.
        $number = (string) $receipt['document_id'];
        $out[] = '№ '.mb_substr($number, 0, $width - 2);

        for ($rest = mb_substr($number, $width - 2); $rest !== ''; $rest = mb_substr($rest, $width)) {
            $out[] = mb_substr($rest, 0, $width);
        }

        $out[] = 'Дата: '.NumberFormat::date((string) $receipt['date']);
        $out[] = $rule;

        foreach ($receipt['lines'] as $index => $line) {
            foreach ($this->wrapText(($index + 1).'. '.$line['product'], $width, indent: '   ') as $nameLine) {
                $out[] = $nameLine;
            }

            $left = '   '.$this->quantityText($line['quantity']).' ед.'.($line['unit_price'] !== null ? ' × '.NumberFormat::number($line['unit_price'], 2) : '');
            $out[] = $this->spaced($left, NumberFormat::number($line['revenue'], 2), $width);
        }

        $out[] = $rule;
        $out[] = $this->spaced('ИТОГО', NumberFormat::money($receipt['total']), $width);
        // Одинаковые товары в чеке сложены в одну позицию; сколько строк было в чеке, называется рядом.
        $out[] = 'Позиций: '.$receipt['products_total'].((int) ($receipt['lines_count'] ?? 0) > (int) $receipt['products_total'] ? ' (строк в чеке: '.(int) $receipt['lines_count'].')' : '');

        if ($receipt['products_total'] > $receipt['products_shown']) {
            $out[] = 'Показаны первые '.$receipt['products_shown'].' позиций.';
        }

        foreach ($this->wrapText('Цена за ед. — расчётная: сумма ÷ кол-во.', $width) as $note) {
            $out[] = $note;
        }

        return implode("\n", $out);
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, int $width, string $indent = '', bool $break = false): array
    {
        $lines = [];
        $current = '';

        foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            while (mb_strlen($word) > $width - mb_strlen($indent)) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }

                $room = $width - ($lines === [] ? 0 : mb_strlen($indent));
                $lines[] = ($lines === [] ? '' : $indent).mb_substr($word, 0, $room);
                $word = mb_substr($word, $room);
            }

            $candidate = $current === '' ? ($lines === [] ? '' : $indent).$word : $current.' '.$word;

            if (mb_strlen($candidate) > $width) {
                $lines[] = $current;
                $current = $indent.$word;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    private function centered(string $text, int $width): string
    {
        return str_repeat(' ', max(0, intdiv($width - mb_strlen($text), 2))).$text;
    }

    private function spaced(string $left, string $right, int $width): string
    {
        return $left.str_repeat(' ', max(1, $width - mb_strlen($left) - mb_strlen($right))).$right;
    }

    /**
     * Ответ самого инструмента: чек целиком, таблицей. Модель его не пересказывает (catalog_answer): пересказ сжимал пятнадцать
     * позиций до трёх и терял номер и сумму каждой.
     *
     * @param  list<array<string, mixed>>  $receipts
     * @param  array<string, mixed>  $arguments
     */
    private function conclusion(array $receipts, int $matched, array $arguments): string
    {
        $parts = [sprintf(
            'Подходящих чеков%s: %s. %s.',
            $this->conditionWords($arguments),
            NumberFormat::number($matched, 0),
            $this->capitalized($this->selectionRule($this->orderOf($arguments), count($receipts), $arguments)),
        )];

        $detailed = array_values(array_filter($receipts, static fn (array $receipt): bool => $receipt['with_lines']));
        $others = array_values(array_filter($receipts, static fn (array $receipt): bool => ! $receipt['with_lines']));

        foreach ($detailed as $receipt) {
            $parts[] = "```receipt\n".$this->tape($receipt)."\n```";
        }

        if ($others !== []) {
            $rows = [];

            foreach ($others as $index => $receipt) {
                $rows[] = sprintf('%d. %s — %s — позиций: %d — **%s** (чек %s)', count($detailed) + $index + 1, NumberFormat::date($receipt['date']), $receipt['store'], $receipt['products_total'], NumberFormat::money($receipt['total']), $receipt['document_id']);
            }

            $parts[] = "Остальные подходящие чеки (без товаров; состав любого — по просьбе «покажи чек»):\n".implode("\n", $rows);
        }

        return implode("\n\n", $parts);
    }
}
