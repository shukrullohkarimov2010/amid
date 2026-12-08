<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Support\PackagingSize;
use App\Support\Transliteration;

/**
 * Слова названия товара, потерянные при сборке фильтра.
 *
 * Живой случай: на вопрос «Ramis 3л гель для стирки» модель передала в фильтр
 * только «ramis» и «гель» и отбросила фасовку и назначение. Подошло «Чистящее
 * средство для кухни Ramis 500мл Казан гель», и ответ — выручка 21,20 — был
 * выдан за выручку геля для стирки. Цифра честная, а предмет другой, поэтому
 * ни одна проверка чисел её не ловит.
 *
 * Защита смотрит на то, как название стоит в вопросе: от первого до последнего
 * слова, попавших в фильтр, плюс фасовка рядом и продолжение после «для».
 * Всё значимое внутри этого отрезка обязано быть в фильтре. Остальные слова
 * вопроса (период, показатель, магазин) названием не считаются и не проверяются.
 */
final class DroppedProductWordsGuard
{
    /**
     * Единицы фасовки. Штуки сюда не входят: «остаток меньше 5 шт» — порог, а не часть названия.
     */
    private const SIZE = '/^(\d+(?:[.,]\d+)?)\s*(мл|ml|л|l|кг|kg|гр|gr|г|g)$/u';

    /**
     * Предлоги, которыми название продолжается: «гель для стирки», «чай с бергамотом».
     */
    private const CONTINUATIONS = ['для', 'без', 'из', 'с', 'со'];

    /**
     * Слова, после которых называют товар: «по товару …», «артикул …».
     */
    private const PRODUCT_CUES = ['товар', 'товару', 'товара', 'товаре', 'позиции', 'позицию', 'позиция', 'артикул', 'бренду', 'бренда', 'марке', 'марки'];

    private const FILTER_OPERATORS = ['word_starts', 'words_start'];

    private const NAME_COLUMNS = ['product_name', 'name'];

    public function __construct(private readonly SubjectResolver $words) {}

    /**
     * Слова вопроса, которые стоят внутри названия товара, но в фильтре отсутствуют.
     *
     * @param  array<string, mixed>  $arguments  аргументы вызова инструмента
     * @return list<string>
     */
    public function dropped(string $question, array $arguments): array
    {
        $filterWords = $this->filterWords($arguments);

        if ($filterWords === []) {
            return [];
        }

        $tokens = $this->tokens($question);
        $significant = $this->words->questionWords($question);
        $matched = [];

        foreach ($tokens as $index => $token) {
            if ($this->isInFilter($token, $filterWords)) {
                $matched[] = $index;
            }
        }

        if ($matched === []) {
            return [];
        }

        $from = min($matched);
        $to = max($matched);

        // Два товара через союз («сравни тухм акция и тухм саховат»): вызов относится к одному из них, и слова другого
        // не его название. Проверяется тот отрезок между союзами, в который попало больше слов фильтра.
        $segments = [];

        foreach ($matched as $index) {
            $segments[$this->segmentOf($index, $tokens, $from)][] = $index;
        }

        if (count($segments) > 1) {
            uasort($segments, static fn (array $a, array $b): int => count($b) <=> count($a));
            $best = reset($segments);
            $from = min($best);
            $to = max($best);
        }

        if (isset($tokens[$from - 1]) && $tokens[$from - 1]['size']) {
            $from--;
        }

        if (isset($tokens[$to + 1]) && $tokens[$to + 1]['size']) {
            $to++;
        }

        if (isset($tokens[$to + 1], $tokens[$to + 2])
            && in_array($tokens[$to + 1]['text'], self::CONTINUATIONS, true)
            && ! $tokens[$to + 2]['size']) {
            $to += 2;
        }

        // «Гель на 5 л»: фасовка после «на» — тоже часть названия, а не слова вокруг него.
        if (isset($tokens[$to + 1], $tokens[$to + 2])
            && $tokens[$to + 1]['text'] === 'на'
            && $tokens[$to + 2]['size']) {
            $to += 2;
        }

        $dropped = [];

        // Слово, стоящее вплотную к названию, но в фильтр не попавшее, — тоже часть названия, если оно похоже на марку:
        // латиницей («Zzzqqq гель») или после слова «товар» («по товару Зиккурат гель»). Живой случай: «выручка по товару
        // Zzzqqq гель» отвечалась выручкой всех гелей — марка, которой нет в данных, молча отбрасывалась.
        foreach ([$from - 1, $to + 1] as $edge) {
            $token = $tokens[$edge] ?? null;

            if ($token === null || $token['size'] || $this->isInFilter($token, $filterWords)) {
                continue;
            }

            $afterCue = $edge < $from && isset($tokens[$edge - 1]) && in_array($tokens[$edge - 1]['text'], self::PRODUCT_CUES, true);

            if (preg_match('/^[a-z]{4,}$/', $token['text']) === 1 || ($afterCue && $this->isSignificant($token['text'], $significant))) {
                $dropped[] = $token['text'];
            }
        }

        for ($index = $from; $index <= $to; $index++) {
            $token = $tokens[$index];

            if ($this->isInFilter($token, $filterWords)) {
                continue;
            }

            if ($token['size'] || $this->isSignificant($token['text'], $significant)) {
                $dropped[] = $token['text'];
            }
        }

        return array_values(array_unique($dropped));
    }

    /**
     * Номер отрезка между союзами «и», «или», «против», в который попало слово.
     *
     * @param  list<array{text: string, size: bool}>  $tokens
     */
    private function segmentOf(int $index, array $tokens, int $from): int
    {
        $segment = 0;

        for ($position = $from; $position < $index; $position++) {
            if (in_array($tokens[$position]['text'], ['и', 'или', 'против', 'vs'], true)) {
                $segment++;
            }
        }

        return $segment;
    }

    /**
     * Аргументы вызова с потерянной фасовкой, возвращённой в фильтр.
     *
     * Фасовка названа в вопросе («гель на 5 л») и однозначна, поэтому модель не нужно просить об исправлении:
     * отказ с просьбой переделать вызов в живом чате заканчивался фразой «данные получены, но сформулировать ответ
     * не удалось». Слова названия так не чинятся — основа слова зависит от падежа, — их по-прежнему отклоняет защита.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function withDroppedSizes(string $question, array $arguments): array
    {
        $sizes = array_values(array_filter(
            $this->dropped($question, $arguments),
            static fn (string $word): bool => preg_match('/^\d+(?:\.\d+)?(?:мл|л|кг|г)$/u', $word) === 1,
        ));

        // Фасовка стоит в вопросе вдали от названия («а на 10 л есть гель»): в фильтре размера нет совсем, а вопрос его называет.
        // Порог («остаток меньше 5 л») PackagingSize фасовкой не считает.
        if ($sizes === [] && $this->filterWords($arguments) !== []
            && array_filter($this->filterWords($arguments), static fn (string $word): bool => preg_match(self::SIZE, $word) === 1) === []) {
            $spoken = PackagingSize::fromQuestion($question)?->spoken;

            if ($spoken !== null) {
                $sizes = [$this->canonical($spoken)];
            }
        }

        if ($sizes === []) {
            return $arguments;
        }

        foreach ((array) ($arguments['filters'] ?? []) as $index => $filter) {
            if (! is_array($filter)
                || ! in_array($filter['column'] ?? null, self::NAME_COLUMNS, true)
                || ! in_array($filter['operator'] ?? null, self::FILTER_OPERATORS, true)) {
                continue;
            }

            $values = array_values(array_filter((array) ($filter['value'] ?? []), 'is_scalar'));
            $arguments['filters'][$index] = [...$filter, 'operator' => 'words_start', 'value' => [...$values, ...$sizes]];

            return $arguments;
        }

        return $arguments;
    }

    /**
     * Слова фильтров по наименованию: «ramis», «3л», «гель».
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function filterWords(array $arguments): array
    {
        $filters = $arguments['filters'] ?? null;

        if (! is_array($filters)) {
            return [];
        }

        $words = [];

        foreach ($filters as $filter) {
            if (! is_array($filter)
                || ! in_array($filter['column'] ?? null, self::NAME_COLUMNS, true)
                || ! in_array($filter['operator'] ?? null, self::FILTER_OPERATORS, true)) {
                continue;
            }

            foreach ((array) ($filter['value'] ?? []) as $value) {
                if (is_scalar($value) && trim((string) $value) !== '') {
                    $words[] = $this->canonical((string) $value);
                }
            }
        }

        return $words;
    }

    /**
     * @param  array{text: string, size: bool}  $token
     * @param  list<string>  $filterWords
     */
    private function isInFilter(array $token, array $filterWords): bool
    {
        foreach ($filterWords as $word) {
            if ($token['size']) {
                if ($token['text'] === $word) {
                    return true;
                }

                continue;
            }

            foreach ([$word, ...Transliteration::variants($word)] as $form) {
                if (mb_strlen($form) >= 3 && str_starts_with($token['text'], $form)) {
                    return true;
                }

                if (mb_strlen($token['text']) >= 4 && str_starts_with($form, $token['text'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $significant  слова вопроса, способные называть товар
     */
    private function isSignificant(string $word, array $significant): bool
    {
        return in_array($word, $significant, true);
    }

    /**
     * Слова вопроса по порядку; число с единицей фасовки склеено в одно: «3 л» → «3л».
     *
     * @return list<array{text: string, size: bool}>
     */
    private function tokens(string $question): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?|\p{L}+(?:-\p{L}+)*/u', mb_strtolower($question), $found);

        $raw = $found[0];
        $tokens = [];

        for ($index = 0, $count = count($raw); $index < $count; $index++) {
            $text = $raw[$index];

            if (preg_match('/^\d/', $text) === 1 && isset($raw[$index + 1])
                && preg_match(self::SIZE, $text.$raw[$index + 1]) === 1) {
                $tokens[] = ['text' => $this->canonical($text.$raw[$index + 1]), 'size' => true];
                $index++;

                continue;
            }

            $tokens[] = ['text' => $text, 'size' => false];
        }

        return $tokens;
    }

    /**
     * Фасовка в одном написании: «3 л», «3L» и «3л» — одно и то же.
     */
    private function canonical(string $value): string
    {
        $value = mb_strtolower(trim($value));

        if (preg_match(self::SIZE, $value, $parts) !== 1) {
            return $value;
        }

        $unit = match ($parts[2]) {
            'l' => 'л',
            'ml' => 'мл',
            'kg' => 'кг',
            'gr', 'g' => 'г',
            'гр' => 'г',
            default => $parts[2],
        };

        return str_replace(',', '.', $parts[1]).$unit;
    }
}
