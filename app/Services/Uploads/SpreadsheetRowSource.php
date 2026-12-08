<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Один лист xlsx/xls/xlsm.
 *
 * Читается только нужный лист и не дальше предела строк плюс одна: огромный
 * файл не оседает в памяти ради отказа. Лист держится в памяти целиком, пока
 * источник жив (PhpSpreadsheet иначе не умеет), — поэтому предел строк для
 * xlsx ниже, чем для csv.
 *
 * Дата в xlsx — число с «датным» форматом. Проверять формат у каждой числовой
 * ячейки дорого (на 30 тысячах строк это вдвое больше времени самой загрузки
 * файла), поэтому «датные» столбцы определяются один раз по первым строкам, и
 * ячейки проверяются поодиночке только в них.
 */
final class SpreadsheetRowSource implements RowSource
{
    /** Строк за одно чтение: память на копию данных ограничена, а вызов PhpSpreadsheet не на каждую строку. */
    private const CHUNK = 2000;

    /** По скольким первым строкам решается, какие столбцы датные. */
    private const DATE_SCAN_ROWS = 300;

    private ?Spreadsheet $book = null;

    private ?Worksheet $sheet = null;

    /** @var array<int, true>|null */
    private ?array $dateColumns = null;

    public function __construct(
        private readonly string $path,
        private readonly ?string $sheetName = null,
    ) {}

    /**
     * Названия листов книги.
     *
     * @return list<string>
     */
    public static function sheetNames(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);

            return array_values($reader->listWorksheetNames($path));
        } catch (\Throwable $e) {
            throw new RuntimeException('Файл повреждён или формат не распознан: '.$e->getMessage(), previous: $e);
        }
    }

    public function rows(): Generator
    {
        $sheet = $this->sheet();
        $lastRow = $sheet->getHighestDataRow();
        $lastColumn = $sheet->getHighestDataColumn();
        $columns = Coordinate::columnIndexFromString($lastColumn);
        $dateColumns = $this->dateColumns($sheet, $lastRow, $columns);

        for ($start = 1; $start <= $lastRow; $start += self::CHUNK) {
            $end = min($lastRow, $start + self::CHUNK - 1);
            $block = $sheet->rangeToArray('A'.$start.':'.$lastColumn.$end, null, true, false, false);

            foreach ($block as $offset => $row) {
                $number = $start + $offset;

                if ($dateColumns !== []) {
                    foreach ($dateColumns as $index => $ignored) {
                        $value = $row[$index] ?? null;

                        if (is_int($value) || is_float($value)) {
                            $row[$index] = $this->dateOf($sheet, $index, $number, (float) $value) ?? $value;
                        }
                    }
                }

                yield $number => $row;
            }
        }
    }

    public function close(): void
    {
        $this->book?->disconnectWorksheets();
        $this->book = null;
        $this->sheet = null;
        $this->dateColumns = null;
        gc_collect_cycles();
    }

    private function sheet(): Worksheet
    {
        if ($this->sheet !== null) {
            return $this->sheet;
        }

        try {
            $reader = IOFactory::createReaderForFile($this->path);

            if ($this->sheetName !== null) {
                $reader->setLoadSheetsOnly([$this->sheetName]);
            }

            $reader->setReadFilter($this->limit(
                (int) config('uploads.max_rows') + 5,
                (int) config('uploads.max_columns') + 1,
            ));

            $this->book = $reader->load($this->path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Файл повреждён или формат не распознан: '.$e->getMessage(), previous: $e);
        }

        if ($this->book->getSheetCount() === 0) {
            throw new RuntimeException(sprintf('Лист «%s» не найден в файле.', (string) $this->sheetName));
        }

        return $this->sheet = $this->book->getSheet(0);
    }

    /**
     * Столбцы с датами: по первым строкам, у которых числовая ячейка датного формата.
     *
     * @return array<int, true>
     */
    private function dateColumns(Worksheet $sheet, int $lastRow, int $columns): array
    {
        if ($this->dateColumns !== null) {
            return $this->dateColumns;
        }

        $found = [];
        $scan = min($lastRow, self::DATE_SCAN_ROWS);
        $block = $sheet->rangeToArray('A1:'.Coordinate::stringFromColumnIndex($columns).$scan, null, true, false, false);

        foreach ($block as $offset => $row) {
            foreach ($row as $index => $value) {
                if (isset($found[$index]) || ! (is_int($value) || is_float($value))) {
                    continue;
                }

                if (ExcelDate::isDateTime($sheet->getCell(Coordinate::stringFromColumnIndex($index + 1).($offset + 1)))) {
                    $found[$index] = true;
                }
            }
        }

        return $this->dateColumns = $found;
    }

    /**
     * Число из датного столбца — в текст даты, если ячейка и правда датная.
     */
    private function dateOf(Worksheet $sheet, int $index, int $row, float $value): ?string
    {
        $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($index + 1).$row);

        if (! ExcelDate::isDateTime($cell)) {
            return null;
        }

        $moment = ExcelDate::excelToDateTimeObject($value);

        // Только время («9:30») — число меньше единицы.
        if ($value >= 0 && $value < 1) {
            return $moment->format('H:i:s');
        }

        return abs($value - floor($value)) > 1e-9 ? $moment->format('Y-m-d H:i:s') : $moment->format('Y-m-d');
    }

    private function limit(int $maxRow, int $maxColumn): IReadFilter
    {
        return new class($maxRow, $maxColumn) implements IReadFilter
        {
            public function __construct(private readonly int $maxRow, private readonly int $maxColumn) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->maxRow
                    && Coordinate::columnIndexFromString($columnAddress) <= $this->maxColumn;
            }
        };
    }
}
