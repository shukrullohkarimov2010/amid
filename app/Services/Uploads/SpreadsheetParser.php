<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Support\TextEncoding;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;

/**
 * Разбор xlsx/xls/xlsm/csv в заголовок и строки.
 *
 * Первая строка листа — заголовок, остальные — данные. Лист берётся
 * первый непустой: выбор листа пользователем — не та возможность,
 * без которой v1 не имеет смысла, а с одним листом счёт однозначен.
 *
 * Пустая строка (все ячейки пусты) пропускается целиком: иначе строка
 * итогов под таблицей превращалась бы в запись с пустым именем
 * и мусорной суммой.
 */
final class SpreadsheetParser
{
    /**
     * @return array{headers: list<string>, rows: list<list<mixed>>, sheetName: string}
     *
     * @throws RuntimeException если файл пуст, повреждён или превышает предел строк
     */
    public function parse(string $path, string $extension): array
    {
        $spreadsheet = $this->load($path, $extension);
        $sheet = $spreadsheet->getSheet(0);

        $maxRows = (int) config('uploads.max_rows');
        $maxColumns = (int) config('uploads.max_columns');

        $highestRow = $sheet->getHighestDataRow();
        $highestColumn = $sheet->getHighestDataColumn();
        $highestColumnIndex = Coordinate::columnIndexFromString($highestColumn);

        if ($highestColumnIndex > $maxColumns) {
            throw new RuntimeException(
                "В файле {$highestColumnIndex} столбцов — больше предела в {$maxColumns}.",
            );
        }

        $headers = [];
        $headerRow = $sheet->rangeToArray('A1:'.$highestColumn.'1', null, true, false)[0] ?? [];

        foreach ($headerRow as $index => $value) {
            $text = trim((string) $value);
            $headers[] = $text !== '' ? $text : 'column_'.($index + 1);
        }

        if ($headers === []) {
            throw new RuntimeException('Не удалось найти заголовок таблицы — первая строка пуста.');
        }

        $rows = [];

        for ($rowIndex = 2; $rowIndex <= $highestRow; $rowIndex++) {
            if (count($rows) >= $maxRows) {
                throw new RuntimeException(
                    "В файле больше {$maxRows} строк данных — это предел для загрузки за раз.",
                );
            }

            $raw = $sheet->rangeToArray('A'.$rowIndex.':'.$highestColumn.$rowIndex, null, true, false)[0] ?? [];

            $isEmpty = true;

            foreach ($raw as $cell) {
                if (trim((string) $cell) !== '') {
                    $isEmpty = false;

                    break;
                }
            }

            if ($isEmpty) {
                continue;
            }

            $rows[] = $this->normalizeRow($raw, $sheet, $rowIndex, count($headers));
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'sheetName' => $sheet->getTitle(),
        ];
    }

    private function load(string $path, string $extension): Spreadsheet
    {
        try {
            // Лист читается не дальше предела плюс одна строка: этого хватает,
            // чтобы заметить превышение, а огромный файл не оседает в памяти
            // целиком ради того, чтобы потом получить отказ. Прежде предел
            // проверялся уже после загрузки всего листа.
            $filter = $this->limitedTo(
                (int) config('uploads.max_rows') + 2,
                (int) config('uploads.max_columns') + 1,
            );

            if ($extension === 'csv') {
                $reader = new Csv;
                $reader->setDelimiter($this->detectDelimiter($path));
                $reader->setInputEncoding($this->detectEncoding($path));
                $reader->setReadFilter($filter);

                return $reader->load($path);
            }

            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadFilter($filter);

            return $reader->load($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('Файл повреждён или формат не распознан: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * Фильтр чтения: ячейки за пределом строк и столбцов не загружаются.
     */
    private function limitedTo(int $maxRow, int $maxColumn): IReadFilter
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

    /**
     * Экспорт из 1С и российского Excel чаще идёт через точку с запятой:
     * запятая занята дробным разделителем. Угадывается по первой строке —
     * какой из двух символов встречается в ней чаще.
     */
    private function detectDelimiter(string $path): string
    {
        $firstLine = (string) (fgets(fopen($path, 'rb')) ?: '');

        return substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
    }

    /**
     * Экспорт из 1С нередко в Windows-1251, а не в UTF-8.
     */
    private function detectEncoding(string $path): string
    {
        $sample = (string) file_get_contents($path, false, null, 0, 8192);

        return TextEncoding::isUtf8($sample) ? 'UTF-8' : 'CP1251';
    }

    /**
     * @param  list<mixed>  $raw
     * @return list<mixed>
     */
    private function normalizeRow(array $raw, $sheet, int $rowIndex, int $columnCount): array
    {
        $values = array_pad(array_values($raw), $columnCount, null);
        $values = array_slice($values, 0, $columnCount);

        // Даты приходят из PhpSpreadsheet числом (серийная дата Excel),
        // и rangeToArray с calculateFormulas=true уже считает формулы,
        // но не переводит даты в читаемый вид. Ячейка с датным форматом
        // переводится в Y-m-d здесь, один раз, а не гадается по строке
        // позже — построчная проверка "похоже на дату" на числе 45900
        // не отличила бы дату от количества штук.
        foreach ($values as $index => $value) {
            if (! is_numeric($value)) {
                continue;
            }

            $column = Coordinate::stringFromColumnIndex($index + 1);
            $cell = $sheet->getCell($column.$rowIndex);

            if (ExcelDate::isDateTime($cell)) {
                $values[$index] = ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            }
        }

        return $values;
    }
}
