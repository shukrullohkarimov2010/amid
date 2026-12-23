<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Models\User;
use App\Support\Measures;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Выгрузка виджетов дашборда в Excel и CSV: те же числа, что на странице, а не пересчёт «для файла».
 *
 * Каждый виджет считается заново тем же инструментом и под правами смотрящего (WidgetSpecRunner), поэтому в файл не попадает то,
 * что человеку не открыто. В файле числа лежат числами (не строками «1 234,50»), чтобы с ними можно было считать; сверху —
 * название, период и граница загрузки данных, снизу — итог, если он имеет смысл. Виджет без данных, без прав или непроверенный
 * не пропадает молча: его лист содержит состояние словами, а не пустую таблицу.
 */
final class DashboardExporter
{
    /** Строк одного виджета в файле: выгрузка шире карточки, но не бесконечна. */
    private const MAX_ROWS = 5000;

    public function __construct(private readonly WidgetSpecRunner $runner) {}

    /**
     * Виджет → плоская таблица для файла.
     *
     * @param  array<string, mixed>  $spec  нормализованная спецификация виджета
     * @return array{title: string, state: string, message: string, period: string, as_of: ?string, columns: list<array{key: string, label: string, numeric: bool}>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>, totals_label: string, truncated: bool}
     */
    public function table(array $spec, User $viewer, int $index = 0): array
    {
        return $this->fromOutcome($spec, $this->runner->run($spec, $viewer), $index);
    }

    /**
     * Та же таблица из уже полученного результата: отчёт по расписанию не считает запрос второй раз ради вложения.
     *
     * @param  array<string, mixed>  $spec
     * @return array{title: string, state: string, message: string, period: string, as_of: ?string, columns: list<array{key: string, label: string, numeric: bool}>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>, totals_label: string, truncated: bool}
     */
    public function fromOutcome(array $spec, SpecOutcome $outcome, int $index = 0, int $maxRows = self::MAX_ROWS): array
    {
        $title = is_string($spec['title'] ?? null) && trim($spec['title']) !== '' ? trim($spec['title']) : 'Виджет '.($index + 1);
        $arguments = is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [];
        $data = $outcome->data();
        $base = [
            'title' => $title,
            'state' => $outcome->status,
            'message' => $outcome->message,
            'period' => WidgetSpec::periodLabel($arguments),
            'as_of' => isset($data['data_last_available_date']) && is_string($data['data_last_available_date']) ? $data['data_last_available_date'] : null,
            'columns' => [],
            'rows' => [],
            'totals' => null,
            'totals_label' => 'Итого',
            'truncated' => false,
        ];

        if (! in_array($outcome->status, [SpecOutcome::OK, SpecOutcome::EMPTY], true)) {
            return $base;
        }

        $dimensions = array_values(array_filter((array) ($data['dimensions'] ?? []), 'is_string'));
        $measureMeta = is_array($data['measures'] ?? null) ? $data['measures'] : [];
        $measures = array_values(array_filter(array_keys($measureMeta), 'is_string'));
        $columns = [];

        foreach ($dimensions as $dimension) {
            $columns[] = ['key' => $dimension, 'label' => Measures::TITLES[$dimension] ?? $dimension, 'numeric' => false];
        }

        foreach ($measures as $measure) {
            $label = is_array($measureMeta[$measure] ?? null) && is_string($measureMeta[$measure]['label'] ?? null) ? $measureMeta[$measure]['label'] : (Measures::TITLES[$measure] ?? $measure);
            $columns[] = ['key' => $measure, 'label' => $label, 'numeric' => true];
        }

        $rows = array_values(array_filter((array) ($data['rows'] ?? []), 'is_array'));
        $base['truncated'] = count($rows) > $maxRows;
        $base['columns'] = $columns;
        $base['rows'] = array_slice($rows, 0, $maxRows);

        $totals = is_array($data['totals'] ?? null) ? $data['totals'] : [];

        if ($dimensions !== [] && $totals !== []) {
            // Итог — только у складывающихся показателей: сумма средних цен или чеков числом не является.
            $additive = [];

            foreach ($measures as $measure) {
                if (is_array($measureMeta[$measure] ?? null) && ($measureMeta[$measure]['additive'] ?? false) === true && isset($totals[$measure]) && is_numeric($totals[$measure])) {
                    $additive[$measure] = (float) $totals[$measure];
                }
            }

            $base['totals'] = $additive === [] ? null : $additive;

            // Итог посчитан по всей выборке, а строк показано меньше (предел виджета): так и называется, иначе сумма строк с «Итого» не сходится.
            $inSelection = (int) ($data['rows_in_selection'] ?? count($rows));
            $base['totals_label'] = $inSelection > count($base['rows']) ? 'Итого по всей выборке ('.$inSelection.' строк, показано '.count($base['rows']).')' : 'Итого';
        }

        return $base;
    }

    /**
     * Книга Excel: лист «Сводка» и по листу на виджет. Возвращает путь к временному файлу.
     *
     * @param  list<array<string, mixed>>  $tables  результат table() по каждому виджету
     */
    public function workbook(string $dashboardTitle, array $tables, User $viewer): string
    {
        $book = new Spreadsheet;
        $summary = $book->getActiveSheet();
        $summary->setTitle('Сводка');
        $summary->setCellValue('A1', $dashboardTitle);
        $summary->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $summary->setCellValue('A2', 'Выгрузка для: '.$viewer->name.', '.now()->companyTime()->format('d.m.Y H:i').'. Числа посчитаны по вашим правам доступа.');
        $summary->fromArray(['№', 'Виджет', 'Состояние', 'Период', 'Строк'], null, 'A4');
        $this->header($summary, 'A4:E4');

        $names = ['Сводка' => true];
        $line = 5;

        foreach ($tables as $position => $table) {
            $sheet = $book->createSheet();
            $sheet->setTitle($this->sheetName((string) $table['title'], $position + 1, $names));
            $this->fill($sheet, $table);

            $summary->fromArray([$position + 1, $table['title'], SpecOutcome::labelOf((string) $table['state']), $table['period'], count($table['rows'])], null, 'A'.$line);
            $line++;
        }

        foreach (['A' => 5, 'B' => 44, 'C' => 30, 'D' => 28, 'E' => 10] as $column => $width) {
            $summary->getColumnDimension($column)->setWidth($width);
        }

        $book->setActiveSheetIndex(0);

        return $this->write($book);
    }

    /**
     * Один виджет в книге Excel.
     *
     * @param  array<string, mixed>  $table
     */
    public function sheetFile(array $table): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($this->sheetName((string) $table['title'], 1, []));
        $this->fill($sheet, $table);

        return $this->write($book);
    }

    /**
     * Один виджет в CSV: UTF-8 с меткой порядка байтов и «;» — так файл открывается в Excel без мастера импорта.
     * Первые строки — название, период и состояние; числа без пробелов-разрядов, с точкой.
     *
     * @param  array<string, mixed>  $table
     */
    public function csv(array $table): string
    {
        $stream = fopen('php://temp', 'r+');
        $put = static function (array $cells) use ($stream): void {
            fputcsv($stream, array_map(static fn (mixed $cell): string => self::cell($cell), $cells), ';', '"', '\\');
        };

        $put([$table['title']]);
        $put(['Период', $table['period']]);

        if (! empty($table['filters_note'])) {
            $put([$table['filters_note']]);
        }

        if ($table['as_of'] !== null) {
            $put(['Данные загружены по', $table['as_of']]);
        }

        if (! in_array($table['state'], [SpecOutcome::OK, SpecOutcome::EMPTY], true)) {
            $put(['Состояние', SpecOutcome::labelOf((string) $table['state']).': '.$table['message']]);
        } elseif ($table['rows'] === []) {
            $put(['Состояние', 'За период строк нет']);
        }

        if ($table['columns'] !== []) {
            $put([]);
            $put(array_column($table['columns'], 'label'));

            foreach ($table['rows'] as $row) {
                $put(array_map(static fn (array $column): mixed => $row[$column['key']] ?? null, $table['columns']));
            }

            if ($table['totals'] !== null) {
                $put(array_map(
                    static fn (array $column, int $position): mixed => $position === 0 ? $table['totals_label'] : ($table['totals'][$column['key']] ?? ''),
                    $table['columns'],
                    array_keys($table['columns']),
                ));
            }
        }

        if ($table['truncated']) {
            $put(['Показаны первые '.count($table['rows']).' строк.']);
        }

        rewind($stream);

        return "\xEF\xBB\xBF".stream_get_contents($stream);
    }

    /**
     * @param  array<string, mixed>  $table
     */
    private function fill(Worksheet $sheet, array $table): void
    {
        $sheet->setCellValue('A1', $table['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->setCellValue('A2', 'Период: '.$table['period'].($table['as_of'] !== null ? '. Данные загружены по '.$table['as_of'].'.' : ''));

        if (! empty($table['filters_note'])) {
            $sheet->setCellValueExplicit('A3', (string) $table['filters_note'], DataType::TYPE_STRING);
        }

        if (! in_array($table['state'], [SpecOutcome::OK, SpecOutcome::EMPTY], true)) {
            $sheet->setCellValue('A4', SpecOutcome::labelOf((string) $table['state']).': '.$table['message']);
            $sheet->getColumnDimension('A')->setWidth(90);

            return;
        }

        if ($table['columns'] === []) {
            $sheet->setCellValue('A4', 'За период строк нет.');

            return;
        }

        $start = 4;

        foreach ($table['columns'] as $offset => $column) {
            $sheet->setCellValue([$offset + 1, $start], $column['label']);
        }

        $this->header($sheet, 'A'.$start.':'.Coordinate::stringFromColumnIndex(count($table['columns'])).$start);

        $line = $start + 1;

        foreach ($table['rows'] as $row) {
            foreach ($table['columns'] as $offset => $column) {
                $value = $row[$column['key']] ?? null;

                // Число остаётся числом; текст, который выглядит как формула, записывается строкой, а не исполняется.
                if ($column['numeric'] && is_numeric($value)) {
                    $sheet->setCellValue([$offset + 1, $line], (float) $value);
                    $sheet->getStyle([$offset + 1, $line])->getNumberFormat()->setFormatCode('#,##0.00');
                } elseif ($value !== null) {
                    $sheet->setCellValueExplicit([$offset + 1, $line], (string) $value, DataType::TYPE_STRING);
                }
            }

            $line++;
        }

        if ($table['totals'] !== null) {
            $sheet->setCellValueExplicit([1, $line], (string) $table['totals_label'], DataType::TYPE_STRING);

            foreach ($table['columns'] as $offset => $column) {
                if (isset($table['totals'][$column['key']])) {
                    $sheet->setCellValue([$offset + 1, $line], (float) $table['totals'][$column['key']]);
                    $sheet->getStyle([$offset + 1, $line])->getNumberFormat()->setFormatCode('#,##0.00');
                }
            }

            $sheet->getStyle([1, $line, count($table['columns']), $line])->getFont()->setBold(true);
            $line++;
        }

        if ($table['truncated']) {
            $sheet->setCellValueExplicit([1, $line + 1], 'Показаны первые '.count($table['rows']).' строк.', DataType::TYPE_STRING);
        }

        foreach (array_keys($table['columns']) as $offset) {
            $sheet->getColumnDimensionByColumn($offset + 1)->setAutoSize(true);
        }

        $sheet->freezePane('A'.($start + 1));
    }

    private function header(Worksheet $sheet, string $range): void
    {
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8F0E6');
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    /**
     * Имя листа: не длиннее 31 знака, без запрещённых знаков и без повторов.
     *
     * @param  array<string, bool>  $taken
     */
    private function sheetName(string $title, int $number, array &$taken): string
    {
        $clean = trim((string) preg_replace('/[\\\\\/\?\*\[\]:\']+/u', ' ', $title));
        $name = mb_substr($number.'. '.($clean === '' ? 'Виджет' : $clean), 0, 31);

        while (isset($taken[mb_strtolower($name)])) {
            $name = mb_substr($name, 0, 28).'…'.random_int(1, 9);
        }

        $taken[mb_strtolower($name)] = true;

        return $name;
    }

    private function write(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dash').'.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_float($value) || is_int($value)) {
            return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
        }

        $text = (string) $value;

        // Текст, начинающийся со знака формулы, не должен исполняться при открытии файла в Excel.
        return preg_match('/^[=+\-@\t\r]/u', $text) === 1 && ! is_numeric($text) ? "'".$text : $text;
    }
}
