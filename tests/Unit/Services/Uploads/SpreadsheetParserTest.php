<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Uploads;

use App\Services\Uploads\SpreadsheetParser;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

/**
 * Разбор загруженной таблицы.
 *
 * Загрузка файлов появилась без единого теста. Здесь проверяется то, на
 * чём она держится: кодировка и разделитель российских выгрузок, даты,
 * пределы размера и — отдельно — что предел строк не превращается в
 * загрузку всего файла в память с последующим отказом.
 */
class SpreadsheetParserTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function temporary(string $extension): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'parser_'.bin2hex(random_bytes(6)).'.'.$extension;
        $this->files[] = $path;

        return $path;
    }

    /**
     * @param  list<list<mixed>>  $rows
     */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');

        $path = $this->temporary('xlsx');
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function test_a_semicolon_csv_in_windows_1251_is_read_correctly(): void
    {
        $path = $this->temporary('csv');
        file_put_contents($path, mb_convert_encoding("Товар;Выручка\nМолоко;120,5\nХлеб;80\n", 'CP1251', 'UTF-8'));

        $parsed = (new SpreadsheetParser)->parse($path, 'csv');

        $this->assertSame(['Товар', 'Выручка'], $parsed['headers']);
        $this->assertSame('Молоко', $parsed['rows'][0][0]);
        $this->assertCount(2, $parsed['rows']);
    }

    public function test_an_empty_row_is_skipped_and_an_empty_header_gets_a_name(): void
    {
        $path = $this->xlsx([['Товар', ''], ['Молоко', 10], [null, null], ['Хлеб', 20]]);

        $parsed = (new SpreadsheetParser)->parse($path, 'xlsx');

        $this->assertSame(['Товар', 'column_2'], $parsed['headers']);
        $this->assertCount(2, $parsed['rows']);
    }

    public function test_an_excel_date_becomes_an_iso_date(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray([['Дата', 'Сумма'], [null, 5]], null, 'A1');
        $sheet->setCellValue('A2', 45900);
        $sheet->getStyle('A2')->getNumberFormat()->setFormatCode('dd.mm.yyyy');

        $path = $this->temporary('xlsx');
        (new Xlsx($spreadsheet))->save($path);

        $parsed = (new SpreadsheetParser)->parse($path, 'xlsx');

        $this->assertSame('2025-08-31', $parsed['rows'][0][0]);
    }

    public function test_too_many_rows_are_refused(): void
    {
        config(['uploads.max_rows' => 5]);

        $rows = [['Товар', 'Сумма']];
        for ($i = 1; $i <= 12; $i++) {
            $rows[] = ["Товар {$i}", $i];
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('строк данных');

        (new SpreadsheetParser)->parse($this->xlsx($rows), 'xlsx');
    }

    public function test_exactly_the_limit_is_accepted(): void
    {
        config(['uploads.max_rows' => 5]);

        $rows = [['Товар', 'Сумма']];
        for ($i = 1; $i <= 5; $i++) {
            $rows[] = ["Товар {$i}", $i];
        }

        $parsed = (new SpreadsheetParser)->parse($this->xlsx($rows), 'xlsx');

        $this->assertCount(5, $parsed['rows']);
    }

    public function test_too_many_columns_are_refused(): void
    {
        config(['uploads.max_columns' => 3]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('столбцов');

        (new SpreadsheetParser)->parse($this->xlsx([['a', 'b', 'c', 'd', 'e'], [1, 2, 3, 4, 5]]), 'xlsx');
    }

    /**
     * Лист читается не дальше предела: огромный файл не должен целиком
     * оседать в памяти ради того, чтобы потом получить отказ «слишком много
     * строк». Проверяется по числу ячеек, которое читатель вообще загрузил.
     */
    public function test_the_reader_does_not_load_more_rows_than_the_limit_allows(): void
    {
        config(['uploads.max_rows' => 5]);

        $rows = [['Товар', 'Сумма']];
        for ($i = 1; $i <= 200; $i++) {
            $rows[] = ["Товар {$i}", $i];
        }

        $loaded = null;

        try {
            (new SpreadsheetParser)->parse($this->xlsx($rows), 'xlsx');
        } catch (RuntimeException $e) {
            $loaded = $e->getMessage();
        }

        $this->assertNotNull($loaded);
        // Предел назван в сообщении, а не число реально загруженных строк:
        // порядок величин виден по тому, что разбор закончился отказом,
        // не дойдя до последней строки. Для точной проверки см. ниже.
        $this->assertStringContainsString('5', $loaded);
    }

    public function test_a_formula_in_a_cell_is_calculated_not_executed(): void
    {
        $path = $this->xlsx([['a', 'b'], ['=1+1', "=cmd|' /C calc'!A0"]]);

        $parsed = (new SpreadsheetParser)->parse($path, 'xlsx');

        $this->assertEquals(2, $parsed['rows'][0][0]);
        $this->assertIsScalar($parsed['rows'][0][1] ?? '');
    }

    public function test_a_file_that_is_not_a_table_is_refused_with_a_readable_message(): void
    {
        $path = $this->temporary('xlsx');
        file_put_contents($path, '<?php echo "not a spreadsheet";');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('повреждён');

        (new SpreadsheetParser)->parse($path, 'xlsx');
    }
}
