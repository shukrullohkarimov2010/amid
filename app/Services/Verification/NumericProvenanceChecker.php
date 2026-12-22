<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\DTO\ToolCall;

/**
 * Проверка происхождения чисел в ответе.
 *
 * Существующие проверки отвечают на вопрос «есть ли в ответе данные из
 * инструмента». Этот класс отвечает на обратный и куда более важный:
 * «нет ли в ответе чисел, которых в данных не было». Именно так выглядит
 * галлюцинация в аналитике — не пропущенная цифра, а появившаяся ниоткуда
 * и звучащая совершенно правдоподобно.
 *
 * Проверяются только существенные числа: денежные суммы, проценты и всё,
 * что крупнее ста или имеет дробную часть. Порядковые «топ-10», «за 3 месяца»
 * и годы пропускаются — они describe структуру ответа, а не данные,
 * и придирка к ним привела бы к блокировке правильных ответов.
 */
final class NumericProvenanceChecker
{
    /**
     * Допустимое относительное расхождение — компенсирует округление
     * при пересказе («1 234 567,89» → «1,23 млн»).
     */
    private const RELATIVE_TOLERANCE = 0.01;

    private const ABSOLUTE_TOLERANCE = 0.01;

    /**
     * Ниже этого значения целое число без знака процента считается
     * структурным (количество позиций, номер пункта) и не проверяется.
     */
    private const MATERIALITY_THRESHOLD = 100.0;

    /**
     * Множители, с которыми модель пересказывает крупные суммы.
     */
    private const SCALES = [1.0, 1000.0, 1000000.0, 1000000000.0];

    public function __construct(private readonly AnswerExtractor $extractor) {}

    /**
     * Найти числа, отсутствующие в результатах инструментов.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<string> числа в том виде, в каком они встретились в ответе
     */
    public function findUnsourced(string $response, array $toolCalls, string $userQuery = ''): array
    {
        $allowed = $this->allowedValues($toolCalls, $userQuery);

        if ($allowed === []) {
            // Инструменты не возвращали чисел — проверять не с чем.
            // Отсутствие данных ловится другими проверками.
            return [];
        }

        $unsourced = [];

        foreach ($this->materialNumbers($response) as $literal => $readings) {
            if (! $this->isAnySupported($readings, $allowed)) {
                // Приведение обязательно: PHP превращает числовой строковый
                // ключ вроде «20» в int, и наружу утёк бы смешанный тип.
                $unsourced[] = (string) $literal;
            }
        }

        return array_values(array_unique($unsourced));
    }

    /**
     * Найти числа в аргументах вызова, у которых нет источника.
     *
     * Обратная задача к findUnsourced: там проверяется, что модель не
     * выдумала цифру в ответе, здесь — что она не выдумала её во входных
     * данных инструмента. Разница существенна для калькулятора: значения
     * в него передаёт сама модель, и без этой проверки выдуманная сумма
     * вернулась бы результатом вычисления, то есть с видом подтверждённой
     * источником.
     *
     * Источником считаются только результаты предыдущих вызовов и вопрос
     * пользователя — аргументы прошлых вызовов намеренно не в счёт, иначе
     * выдумку можно было бы «отмыть», подставив её сперва в любой фильтр.
     *
     * @param  array<string, mixed>  $arguments  аргументы проверяемого вызова
     * @param  array<int, ToolCall>  $previousCalls  вызовы, уже выполненные в этом запросе
     * @param  float  $threshold  ниже этого значения число считается константой пересчёта
     * @return list<string> числа, для которых источник не найден
     */
    public function findUngroundedArguments(
        array $arguments,
        array $previousCalls,
        string $userQuery = '',
        float $threshold = 1000.0,
    ): array {
        $allowed = [];

        foreach ($previousCalls as $call) {
            if (is_array($call->result)) {
                $this->collect($call->result, $allowed);
            }
        }

        foreach ($this->extractor->extractNumbers($userQuery) as $number) {
            $allowed[] = $number;
        }

        $allowed = $this->withScaledVariants($allowed);
        if (preg_match('/\b(?:на|с)\s+(?:каждую\s+|каждой\s+|одну\s+|одной\s+)?тысяч[уи]\b/iu', $userQuery) === 1) {
            $allowed[] = 1000.0;
        }

        $candidates = [];
        $this->collect($arguments, $candidates);

        $ungrounded = [];

        foreach ($candidates as $value) {
            if (abs($value) < $threshold) {
                continue;
            }

            if (! $this->isSupported($value, $allowed)) {
                $ungrounded[] = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
            }
        }

        return array_values(array_unique($ungrounded));
    }

    /**
     * Существенные числа в ответе, не пришедшие из вопроса пользователя.
     *
     * Нужен для случая, когда инструменты не вызывались вовсе: тогда
     * источника нет ни у одного числа, и findUnsourced() здесь неприменим —
     * он выходит раньше, не найдя ни одного допустимого значения.
     *
     * @return list<string>
     */
    public function statesMaterialNumbers(string $response, string $userQuery = ''): array
    {
        // Числа из вопроса агент вправе повторить: «продажи за 180 дней»
        // в ответе — это эхо формулировки, а не утверждение о данных.
        $fromQuery = $this->withScaledVariants(
            array_values($this->extractor->extractNumbers($userQuery)),
        );

        $stated = [];

        foreach ($this->materialNumbers($response) as $literal => $readings) {
            if (! $this->isAnySupported($readings, $fromQuery)) {
                $stated[] = (string) $literal;
            }
        }

        return array_values(array_unique($stated));
    }

    /**
     * Собрать все числа, которые агент имеет право произнести.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return list<float>
     */
    private function allowedValues(array $toolCalls, string $userQuery): array
    {
        $values = [];

        foreach ($toolCalls as $toolCall) {
            if (is_array($toolCall->result)) {
                $this->collect($toolCall->result, $values);
            }

            // Аргументы вызова тоже допустимы: если модель попросила топ-10,
            // число 10 закономерно окажется в ответе.
            $this->collect($toolCall->arguments, $values);
        }

        // Числа из вопроса пользователя агент вправе повторить.
        foreach ($this->extractor->extractNumbers($userQuery) as $number) {
            $values[] = $number;
        }

        // Допустимые значения хранятся и по модулю.
        //
        // Из ответа числа извлекаются без знака: «(-89 532,45)» становится
        // 89 532,45. В данных та же величина лежит отрицательной, и сравнение
        // не сходилось — любое снижение оказывалось невоспроизводимым.
        // Ответ на «почему упала выручка» блокировался целиком: цифры
        // падения по определению отрицательные.
        //
        // Строгость от этого не страдает: знак не проверялся и раньше,
        // потому что на стороне ответа его нет вовсе.
        $values = array_merge($values, array_map(static fn (float $v): float => abs($v), $values));

        return $this->withScaledVariants($values);
    }

    /**
     * Рекурсивно собрать числа из структуры результата, включая те,
     * что встречаются внутри строк (названия, подписи, готовые выводы).
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<float>  $values
     */
    private function collect(array $data, array &$values): void
    {
        foreach ($data as $value) {
            if (is_int($value) || is_float($value)) {
                $values[] = (float) $value;

                continue;
            }

            if (is_string($value)) {
                foreach ($this->extractor->extractNumbers($value) as $number) {
                    $values[] = $number;
                }

                continue;
            }

            if (is_array($value)) {
                $this->collect($value, $values);
            }
        }
    }

    /**
     * Дополнить набор масштабированными и округлёнными вариантами.
     *
     * «1 234 567,89» пересказывается как «1,23 млн» — это то же самое число,
     * и считать такой пересказ выдумкой нельзя.
     *
     * @param  list<float>  $values
     * @return list<float>
     */
    private function withScaledVariants(array $values): array
    {
        $expanded = [];

        foreach ($values as $value) {
            foreach (self::SCALES as $scale) {
                $scaled = $value / $scale;

                if (abs($scaled) < 0.001 && $scaled != 0.0) {
                    continue;
                }

                $expanded[] = $scaled;

                foreach ([0, 1, 2] as $precision) {
                    $expanded[] = round($scaled, $precision);
                }
            }
        }

        return array_values(array_unique($expanded, SORT_REGULAR));
    }

    /**
     * Извлечь из ответа числа, за которые агент отвечает содержательно.
     *
     * У записи вида «118,782» два прочтения: разряды и (в русском тексте) дробь — вес до
     * грамма в таблице остатков стоит без «кг» рядом. Достаточно, чтобы в данных было одно.
     *
     * @return array<string, list<float>> литерал => прочтения
     */
    private function materialNumbers(string $response): array
    {
        $masked = $this->maskStructuralPatterns($response);
        $russian = preg_match('/\p{Cyrillic}/u', $response) === 1;

        // Шаблон общий с AnswerExtractor. Здесь стояла его копия, и она
        // отстала: извлечение уже перестало принимать артикул ALCO-00699
        // за число, а проверка происхождения продолжала — и блокировала
        // верные ответы ровно так же, как до исправления.
        if (preg_match_all(AnswerExtractor::NUMBER_PATTERN, $masked, $matches, PREG_OFFSET_CAPTURE) === false
            || empty($matches[1])) {
            return [];
        }

        $numbers = [];

        foreach ($matches[1] as $match) {
            [$literal, $offset] = $match;

            $trailing = mb_substr(substr($masked, $offset + strlen($literal)), 0, 12);
            $quantity = preg_match('/^\d+,\d{3}$/D', $literal) && preg_match('/^\s*(?:кг|шт)\b/iu', $trailing);
            $value = $this->extractor->normalizeNumber($quantity ? str_replace(',', '.', $literal) : $literal);

            if ($value === null) {
                continue;
            }

            if ($this->isMaterial($literal, $value, $trailing)) {
                $magnitude = $this->magnitudeAfter($trailing);
                $numbers[$literal] = [$value * $magnitude];

                if ($russian && preg_match('/^\d{1,3},\d{3}$/D', $literal) === 1) {
                    $numbers[$literal][] = (float) str_replace(',', '.', $literal) * $magnitude;
                }
            }
        }

        return $numbers;
    }

    /**
     * @param  list<float>  $readings
     * @param  list<float>  $allowed
     */
    private function isAnySupported(array $readings, array $allowed): bool
    {
        foreach ($readings as $value) {
            if ($this->isSupported($value, $allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Скрыть конструкции, числа в которых не являются данными:
     * даты, время, диапазоны вида «топ-10», нумерацию списков.
     */
    private function maskStructuralPatterns(string $text): string
    {
        $patterns = [
            // Адреса стоят первыми: их октеты и порты иначе разбираются
            // дальше как даты и числа. Сноску о происхождении данных
            // приложение пишет само и называет в ней «mysql://127.0.0.1:3300/…».
            '~\b[a-z][a-z0-9+.\-]*://\S+~iu',
            '~(?<![\d.,])\d{1,3}(?:\.\d{1,3}){3}(?::\d{1,5})?(?![\d.,]\d)~u',
            // Даты во всех употребимых форматах
            '/\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?/u',
            '/\d{1,2}\.\d{1,2}\.\d{2,4}/u',
            '/\d{1,2}:\d{2}(?::\d{2})?/u',
            // «топ-10», «ТОП 5»
            '/(?:топ|top)[\s\-–]*\d+/iu',
            // Нумерация пунктов в начале строки
            '/^\s*\d+[.)]\s/mu',
            // Годы в родном контексте: «2026 год», «за 2025 г.»
            '/\b(?:19|20)\d{2}\s*(?:год|г\.|г\b)/iu',
        ];

        return (string) preg_replace($patterns, ' ', $text);
    }

    /**
     * Во сколько раз слово после числа увеличивает его величину.
     *
     * Проверка сверяла голые цифры, а «25 млн» — это не 25. В ответе про
     * остатки напитков модель написала «выручкой более 25 млн рублей»;
     * настоящая выручка категории — 21,6 млн, то есть число выдумано.
     * Ответ прошёл проверку, потому что цифра 25 нашлась в результате
     * инструмента: там лежало items_shown = 25. Совпадение случайное,
     * а выдумка через него прошла беспрепятственно.
     *
     * Обратное направление в проверке уже было: значение инструмента
     * раскладывается в варианты «в тысячах» и «в миллионах», чтобы пересказ
     * «1,23 млн» засчитывался за 1 234 567. Не хватало ровно этого шага —
     * привести к той же величине число из ответа.
     */
    private function magnitudeAfter(string $trailing): float
    {
        if (preg_match('/^\s*(тыс|млн|млрд)/iu', $trailing, $m) !== 1) {
            return 1.0;
        }

        return match (mb_strtolower($m[1])) {
            'тыс' => 1_000.0,
            'млн' => 1_000_000.0,
            default => 1_000_000_000.0,
        };
    }

    /**
     * Существенно ли число настолько, чтобы требовать источника.
     */
    private function isMaterial(string $literal, float $value, string $trailing): bool
    {
        $hasUnit = preg_match('/^\s*(?:%|₽|руб|коп|шт|млн|тыс|млрд|процент)/iu', $trailing) === 1;

        // Процент, сумма или количество — всегда содержательное утверждение.
        if ($hasUnit) {
            return true;
        }

        // Годы без единиц измерения — почти всегда часть формулировки.
        if ($value >= 1900 && $value <= 2100 && ! str_contains($literal, ',') && ! str_contains($literal, '.')) {
            return false;
        }

        // Дробное значение модель не могла получить из структуры ответа —
        // она либо взяла его из данных, либо придумала.
        if (str_contains($literal, ',') || str_contains($literal, '.')) {
            return true;
        }

        return abs($value) >= self::MATERIALITY_THRESHOLD;
    }

    /**
     * Есть ли для значения источник среди допустимых.
     *
     * @param  list<float>  $allowed
     */
    private function isSupported(float $value, array $allowed): bool
    {
        foreach ($allowed as $candidate) {
            if ($this->matches($value, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function matches(float $value, float $candidate): bool
    {
        $difference = abs($value - $candidate);

        if ($difference <= self::ABSOLUTE_TOLERANCE) {
            return true;
        }

        if ($candidate == 0.0) {
            return false;
        }

        return $difference / abs($candidate) <= self::RELATIVE_TOLERANCE;
    }
}
