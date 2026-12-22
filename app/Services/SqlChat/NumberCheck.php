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
 * вид кода (два знака, разряды): модель не диктует точность.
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
     * @return array{bad: list<string>, text: string}
     */
    public function check(string $text, SqlResult $result, array $meanings, string $question, int $totalRows, string $language, string $totals = ''): array
    {
        $pools = $this->pools($result, $meanings, $totalRows);
        $any = $pools['any'];
        $exact = $pools['exact'];

        foreach ($this->extractor->extractNumbers($question) as $number) {
            $exact[] = abs($number);
        }

        $masked = (string) preg_replace_callback([
            '~\b[a-z][a-z0-9+.\-]*://\S+~iu',
            '/\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?/u',
            '/\d{1,2}\.\d{1,2}\.\d{2,4}/u',
            '/\d{1,2}:\d{2}(?::\d{2})?/u',
            '/(?:топ|top)[\s\-–]*\d+/iu',
            '/^\s*\d+[.)]\s/mu',
            '/\b(?:19|20)\d{2}\s*(?:год|г\.|г\b)/iu',
            '/\d+\s*(?:-|–)?\s*(?:й|го|м|му|ой|ом)\b/u',
        ], static fn (array $match): string => str_repeat('_', strlen($match[0])), $text);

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
            $negative = preg_match('/(?:[−-]|(?:снижение|снизил\p{L}*|упал\p{L}*|падение|уменьшил\p{L}*)\s+(?:на\s+)?)$/iu', $prefix) === 1;
            $positive = preg_match('/(?:\+|(?:рост|вырос\p{L}*|увеличил\p{L}*)\s+(?:на\s+)?)$/iu', $prefix) === 1;
            $hit = null;

            foreach ($values as $signed) {
                if (($negative && $signed > 0) || ($positive && $signed < 0)) {
                    continue;
                }
                $value = abs($signed);
                if (abs(round($value / $scale, $decimals) - $number) < 1e-6) {
                    if ($hit !== null && round($hit, 2) !== round($value, 2)) {
                        $hit = null;
                        break;
                    }
                    $hit = $value;
                }
            }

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
                    $label = mb_strtolower($name.' '.($meaning?->title ?? ''));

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
                    if (preg_match('/(?:^|[_ ])days?(?:$|[_ ])|дн|день|длительност/u', $label) === 1) {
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
