<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\UploadedDataset;
use App\Models\User;
use App\Services\Data\ClickHouseService;
use App\Services\Uploads\TabularDatasetIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\Support\FakeClickHouseWarehouse;
use Tests\TestCase;

/**
 * Загруженная таблица попадает в витрину целиком — и это проверяется.
 *
 * Прежний разбор терял данные молча: «н/д» после пятисотой строки становился
 * пустым значением, у кода «00123» пропадали нули, строка «ИТОГО» удваивала
 * суммы, а второй лист книги не читался вовсе. Здесь закреплено обратное:
 * тип столбца расширяется, а значение не отбрасывается; итоги исключаются, но
 * остаются контрольной суммой; загрузка, которая не сошлась с витриной,
 * считается неудачной.
 */
class TabularUploadKeepsAllDataTest extends TestCase
{
    use RefreshDatabase;

    private FakeClickHouseWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('uploads.disk'));
        $this->warehouse = new FakeClickHouseWarehouse;
        $this->app->instance(ClickHouseService::class, $this->warehouse);
    }

    private function dataset(string $extension, string $content, ?string $sheet = null): UploadedDataset
    {
        $path = 'uploads/test/file.'.$extension;
        Storage::disk((string) config('uploads.disk'))->put($path, $content);

        return UploadedDataset::query()->create([
            'user_id' => User::factory()->create()->id,
            'original_name' => 'file.'.$extension,
            'extension' => $extension,
            'kind' => 'tabular',
            'status' => 'processing',
            'storage_path' => $path,
            'size_bytes' => strlen($content),
            'sheet_name' => $sheet,
        ]);
    }

    private function csv(string $text): UploadedDataset
    {
        return $this->dataset('csv', $text);
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets  название листа => строки
     */
    private function xlsx(array $sheets, ?string $load = null, ?callable $tune = null): UploadedDataset
    {
        $book = new Spreadsheet;
        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $book->getActiveSheet() : $book->createSheet();
            $first = false;
            $sheet->setTitle($name);

            foreach ($rows as $r => $row) {
                foreach ($row as $c => $value) {
                    $cell = [$c + 1, $r + 1];

                    if (is_string($value)) {
                        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    } elseif ($value !== null) {
                        $sheet->setCellValue($cell, $value);
                    }
                }
            }

            if ($tune !== null) {
                $tune($sheet);
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        (new Xlsx($book))->save($path);
        $content = (string) file_get_contents($path);
        @unlink($path);

        return $this->dataset('xlsx', $content, $load ?? array_key_first($sheets));
    }

    private function ingest(UploadedDataset $dataset): UploadedDataset
    {
        app(TabularDatasetIngestor::class)->ingest($dataset);

        return $dataset->refresh();
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(UploadedDataset $dataset): array
    {
        return $this->warehouse->tables[(string) $dataset->clickhouse_table] ?? [];
    }

    /** @return array<string, string> */
    private function typesOf(UploadedDataset $dataset): array
    {
        return array_column($dataset->columns ?? [], 'type', 'label');
    }

    public function test_a_windows_1251_semicolon_csv_arrives_whole(): void
    {
        $text = mb_convert_encoding("Товар;Выручка\nМолоко;120,5\nХлеб;80\n", 'CP1251', 'UTF-8');

        $dataset = $this->ingest($this->csv($text));

        $this->assertSame('ready', $dataset->status);
        $this->assertSame(2, $dataset->row_count);
        $this->assertSame(['Товар' => 'string', 'Выручка' => 'number'], $this->typesOf($dataset));
        $this->assertSame(120.5, $this->rowsOf($dataset)[0]['vyruchka']);
        $this->assertSame('Молоко', $this->rowsOf($dataset)[0]['tovar']);
    }

    public function test_a_code_keeps_its_leading_zeros(): void
    {
        $dataset = $this->ingest($this->csv("Код;Цена\n00123;10\n00456;20\n"));

        $this->assertSame('string', $this->typesOf($dataset)['Код']);
        $this->assertSame('00123', $this->rowsOf($dataset)[0]['kod']);
    }

    public function test_an_article_column_is_text_even_when_it_looks_numeric(): void
    {
        $dataset = $this->ingest($this->csv("Артикул;Цена\n1001;10\n1002;20\n"));

        $this->assertSame('string', $this->typesOf($dataset)['Артикул'], 'Артикул можно было бы просуммировать — это код, а не величина.');
    }

    public function test_one_word_among_numbers_makes_the_column_text_and_loses_nothing(): void
    {
        $lines = ['Товар;Сумма'];

        for ($i = 1; $i <= 600; $i++) {
            // Текст стоит далеко за первыми пятьюстами строками, куда смотрел прежний разбор.
            $lines[] = 'Т'.$i.';'.($i === 580 ? 'н/д' : (string) ($i * 10));
        }

        $dataset = $this->ingest($this->csv(implode("\n", $lines)));
        $rows = $this->rowsOf($dataset);

        $this->assertSame('string', $this->typesOf($dataset)['Сумма']);
        $this->assertCount(600, $rows);
        $this->assertSame('н/д', $rows[579]['summa']);
        $this->assertSame('10', $rows[0]['summa'], 'Числа рядом с текстом не должны пропадать.');
        $this->assertNull(collect($rows)->first(fn (array $row): bool => $row['summa'] === null), 'Ни одно значение не стало пустым.');
        $this->assertNotEmpty($dataset->report['warnings']);
        $this->assertStringContainsString('н/д', $dataset->report['warnings'][0]);
    }

    public function test_thousands_separators_and_decimal_commas_are_numbers(): void
    {
        $dataset = $this->ingest($this->csv("Товар;Сумма\nА;1 234,50\nБ;-12,5\nВ;7\n"));

        $this->assertSame('number', $this->typesOf($dataset)['Сумма']);
        $this->assertSame([1234.5, -12.5, 7.0], array_column($this->rowsOf($dataset), 'summa'));
    }

    public function test_a_total_row_is_excluded_from_the_data_and_kept_as_a_control_sum(): void
    {
        $dataset = $this->ingest($this->csv("Товар;Количество;Сумма\nМолоко;10;100\nХлеб;5;50\nИТОГО:;15;150\n"));

        $this->assertSame(2, $dataset->row_count);
        $this->assertSame(150.0, array_sum(array_column($this->rowsOf($dataset), 'summa')), 'Итог не должен удваивать сумму.');

        $report = $dataset->report;

        $this->assertSame(3, $report['rows_read']);
        $this->assertSame(2, $report['rows_loaded']);
        $this->assertSame(1, $report['excluded_totals_count']);
        $this->assertSame('ИТОГО:', $report['excluded_totals'][0]['label']);
        $this->assertEquals(['Количество' => 15, 'Сумма' => 150], $report['excluded_totals'][0]['values']);
        $this->assertSame([true, true], array_column($report['control'], 'match'));
    }

    public function test_a_file_whose_total_does_not_match_its_rows_says_so(): void
    {
        $dataset = $this->ingest($this->csv("Товар;Сумма\nА;100\nБ;50\nВсего;999\n"));

        $control = $dataset->report['control'][0];

        $this->assertFalse($control['match']);
        $this->assertEquals(999, $control['file_total']);
        $this->assertEquals(150, $control['loaded_sum']);
        $this->assertStringContainsString('не сходится', implode(' ', $dataset->report['warnings']));
    }

    public function test_a_title_above_the_table_is_not_taken_for_the_header(): void
    {
        $dataset = $this->ingest($this->xlsx(['Остатки' => [
            ['Остатки на 30.09.2026'],
            [],
            ['Товар', 'Цена'],
            ['Хлеб', 50],
            ['Молоко', 90],
        ]]));

        $this->assertSame(['Товар', 'Цена'], array_column($dataset->columns, 'label'));
        $this->assertSame(2, $dataset->row_count);
        $this->assertSame(1, $dataset->report['rows_above_header']);
    }

    public function test_dates_are_converted_and_a_date_with_time_is_kept_as_text(): void
    {
        $dataset = $this->ingest($this->csv("Дата;Дата и время\n15.03.2025;2025-03-15 09:30:00\n01.04.2025;2025-04-01 18:05:00\n"));

        $this->assertSame(['Дата' => 'date', 'Дата и время' => 'string'], $this->typesOf($dataset));
        $this->assertSame('2025-03-15', $this->rowsOf($dataset)[0]['data']);
        $this->assertSame('2025-03-15 09:30:00', $this->rowsOf($dataset)[0]['data_i_vremya'], 'Время не должно теряться.');
    }

    public function test_excel_dates_become_iso_dates(): void
    {
        $dataset = $this->ingest($this->xlsx(['Данные' => [
            ['Дата', 'Сумма'],
            [45000, 10],
            [45001, 20],
        ]], null, function ($sheet): void {
            $sheet->getStyle('A2:A3')->getNumberFormat()->setFormatCode('dd.mm.yyyy');
        }));

        $this->assertSame('date', $this->typesOf($dataset)['Дата']);
        $this->assertSame(['2023-03-15', '2023-03-16'], array_column($this->rowsOf($dataset), 'data'));
    }

    public function test_every_sheet_can_be_loaded_on_its_own(): void
    {
        $sheets = [
            'Товары' => [['Товар', 'Цена'], ['Хлеб', 50]],
            'Магазины' => [['Магазин', 'Город'], ['Север', 'Омск'], ['Юг', 'Сочи']],
        ];

        $second = $this->ingest($this->xlsx($sheets, 'Магазины'));

        $this->assertSame(['Магазин', 'Город'], array_column($second->columns, 'label'));
        $this->assertSame(2, $second->row_count);
        $this->assertSame('Магазины', $second->report['sheet']);
    }

    public function test_a_load_that_does_not_match_the_warehouse_fails_and_leaves_no_table(): void
    {
        $this->warehouse->lieAboutCount = 1;

        $dataset = $this->csv("Товар;Сумма\nА;1\nБ;2\nВ;3\n");

        try {
            app(TabularDatasetIngestor::class)->ingest($dataset);
            $this->fail('Загрузка, не сошедшаяся с витриной, прошла.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('не сошлась', $exception->getMessage());
        }

        $this->assertArrayNotHasKey('dataset_'.$dataset->id, $this->warehouse->tables, 'Недозагруженная таблица осталась бы выглядеть готовой.');
    }

    public function test_a_big_xlsx_asks_for_csv_instead_of_crashing(): void
    {
        config(['uploads.max_rows' => 3]);

        $rows = [['Товар', 'Цена']];

        for ($i = 1; $i <= 6; $i++) {
            $rows[] = ['Т'.$i, $i];
        }

        try {
            $this->ingest($this->xlsx(['Данные' => $rows]));
            $this->fail('Файл сверх предела загрузился.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('csv', $exception->getMessage());
        }
    }

    public function test_a_csv_is_not_held_back_by_the_spreadsheet_limit(): void
    {
        config(['uploads.max_rows' => 3]);

        $lines = ['Товар;Цена'];

        for ($i = 1; $i <= 50; $i++) {
            $lines[] = 'Т'.$i.';'.$i;
        }

        $this->assertSame(50, $this->ingest($this->csv(implode("\n", $lines)))->row_count);
    }

    public function test_an_empty_file_is_refused_with_a_reason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Файл пуст');

        $this->ingest($this->csv("\n\n"));
    }

    public function test_the_table_has_a_lifetime(): void
    {
        config(['uploads.ttl_days' => 7]);

        $dataset = $this->ingest($this->csv("Товар;Цена\nА;1\n"));

        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $dataset->expires_at->timestamp, 5);
        $this->assertFalse($dataset->isExpired());
    }

    public function test_an_empty_header_gets_a_name_and_columns_stay_unique(): void
    {
        $dataset = $this->ingest($this->csv("Цена;;Цена\n1;2;3\n"));

        $names = array_column($dataset->columns, 'name');

        $this->assertCount(3, array_unique($names));
        $this->assertSame('column_2', $dataset->columns[1]['label']);
    }

    public function test_cells_right_of_the_header_are_reported_and_not_lost_silently(): void
    {
        $dataset = $this->ingest($this->csv("Товар;Цена\nА;1;лишнее\nБ;2\n"));

        $this->assertSame(2, $dataset->row_count);
        $this->assertStringContainsString('Правее заголовка', implode(' ', $dataset->report['warnings']));
    }
}
