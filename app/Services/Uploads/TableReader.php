<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use Generator;
use RuntimeException;

/**
 * Таблица из строк листа: где заголовок, какие строки — данные.
 *
 * Заголовок не обязан стоять в первой строке: над таблицей нередко пишут
 * название и дату отчёта («Остатки на 30.09.2026»). Заголовком считается
 * первая среди начальных строк, в которой заполнено достаточно ячеек и
 * почти все они — текст, а не числа. Строки выше заголовка в данные не
 * попадают, но об их числе сообщается в отчёте.
 */
final class TableReader
{
    /** Сколько первых непустых строк просматривается в поисках заголовка. */
    private const LOOKAHEAD = 30;

    /** @var array{headers: list<string>, header_row: int, above: int, width: int}|null */
    private ?array $header = null;

    /** Непустых ячеек правее заголовка на последнем проходе: их некуда положить, и об этом надо сказать. */
    public int $ignoredCells = 0;

    public function __construct(
        private readonly RowSource $source,
        private readonly int $maxColumns,
    ) {}

    /**
     * @return array{headers: list<string>, header_row: int, above: int, width: int}
     */
    public function header(): array
    {
        if ($this->header !== null) {
            return $this->header;
        }

        $buffer = [];

        foreach ($this->source->rows() as $number => $row) {
            if ($this->isEmpty($row)) {
                continue;
            }

            $buffer[$number] = $row;

            if (count($buffer) >= self::LOOKAHEAD) {
                break;
            }
        }

        if ($buffer === []) {
            throw new RuntimeException('Файл пуст: в нём нет ни одной заполненной строки.');
        }

        $counts = array_map(fn (array $row): int => $this->filled($row), $buffer);
        $widest = max($counts);
        $threshold = $widest <= 1 ? 1 : (int) ceil(0.6 * $widest);
        $chosen = array_key_first($buffer);
        $above = 0;

        foreach ($buffer as $number => $row) {
            if ($counts[$number] >= $threshold && $this->textShare($row) >= 0.6) {
                $chosen = $number;

                break;
            }

            $above++;
        }

        // Ни одна строка не подошла — заголовком остаётся первая.
        if ($chosen === array_key_first($buffer) && $above >= count($buffer)) {
            $above = 0;
        }

        $cells = $buffer[$chosen];
        $last = -1;

        foreach ($cells as $index => $cell) {
            if (CellValue::text($cell) !== null) {
                $last = $index;
            }
        }

        $width = $last + 1;

        if ($width > $this->maxColumns) {
            throw new RuntimeException("В файле {$width} столбцов — больше предела в {$this->maxColumns}.");
        }

        $headers = [];

        for ($i = 0; $i < $width; $i++) {
            $headers[] = CellValue::text($cells[$i] ?? null) ?? 'column_'.($i + 1);
        }

        return $this->header = ['headers' => $headers, 'header_row' => $chosen, 'above' => $above, 'width' => $width];
    }

    /**
     * Строки данных: после заголовка, непустые, ровно по ширине заголовка.
     *
     * @return Generator<int, list<mixed>> номер строки в файле => значения
     */
    public function dataRows(): Generator
    {
        $header = $this->header();
        $this->ignoredCells = 0;

        foreach ($this->source->rows() as $number => $row) {
            if ($number <= $header['header_row'] || $this->isEmpty($row)) {
                continue;
            }

            $extra = array_slice($row, $header['width']);

            foreach ($extra as $cell) {
                if (CellValue::text($cell) !== null) {
                    $this->ignoredCells++;
                }
            }

            $row = array_slice($row, 0, $header['width']);

            if (count($row) < $header['width']) {
                $row = array_pad($row, $header['width'], null);
            }

            yield $number => $row;
        }
    }

    /**
     * @param  list<mixed>  $row
     */
    private function isEmpty(array $row): bool
    {
        return $this->filled($row) === 0;
    }

    /**
     * @param  list<mixed>  $row
     */
    private function filled(array $row): int
    {
        $count = 0;

        foreach ($row as $cell) {
            if (CellValue::text($cell) !== null) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Доля текста среди заполненных ячеек: числа и даты не текст.
     *
     * @param  list<mixed>  $row
     */
    private function textShare(array $row): float
    {
        $filled = 0;
        $text = 0;

        foreach ($row as $cell) {
            $value = CellValue::text($cell);

            if ($value === null) {
                continue;
            }

            $filled++;

            if (CellValue::number($value) === null && CellValue::date($value) === null) {
                $text++;
            }
        }

        return $filled === 0 ? 0.0 : $text / $filled;
    }
}
