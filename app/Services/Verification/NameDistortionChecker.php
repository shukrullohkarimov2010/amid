<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\DTO\ToolCall;

/**
 * Названия в ответе не должны отличаться от тех, что вернул инструмент.
 *
 * Наблюдалось так: витрина вернула «Масло подсолнечное „Славица“ 5 кг»,
 * а в ответе оказалось «Славика». Одна буква — но это другое имя марки,
 * и закупщик пойдёт искать несуществующего поставщика.
 *
 * Существующая проверка названий ищет пропущенные: она следит, чтобы товар
 * из результата вообще был упомянут. Искажённое название её проходит —
 * упоминание есть, просто неверное.
 *
 * Проверяются закавыченные фрагменты: марки и торговые наименования пишут
 * в кавычках, и именно там искажение и опасно, и заметно. Свободный текст
 * не трогается — модель вправе пересказывать словами.
 */
final class NameDistortionChecker
{
    /**
     * Максимальное расстояние правки, при котором фрагменты считаются
     * искажением друг друга, а не разными названиями.
     *
     * Две правки покрывают опечатку и подмену буквы; на большем расстоянии
     * это уже другое слово, и объявлять его искажением значило бы угадывать.
     */
    private const MAX_EDIT_DISTANCE = 2;

    /**
     * Короткие фрагменты не проверяются: на трёх буквах расстояние в две
     * правки превращает любое слово в любое другое.
     */
    private const MIN_LENGTH = 5;

    /**
     * Сколько букв слова обязаны совпасть, чтобы речь шла об одном слове
     * в разных падежах. Короче — это разные слова.
     */
    private const MIN_STEM = 4;

    /** Падежное окончание длиннее трёх букв в русском не встречается. */
    private const MAX_ENDING = 3;

    /**
     * Буквы, из которых состоят падежные окончания: гласные и согласные
     * «й», «ь», «м», «х», «с». Подмена буквы внутри основы («ц» → «к»)
     * в этот набор не попадает — на том и держится различение.
     */
    private const ENDING_LETTERS = 'аеёиоуыэюяйьмхс';

    /**
     * Искажённые названия: фрагмент из ответа => как он записан в данных.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, string>
     */
    public function findDistorted(string $response, array $toolCalls): array
    {
        $known = $this->quotedFragments($this->toolText($toolCalls));

        if ($known === []) {
            return [];
        }

        $distorted = [];

        foreach ($this->quotedFragments($response) as $fragment) {
            if (mb_strlen($fragment) < self::MIN_LENGTH) {
                continue;
            }

            // Точное совпадение — норма, проверять нечего.
            if (in_array($this->normalize($fragment), array_map(
                fn (string $item): string => $this->normalize($item),
                $known,
            ), true)) {
                continue;
            }

            $closest = $this->closest($fragment, $known);

            if ($closest !== null) {
                $distorted[$fragment] = $closest;
            }
        }

        return $distorted;
    }

    /**
     * Ближайшее известное название, если оно отличается лишь опечаткой.
     *
     * @param  list<string>  $known
     */
    private function closest(string $fragment, array $known): ?string
    {
        $normalized = $this->normalize($fragment);
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($known as $candidate) {
            $candidateNormalized = $this->normalize($candidate);

            // Сравнение осмысленно только для фрагментов сопоставимой длины:
            // короткое слово внутри длинного названия — не искажение.
            if (abs(mb_strlen($candidateNormalized) - mb_strlen($normalized)) > self::MAX_EDIT_DISTANCE) {
                continue;
            }

            // Склонение — не искажение.
            //
            // «В „Гипермаркете Краснодар" выручка выше» — правильная русская
            // фраза, и в ней название стоит в предложном падеже. Проверка
            // видела расстояние в одну правку и блокировала ответ целиком:
            // на живом прогоне так пропал весь ответ на вопрос о том, что
            // улучшить в магазине. Пользователь увидел пустоту.
            if ($this->isInflection($normalized, $candidateNormalized)) {
                continue;
            }

            $distance = levenshtein($normalized, $candidateNormalized);

            if ($distance > 0 && $distance <= self::MAX_EDIT_DISTANCE && $distance < $bestDistance) {
                $best = $candidate;
                $bestDistance = $distance;
            }
        }

        return $best ?? $this->sharingALongBeginning($normalized, $known);
    }

    /**
     * Название, которому искажённый фрагмент принадлежит по началу слова.
     *
     * Расстояние Левенштейна в PHP считается по байтам, а русская буква занимает два:
     * порог «две правки» на деле означает одну букву. Прогон 03.10.2026: «Заморозь»
     * в ответе стала «Заморья» — три буквы, и проверка её не увидела. Длинное
     * название, чьё начало (не меньше шести десятых и не короче четырёх букв) совпадает
     * с известным, а продолжение другое, — тот же случай: слово то же, марка чужая.
     *
     * Короткие названия сюда не попадают: на пяти буквах и менее общее начало
     * ничего не доказывает.
     *
     * @param  list<string>  $known
     */
    private function sharingALongBeginning(string $normalized, array $known): ?string
    {
        if (mb_strlen($normalized) < 6) {
            return null;
        }

        $best = null;
        $bestPrefix = 0;

        foreach ($known as $candidate) {
            $candidateNormalized = $this->normalize($candidate);

            if (mb_strlen($candidateNormalized) < 6 || abs(mb_strlen($candidateNormalized) - mb_strlen($normalized)) > 3) {
                continue;
            }

            if ($this->isInflection($normalized, $candidateNormalized) || $this->differsByATailOnly($normalized, $candidateNormalized)) {
                continue;
            }

            $prefix = 0;
            $left = mb_str_split($normalized);
            $right = mb_str_split($candidateNormalized);

            while ($prefix < count($left) && $prefix < count($right) && $left[$prefix] === $right[$prefix]) {
                $prefix++;
            }

            $needed = max(self::MIN_STEM, (int) ceil(0.6 * min(count($left), count($right))));

            if ($prefix >= $needed && $prefix < min(count($left), count($right)) + 1 && $prefix > $bestPrefix) {
                $best = $candidate;
                $bestPrefix = $prefix;
            }
        }

        return $best;
    }

    /**
     * Каждое слово одного названия — начало слова другого, с хвостом до трёх букв.
     *
     * «Гипермаркетов Север» и «Гипермаркет Север»: окончание множественного числа
     * («-ов», «-ей», «-ами») в набор окончательных букв не входит, но слово то же.
     * Подмена внутри основы («Заморозь» → «Заморья») под это условие не попадает:
     * ни одно из слов не является началом другого.
     */
    private function differsByATailOnly(string $left, string $right): bool
    {
        $leftWords = preg_split('/\s+/u', $left) ?: [];
        $rightWords = preg_split('/\s+/u', $right) ?: [];

        if (count($leftWords) !== count($rightWords)) {
            return false;
        }

        foreach ($leftWords as $index => $word) {
            [$short, $long] = mb_strlen($word) <= mb_strlen($rightWords[$index]) ? [$word, $rightWords[$index]] : [$rightWords[$index], $word];

            if (! str_starts_with($long, $short) || mb_strlen($long) - mb_strlen($short) > self::MAX_ENDING) {
                return false;
            }
        }

        return true;
    }

    /**
     * Закавыченные фрагменты текста: «Славица», "Славица".
     *
     * @return list<string>
     */
    private function quotedFragments(string $text): array
    {
        $fragments = [];

        foreach (['/«([^»]{2,80})»/u', '/„([^“]{2,80})“/u', '/"([^"]{2,80})"/u'] as $pattern) {
            if (preg_match_all($pattern, $text, $matches) !== false) {
                foreach ($matches[1] as $match) {
                    $fragment = trim($match);

                    if ($fragment !== '') {
                        $fragments[] = $fragment;
                    }
                }
            }
        }

        return array_values(array_unique($fragments));
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function toolText(array $toolCalls): string
    {
        $text = '';

        foreach ($toolCalls as $call) {
            if (is_array($call->result)) {
                // JSON_UNESCAPED_SLASHES обязателен: без него «ж/б» попадает
                // в текст как «ж\/б», отличается от ответа ровно на один знак
                // и объявляется искажением марки. Проверка подлинности имён
                // не должна зависеть от того, как их сериализовали.
                $text .= ' '.json_encode(
                    $call->result,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
                );
            }
        }

        return $text;
    }

    /**
     * Регистр и лишние пробелы различием не считаются: спор об этом
     * заблокировал бы верные ответы.
     */
    /**
     * Различаются ли названия только падежным окончанием.
     *
     * Русский текст склоняет названия, и требовать именительного падежа
     * значило бы требовать плохого языка: «в „Гипермаркете Краснодар"»
     * пишется именно так. Отличить склонение от подмены буквы можно
     * по тому, ЧЕМ различаются хвосты слов.
     *
     * Окончание состоит из гласных и небольшого набора согласных, которыми
     * оканчиваются падежные формы: «-е», «-ом», «-ах», «-ями». Подмена же
     * задевает согласную внутри основы: «Славица» → «Славика» отличается
     * буквой «ц»/«к», и такой хвост окончанием быть не может. Поэтому
     * условие двустороннее: оба хвоста обязаны состоять только из
     * окончательных букв — иначе это разные слова.
     */
    private function isInflection(string $fragment, string $candidate): bool
    {
        $left = preg_split('/\s+/u', $fragment) ?: [];
        $right = preg_split('/\s+/u', $candidate) ?: [];

        if (count($left) !== count($right) || $left === []) {
            return false;
        }

        foreach ($left as $index => $word) {
            if (! $this->sameWordDeclined($word, $right[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Одно и то же слово в разных падежах.
     */
    private function sameWordDeclined(string $left, string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        $common = 0;
        $leftChars = mb_str_split($left);
        $rightChars = mb_str_split($right);

        while ($common < count($leftChars) && $common < count($rightChars)
            && $leftChars[$common] === $rightChars[$common]) {
            $common++;
        }

        // Общая часть короче основы — это разные слова, а не падежи.
        if ($common < self::MIN_STEM) {
            return false;
        }

        $leftTail = mb_substr($left, $common);
        $rightTail = mb_substr($right, $common);

        return $this->looksLikeEnding($leftTail) && $this->looksLikeEnding($rightTail);
    }

    /**
     * Похож ли хвост слова на падежное окончание.
     */
    private function looksLikeEnding(string $tail): bool
    {
        return mb_strlen($tail) <= self::MAX_ENDING
            && preg_match('/^['.self::ENDING_LETTERS.']*$/u', $tail) === 1;
    }

    private function normalize(string $value): string
    {
        // Обратные слэши убираются на случай, если экранирование всё же
        // просочилось: они принадлежат формату хранения, а не названию.
        $clean = str_replace('\\', '', $value);

        // Разряды числа внутри названия различием не считаются: в данных «Язык говяжий 5435 АмидФуд», а русский
        // текст пишет «5 435». Живой вопрос «какие товары залежались» блокировался целиком из-за этого пробела.
        $clean = (string) preg_replace('/(?<=\d)[\s\x{00A0}\x{202F}]+(?=\d)/u', '', $clean);

        // Пробел вокруг кавычки внутри названия — тоже не различие: в данных «Торт"А" Браво», а в ответе «Торт "А" Браво».
        $clean = (string) preg_replace('/\s*(["«»„“”])\s*/u', '$1', $clean);

        return mb_strtolower(trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $clean)));
    }
}
