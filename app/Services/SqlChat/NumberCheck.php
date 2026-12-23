<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\Verification\AnswerExtractor;
use App\Support\NumberFormat;

/**
 * Проверка чисел в тексте модели по таблице результата.
 *
 * Три правила. Первое: число с n знаками обязано равняться значению таблицы, округлённому до n знаков (общая проверка проекта
 * допускает 1 % и пропускает «2,00 %» при 2,01). Второе: число, за которым стоит слово-единица («дней», «позиций», «магазинов»,
 * «чеков», «%», «сомони», «шт», «кг»), сверяется со значениями подходящего столбца, а не любого: «30 дней» при 16 в другом
 * столбце — ошибка. Третье: количества строк («33 позиции», «из 12 магазинов») берутся только из полного числа строк результата
 * (COUNT до предела строк), а не из таблицы-превью. Числа процентов и сумм, прошедшие проверку, переписываются в канонический
 * вид кода (два знака, разряды): модель не диктует точность. Подтверждёнными считаются и числа, которые видно не в ячейках:
 * сколько разных магазинов, категорий или поставщиков перечислено по строкам, номер магазина из вопроса и порог в днях из
 * самого запроса («за 30 дней», «меньше 14 дней»).
 */
final class NumberCheck
{
    private readonly AnswerExtractor $extractor;

    public function __construct(?AnswerExtractor $extractor = null)
    {
        $this->extractor = $extractor ?? new AnswerExtractor;
    }

    /**
     * @param  array<string, ColumnMeaning>  $meanings
     * @param  list<float>  $dayLimits  сроки в днях из условий запроса и длина периода
     * @return array{bad: list<string>, text: string}
     */
    public function check(string $text, SqlResult $result, array $meanings, string $question, int $totalRows, string $language, string $totals = '', array $dayLimits = []): array
    {
        $pools = $this->pools($result, $meanings, $totalRows);
        $any = $pools['any'];
        $exact = $pools['exact'];

        foreach ($this->extractor->extractNumbers($question) as $number) {
            $exact[] = abs($number);
            $dayLimits[] = abs($number);
        }
        $asked = [];
        preg_match_all('/(?<![\d.,])\d{1,2}(?!\d|[.,]\d)/u', $question, $asked);

        $masked = (string) preg_replace_callback([
            '~\b[a-z][a-z0-9+.\-]*://\S+~iu',
            '/\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?/u',
            '/\d{1,2}\.\d{1,2}\.\d{2,4}/u',
            '/\d{1,2}:\d{2}(?::\d{2})?/u',
            '/(?:топ|top)[\s\-–]*\d+/iu',
            '/^\s*\d+[.)]\s/mu',
            '/\b(?:19|20)\d{2}\s*(?:год|г\.|г\b)/iu',
            '/\d+\s*(?:-|–)?\s*(?:й|го|м|му|ой|ом)\b/u',
            // «Амид-9» — название, а не величина.
            '/амид[\s\-–]*\d{1,2}(?!\d)/iu',
        ], static fn (array $match): string => str_repeat('_', strlen($match[0])), $text);
        // «В магазине 9 …» при вопросе о магазине 9 — тоже название: число из вопроса сразу после слова «магазин».
        $masked = (string) preg_replace_callback(
            '/(?<=магазин |магазина |магазине |магазину )\d{1,2}(?!\d|[.,]\d|[\s\x{00A0}]\d{3})/iu',
            static fn (array $match): string => in_array($match[0], $asked[0], true) ? str_repeat('_', strlen($match[0])) : $match[0],
            $masked,
        );

        if (preg_match_all(AnswerExtractor::NUMBER_PATTERN, $masked, $matches, PREG_OFFSET_CAPTURE) === false) {
            return ['bad' => [], 'text' => $text];
        }

        $bad = [];
        $replacements = [];

        foreach ($matches[1] as [$literal, $offset]) {
            $number = $this->extractor->normalizeNumber($literal);

            if ($number === null) {
                continue;
            }

            $trailing = mb_substr(substr($masked, $offset + strlen($literal)), 0, 24);
            $decimals = preg_match('/[.,](\d+)$/', $literal, $digits) === 1 ? strlen($digits[1]) : 0;

            if ($language === 'ru' && preg_match('/^\d{1,3},\d{3}$/', $literal) === 1) {
                $number = (float) str_replace(',', '.', $literal);
            } elseif (preg_match('/^\d{1,3}(?:,\d{3})+$/', $literal) === 1) {
                $decimals = 0;
            }

            $kind = $this->unitWord($trailing);
            $hasUnit = $kind !== null || preg_match('/^\s*(?:₽|руб|коп|млн|тыс|млрд|процент)/iu', $trailing) === 1;
            $isYear = $number >= 1900 && $number <= 2100 && $decimals === 0 && ! $hasUnit;

            if ($isYear || (! $hasUnit && $decimals === 0 && abs($number) < 100)) {
                continue;
            }

            $scale = preg_match('/^\s*(тыс|млн|млрд)/iu', $trailing, $word) === 1 ? match (mb_strtolower($word[1])) {
                'тыс' => 1_000.0,
                'млн' => 1_000_000.0,
                default => 1_000_000_000.0,
            } : 1.0;
            $number = abs($number);
            $values = $kind === null ? $any : $pools[$kind];
            $prefix = substr($masked, 0, $offset);
            // «Показаны 10 категорий» говорит о строках перед глазами, а не обо всех найденных.
            if (in_array($kind, ['rows', 'stores', 'suppliers', 'categories'], true)
                && preg_match('/(?:показан\p{L}*|перечислен\p{L}*|приведен\p{L}*|первы[хе])[\s:–-]*$/iu', $prefix) === 1) {
                $values = [...$values, (float) count($result->rows)];
            }
            // Срок как условие («за 30 дней», «меньше 14 дней») берётся из запроса, а не из ячеек; «продажи были 30 дней» — из ячеек.
            if ($kind === 'days'
                && preg_match('/(?<![\p{L}])(?:за(?: последни[ех])?|последни[ех]|(?:меньше|менее|больше|более|дольше)(?: чем)?(?: на)?|свыше|порог\p{L}*(?: в)?|в течение|горизонт\p{L}*(?: в)?|период\p{L}*(?: в)?)\s*$/iu', $prefix) === 1) {
                $values = [...$values, ...$dayLimits];
            }
            $negative = preg_match('/(?:[−-]|(?:снижение|снизил\p{L}*|упал\p{L}*|падение|уменьшил\p{L}*)\s+(?:на\s+)?)$/iu', $prefix) === 1;
            $positive = preg_match('/(?:\+|(?:рост|вырос\p{L}*|увеличил\p{L}*)\s+(?:на\s+)?)$/iu', $prefix) === 1;
            $matching = [];

            foreach ($values as $signed) {
                if (($negative && $signed > 0) || ($positive && $signed < 0)) {
                    continue;
                }
                $value = abs($signed);
                if (abs(round($value / $scale, $decimals) - $number) < 1e-6) {
                    $matching[] = $value;
                }
            }

            $hit = $this->pick($matching, $number * $scale, in_array($kind, ['percent', 'money'], true));

            if ($hit === null && $kind === null) {
                foreach ($exact as $candidate) {
                    if (abs($candidate - $number * $scale) < 0.005 || abs($candidate - $number) < 0.005) {
                        $hit = $candidate;

                        break;
                    }
                }
            }

            // Итог, который посчитал и показывает код («Продано — 3 557 шт.»), модель вправе повторить вместе с единицей.
            if ($hit === null) {
                foreach ($totals === '' ? [] : $this->extractor->extractNumbers($totals) as $candidate) {
                    if (abs(abs($candidate) - $number * $scale) < 0.005) {
                        $hit = abs($candidate);

                        break;
                    }
                }
            }

            if ($hit === null) {
                $bad[] = $literal;

                continue;
            }

            // Проценты и суммы пишет код: два знака и разряды, как в таблице.
            if (in_array($kind, ['percent', 'money'], true) && $scale === 1.0) {
                $replacements[] = [$offset, strlen($literal), $this->canonical($hit, $language)];
            }
        }

        $bad = array_values(array_unique($bad));

        if ($bad !== []) {
            return ['bad' => $bad, 'text' => $text];
        }

        foreach (array_reverse($replacements) as [$offset, $length, $canonical]) {
            $text = substr_replace($text, $canonical, $offset, $length);
        }

        return ['bad' => [], 'text' => $text];
    }

    /**
     * Значение таблицы, которое стоит за числом. Равное точно берётся сразу. Несколько разных значений, округляющихся к
     * одному числу, мешают только там, где код переписывает число (проценты и суммы): «3 дня» при ячейке 2,7 и сроке 3 —
     * подтверждённое число.
     *
     * @param  list<float>  $matching
     */
    private function pick(array $matching, float $written, bool $rewritten): ?float
    {
        foreach ($matching as $value) {
            if (abs($value - $written) < 1e-9) {
                return $value;
            }
        }

        if ($rewritten && count(array_unique(array_map(static fn (float $value): string => number_format($value, 2, '.', ''), $matching))) > 1) {
            return null;
        }

        return $matching[0] ?? null;
    }

    private function canonical(float $value, string $language): string
    {
        return NumberFormat::number($value, 2, $language, "\u{00A0}");
    }

    /**
     * Пул значений, с которыми сверяется число по слову-единице рядом с ним.
     *
     * @param  array<string, ColumnMeaning>  $meanings
     * @return array<string, list<float>>
     */
    private function pools(SqlResult $result, array $meanings, int $totalRows): array
    {
        $pools = ['any' => [], 'exact' => [], 'percent' => [], 'money' => [], 'kg' => [], 'pcs' => [], 'days' => [], 'rows' => [(float) $totalRows], 'stores' => [], 'checks' => [], 'suppliers' => [], 'categories' => [], 'documents' => []];

        foreach ($result->rows as $row) {
            foreach ($row as $name => $cell) {
                if (is_numeric($cell)) {
                    $value = (float) $cell;
                    $pools['any'][] = $value;
                    $meaning = $meanings[$name] ?? null;
                    // «Чеков за 30 дней» — это чеки: срок в подписи не делает колонку сроком.
                    $label = (string) preg_replace('/(?<!\p{L})(?:за|в течение)\s+(?:последни[ех]\s+)?\d*\s*(?:дн\p{L}*|день|суток|сутки)(?!\p{L})/u', '', mb_strtolower($name.' '.($meaning?->title ?? '')));

                    if ($meaning?->kind === ColumnMeaning::PERCENT) {
                        $pools['percent'][] = $value;
                    }
                    if ($meaning?->kind === ColumnMeaning::MONEY) {
                        $pools['money'][] = $value;
                    }
                    if ($meaning?->kind === ColumnMeaning::QUANTITY) {
                        $unit = $meaning->unit ?? $row['unit'] ?? null;
                        if (in_array($unit, ['кг', 'шт'], true)) {
                            $pools[$unit === 'кг' ? 'kg' : 'pcs'][] = $value;
                        }
                    }
                    if (! in_array($meaning?->kind, [ColumnMeaning::COUNT, ColumnMeaning::NUMBER], true)) {
                        continue;
                    }
                    // Только сроки: «чеков в день» и «день недели» — не количество дней.
                    if (preg_match('/(?:^|[_ ])days?(?:$|[_ ])|дн|день|длительност/u', $label) === 1
                        && preg_match('/per[_ ]?day|(?:в|за|на) (?:день|сутки)|день недели|weekday/u', $label) !== 1) {
                        $pools['days'][] = $value;

                        continue;
                    }
                    foreach ([
                        'rows' => 'позиц|товар|sku|lines|items|rows|строк|запис',
                        'stores' => 'store|магазин|точк',
                        'checks' => 'check|чек|receipt',
                        'suppliers' => 'supplier|поставщик',
                        'categories' => 'categor|катег',
                        'documents' => 'document|док|накладн',
                    ] as $pool => $pattern) {
                        if (preg_match('/'.$pattern.'/u', $label) === 1 && ! str_contains($label, 'store_number')) {
                            $pools[$pool][] = $value;
                        }
                    }
                } elseif (is_string($cell)) {
                    foreach ($this->extractor->extractNumbers($cell) as $number) {
                        $pools['exact'][] = abs($number);
                    }
                }
            }
        }

        // Одна строка — один магазин (категория, поставщик): «из 20 магазинов» — это число строк результата.
        foreach ($result->columns as $name) {
            $cells = array_column($result->rows, $name);

            if ($cells === [] || array_filter($cells, static fn (mixed $cell): bool => ! is_string($cell) || $cell === '' || is_numeric($cell)) !== []
                || count(array_unique($cells)) !== count($cells)) {
                continue;
            }

            $label = mb_strtolower($name.' '.($meanings[$name]->title ?? ''));
            foreach (['stores' => 'store|магазин|точк', 'suppliers' => 'supplier|поставщик', 'categories' => 'categor|катег', 'documents' => 'document|док|накладн'] as $pool => $pattern) {
                if (preg_match('/'.$pattern.'/u', $label) === 1) {
                    $pools[$pool][] = (float) $totalRows;
                }
            }
        }

        return $pools;
    }

    /**
     * Какому смыслу принадлежит число по слову, которое стоит сразу за ним.
     */
    private function unitWord(string $trailing): ?string
    {
        return match (true) {
            preg_match('/^\s*(?:%|процент)/iu', $trailing) === 1 => 'percent',
            preg_match('/^\s*(?:сомони)/iu', $trailing) === 1 => 'money',
            preg_match('/^\s*(?:кг|килограмм)/iu', $trailing) === 1 => 'kg',
            preg_match('/^\s*(?:шт(?![\p{L}])|штук)/iu', $trailing) === 1 => 'pcs',
            preg_match('/^\s*(?:дн(?:я|ей|и|ём)?(?![\p{L}])|день|суток|сутки)/iu', $trailing) === 1 => 'days',
            preg_match('/^\s*(?:позици|наименован|артикул|строк|запис|товар)/iu', $trailing) === 1 => 'rows',
            preg_match('/^\s*(?:магазин|точк)/iu', $trailing) === 1 => 'stores',
            preg_match('/^\s*чек/iu', $trailing) === 1 => 'checks',
            preg_match('/^\s*поставщик/iu', $trailing) === 1 => 'suppliers',
            preg_match('/^\s*категори/iu', $trailing) === 1 => 'categories',
            preg_match('/^\s*(?:документ|накладн)/iu', $trailing) === 1 => 'documents',
            default => null,
        };
    }
}
