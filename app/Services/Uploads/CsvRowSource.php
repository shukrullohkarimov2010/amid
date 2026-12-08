<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Support\TextEncoding;
use Generator;
use RuntimeException;

/**
 * csv потоком: файл читается по строке, память от размера не зависит.
 *
 * Разделитель и кодировка угадываются по началу файла: выгрузки из 1С и
 * российского Excel чаще идут через точку с запятой (запятая занята под
 * дробную часть) и нередко в Windows-1251.
 */
final class CsvRowSource implements RowSource
{
    public function __construct(private readonly string $path) {}

    public function rows(): Generator
    {
        $handle = fopen($this->path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Не удалось открыть файл.');
        }

        try {
            $sample = (string) file_get_contents($this->path, false, null, 0, 65536);
            $convert = ! TextEncoding::isUtf8($sample);
            $delimiter = $this->delimiter($sample, $convert);
            $number = 0;

            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $number++;

                // Пустая строка csv — это [null]: строки без единой ячейки.
                if ($row === [null]) {
                    continue;
                }

                if ($number === 1 && isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
                }

                if ($convert) {
                    $row = array_map(static fn (?string $cell): ?string => $cell === null ? null : mb_convert_encoding($cell, 'UTF-8', 'CP1251'), $row);
                }

                yield $number => $row;
            }
        } finally {
            fclose($handle);
        }
    }

    public function close(): void {}

    /**
     * Точка с запятой или запятая: какой из двух символов чаще в первой строке.
     */
    private function delimiter(string $sample, bool $cp1251): string
    {
        $firstLine = strtok($sample, "\n") ?: '';

        if ($cp1251) {
            $firstLine = mb_convert_encoding($firstLine, 'UTF-8', 'CP1251');
        }

        $semicolons = substr_count($firstLine, ';');
        $tabs = substr_count($firstLine, "\t");
        $commas = substr_count($firstLine, ',');

        if ($tabs > $semicolons && $tabs > $commas) {
            return "\t";
        }

        return $semicolons > $commas ? ';' : ',';
    }
}
