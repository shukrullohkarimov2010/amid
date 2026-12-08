<?php

declare(strict_types=1);

namespace App\Services\Uploads;

/**
 * Что нашлось в одном столбце: число, дата или текст.
 *
 * Тип определяется по ВСЕМ значениям, а не по первым пятистам, как прежде:
 * на «н/д» в пятисот первой строке столбец сумм оставался числовым, и все
 * такие значения молча становились пустыми. Теперь достаточно одного не-числа
 * — и столбец загружается текстом, ничего не теряя.
 *
 * Как только в столбце нашлись и не-число, и не-дата, он текстовый при любых
 * дальнейших значениях, и проверять остальные не нужно: на миллионе строк
 * это пять регулярных выражений на ячейку впустую. Поэтому счётчики после
 * этого момента остановлены, и точные числа они дают только до него.
 */
final class ColumnProfile
{
    /** Значений всего, включая проверенные после остановки счётчиков. */
    public int $filled = 0;

    /** Значений, которые действительно проверены (до остановки счётчиков). */
    public int $checked = 0;

    public int $notNumber = 0;

    public int $notDate = 0;

    public int $codeLike = 0;

    public int $dateTimes = 0;

    /** @var list<string> */
    public array $examples = [];

    public function __construct(public readonly string $header) {}

    public function observe(?string $text): void
    {
        if ($text === null) {
            return;
        }

        $this->filled++;

        if ($this->notNumber > 0 && $this->notDate > 0) {
            return;
        }

        $this->checked++;

        if (CellValue::looksLikeCode($text)) {
            $this->codeLike++;
        }

        if ($this->filled <= 200 && CellValue::isDateTime($text)) {
            $this->dateTimes++;
        }

        if (CellValue::number($text) === null) {
            $this->notNumber++;

            if (count($this->examples) < 3 && ! in_array($text, $this->examples, true)) {
                $this->examples[] = $text;
            }
        }

        if (CellValue::date($text) === null) {
            $this->notDate++;
        }
    }

    /**
     * @return 'number'|'date'|'string'
     */
    public function type(): string
    {
        // Коды складывать нельзя, и превращать в число нельзя: ведущий ноль
        // и номера длиннее 15 цифр пропадают молча.
        if ($this->filled === 0 || $this->codeLike > 0 || CellValue::headerNamesCode($this->header)) {
            return 'string';
        }

        if ($this->notNumber === 0) {
            return 'number';
        }

        if ($this->notDate === 0) {
            return 'date';
        }

        return 'string';
    }

    /**
     * Что человеку стоит знать о столбце, если он загружен не так, как выглядит.
     *
     * Молчит про обычный текст: столбец названий товаров текстовым и должен быть.
     * Говорит там, где текст оказался посреди чисел, — тогда суммы по столбцу
     * невозможны, и причину стоит назвать.
     */
    public function warning(): ?string
    {
        if ($this->filled === 0 || $this->type() !== 'string') {
            return null;
        }

        if ($this->codeLike > 0) {
            return sprintf('«%s»: значения похожи на коды (ведущие нули или очень длинные номера) — столбец загружен текстом, чтобы ничего не потерять.', $this->header);
        }

        if ($this->dateTimes > 0) {
            return sprintf('«%s»: дата со временем — столбец загружен текстом, чтобы не потерять время.', $this->header);
        }

        // Значения, проверенные до остановки: если среди них числа преобладали,
        // текст встретился посреди чисел.
        if ($this->notNumber > 0 && $this->checked > 0 && ($this->checked - $this->notNumber) / $this->checked >= 0.5) {
            return sprintf(
                '«%s»: среди чисел встретился текст (например «%s») — столбец загружен текстом, чтобы ничего не потерять. Суммы по нему посчитать нельзя, пока в нём есть текст.',
                $this->header,
                $this->examples[0] ?? '',
            );
        }

        return null;
    }
}
