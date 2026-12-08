<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\DTO\ToolCall;

/**
 * Происхождение названий, которые модель передаёт инструментам.
 *
 * Проверка намеренно мягкая: она не требует дословного совпадения, потому
 * что модель законно приводит слово к начальной форме («шампуни» → «шампунь»)
 * и дополняет название официальным («напитки» → «Напитки безалкогольные»).
 * Отклоняется лишь то, что не связано с разговором ни одним значимым словом:
 * поиск «молоток» на вопрос о Казани, товар из примера в схеме аргументов,
 * категория из общих представлений модели о торговле.
 *
 * Строгость здесь дороже полноты. Ложный отказ модель видит текстом ошибки
 * и исправляет следующим вызовом; пропущенная выдумка превращается в ответ
 * про другой товар, внешне неотличимый от правильного.
 */
final class TextProvenanceChecker
{
    /**
     * Слова короче этого длины значимыми не считаются: предлоги, частицы,
     * единицы измерения.
     */
    private const MIN_WORD_LENGTH = 4;

    /**
     * Сколько первых букв должно совпасть, чтобы слова считались одним.
     *
     * Четырёх достаточно: русские слова расходятся окончаниями, а не
     * началом. Сравнение по пяти буквам уже подводило — «Химки» из аргумента
     * не совпало с «Химках» из вопроса, и правильный вызов был отклонён
     * собственной защитой.
     */
    private const PREFIX_LENGTH = 4;

    /**
     * На сколько букв слово вправе отличаться от источника окончанием.
     *
     * Без этого ограничения совпадения начала хватало бы любому длинному
     * слову: «молоко» и «молоток» сходятся первыми четырьмя буквами, и
     * выдуманный товар прошёл бы по случайному созвучию.
     */
    private const MAX_ENDING_DIFFERENCE = 2;

    /**
     * Найти значения аргументов, не связанные с разговором.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $fields  аргументы, которые нужно проверить
     * @param  array<int, ToolCall>  $previousCalls
     * @return array<string, string> имя аргумента => значение без источника
     */
    public function findUngrounded(array $arguments, array $fields, string $query, array $previousCalls): array
    {
        $haystack = mb_strtolower($query);

        foreach ($previousCalls as $call) {
            if (is_array($call->result)) {
                $haystack .= ' '.mb_strtolower((string) json_encode(
                    $call->result,
                    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                ));
            }
        }

        $haystackWords = $this->words($haystack);
        $ungrounded = [];

        foreach ($fields as $field) {
            $value = $arguments[$field] ?? null;

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            if (! $this->isGrounded($value, $haystack, $haystackWords)) {
                $ungrounded[$field] = $value;
            }
        }

        return $ungrounded;
    }

    /**
     * @param  list<string>  $haystackWords
     */
    private function isGrounded(string $value, string $haystack, array $haystackWords): bool
    {
        $normalized = mb_strtolower(trim($value));

        // Точное вхождение — самый частый и самый надёжный случай:
        // артикул MILK-00013, код склада S01, название целиком.
        if (str_contains($haystack, $normalized)) {
            return true;
        }

        // Артикул проверяется только дословно. Совпадения по буквенной части
        // недостаточно: MILK-00013 и MILK-99999 — разные товары, и второй,
        // если он существует, вернёт настоящие данные о том, о чём не
        // спрашивали. Ошибка такого рода в ответе неотличима от правды.
        if ($this->looksLikeCode($normalized)) {
            return false;
        }

        $words = $this->words($normalized);

        if ($words === []) {
            // Значимых слов нет вовсе (короткий код, одни цифры), а точного
            // вхождения не нашлось — источника нет.
            return false;
        }

        // Достаточно одного связанного слова: модель вправе дополнить
        // название официальным продолжением, которого в вопросе не было.
        foreach ($words as $word) {
            foreach ($haystackWords as $candidate) {
                if ($this->sameWord($word, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Похоже ли значение на код: артикул, номер заказа, код склада.
     *
     * Признак — цифровая часть из двух и более цифр рядом с буквенной.
     * Наименование товара под это правило не подпадает: там цифры идут
     * вместе с единицами измерения и словами.
     */
    private function looksLikeCode(string $value): bool
    {
        return preg_match('/^\p{L}{0,12}[-_\s]?\d{2,}[\p{L}\d\-_]*$/u', trim($value)) === 1;
    }

    /**
     * Одно ли это слово с точностью до окончания.
     *
     * Совпадение начала обязательно, но его одного мало: слова должны быть
     * ещё и сопоставимой длины, иначе «молоток» сойдёт за «молоко».
     */
    private function sameWord(string $word, string $candidate): bool
    {
        $common = $this->commonPrefixLength($word, $candidate);

        if ($common < self::PREFIX_LENGTH) {
            return false;
        }

        $shorter = min(mb_strlen($word), mb_strlen($candidate));

        return $common >= $shorter - self::MAX_ENDING_DIFFERENCE;
    }

    private function commonPrefixLength(string $first, string $second): int
    {
        $limit = min(mb_strlen($first), mb_strlen($second));
        $common = 0;

        while ($common < $limit && mb_substr($first, $common, 1) === mb_substr($second, $common, 1)) {
            $common++;
        }

        return $common;
    }

    /**
     * Значимые слова текста.
     *
     * Числа отбрасываются: они проверяются отдельно и по другим правилам —
     * NumericProvenanceChecker.
     *
     * @return list<string>
     */
    private function words(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return [];
        }

        $words = [];

        foreach ($parts as $part) {
            if (mb_strlen($part) < self::MIN_WORD_LENGTH || is_numeric($part)) {
                continue;
            }

            $words[] = $part;
        }

        return array_values(array_unique($words));
    }
}
