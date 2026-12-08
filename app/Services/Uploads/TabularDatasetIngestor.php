<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\UploadedDataset;
use App\Services\Data\ClickHouseService;
use Generator;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Загруженная таблица (xlsx/xls/xlsm/csv) → таблица ClickHouse.
 *
 * Выполняется только из консоли (uploads:ingest): запись в ClickHouse разрешена
 * исключительно из консольного контекста, и это правило не ослабляется ради
 * загрузки файлов. Веб-запрос запускает консольный процесс и ждёт его.
 *
 * Главное требование — в витрине оказывается всё, что было в файле, и это
 * проверяется, а не предполагается:
 *
 *  • тип столбца определяется по всем значениям; одно не-число делает столбец
 *    текстовым, а не пустым (см. ColumnProfile);
 *  • коды с ведущими нулями и длинные номера остаются текстом;
 *  • итоговые строки («ИТОГО») в данные не идут, но остаются контрольной
 *    суммой: по ним сверяется, сошёлся ли файл сам с собой;
 *  • после записи число строк и суммы числовых столбцов в витрине сверяются
 *    с прочитанными из файла; не сошлось — загрузка считается неудачной и
 *    таблица удаляется, а не остаётся с «почти всеми» данными.
 *
 * Столбцы фиксируются в записи UploadedDataset::columns один раз и после этого
 * не пересчитываются: DatasetQueryTool строит определение инструмента по ним,
 * и белый список не должен ползти между запросами одного разговора.
 */
final class TabularDatasetIngestor
{
    /** Сколько итоговых строк описывается в отчёте подробно. */
    private const REPORTED_TOTALS = 5;

    public function __construct(
        private readonly DatasetSchemaBuilder $schemaBuilder,
        private readonly ClickHouseService $clickHouse,
    ) {}

    public function ingest(UploadedDataset $dataset): void
    {
        $started = microtime(true);
        $path = Storage::disk((string) config('uploads.disk'))->path($dataset->storage_path);
        $isCsv = $dataset->extension === 'csv';

        $source = $isCsv ? new CsvRowSource($path) : new SpreadsheetRowSource($path, $dataset->sheet_name);
        $table = 'dataset_'.$dataset->id;

        try {
            $result = $this->load($source, $isCsv, $table);
        } catch (\Throwable $exception) {
            // Недозагруженная таблица не остаётся: она выглядела бы готовой.
            $this->dropQuietly($table);

            throw $exception;
        } finally {
            $source->close();
        }

        $result['report']['seconds'] = round(microtime(true) - $started, 1);
        $result['report']['sheet'] = $dataset->sheet_name;

        $dataset->update([
            'status' => 'ready',
            'clickhouse_table' => $table,
            'row_count' => $result['rows'],
            'columns' => $result['columns'],
            'report' => $result['report'],
            'expires_at' => now()->addDays((int) config('uploads.ttl_days', 7)),
            'error_message' => null,
        ]);
    }

    /**
     * @return array{rows: int, columns: list<array{name: string, label: string, type: string}>, report: array<string, mixed>}
     */
    private function load(RowSource $source, bool $isCsv, string $table): array
    {
        $reader = new TableReader($source, (int) config('uploads.max_columns'));
        $header = $reader->header();
        $width = $header['width'];

        // ---- Первый проход: типы столбцов и итоговые строки. ----
        $profiles = array_map(static fn (string $label): ColumnProfile => new ColumnProfile($label), $header['headers']);
        $limit = $isCsv ? (int) config('uploads.max_rows_csv') : (int) config('uploads.max_rows');
        $read = 0;
        $totals = [];
        $totalsCount = 0;

        foreach ($reader->dataRows() as $number => $row) {
            $read++;

            if ($read > $limit + $totalsCount) {
                throw new RuntimeException($this->tooManyRows($isCsv, $limit));
            }

            if (CellValue::isTotalRow($row)) {
                $totalsCount++;
                $totals[] = ['row' => $number, 'cells' => $row];

                continue;
            }

            foreach ($row as $index => $cell) {
                $profiles[$index]->observe(CellValue::text($cell));
            }
        }

        $loadedByProfile = $read - $totalsCount;

        if ($loadedByProfile === 0) {
            throw new RuntimeException('В файле есть заголовок, но нет строк данных.');
        }

        $columns = $this->schemaBuilder->build($header['headers'], []);

        foreach ($columns as $index => $column) {
            $columns[$index]['type'] = $profiles[$index]->type();
        }

        // ---- Запись. ----
        $database = (string) config('services.clickhouse.database', 'analytics');
        $this->clickHouse->command("DROP TABLE IF EXISTS {$database}.{$table}");
        $this->clickHouse->command($this->createTableSql($database, $table, $columns));

        $sums = array_fill(0, $width, 0.0);
        $written = $this->clickHouse->insertTsv(
            $table,
            array_column($columns, 'name'),
            $this->typedRows($reader, $columns, $sums),
        );

        // ---- Сверка: то, что прочитано, равно тому, что лежит в витрине. ----
        $this->verify($database, $table, $columns, $written, $loadedByProfile, $sums);

        return [
            'rows' => $written,
            'columns' => $columns,
            'report' => $this->report($header, $columns, $profiles, $read, $written, $totals, $totalsCount, $sums, $reader->ignoredCells),
        ];
    }

    /**
     * Строки данных, приведённые к типам столбцов; суммы числовых копятся тут же.
     *
     * @param  list<array{name: string, label: string, type: string}>  $columns
     * @param  array<int, float>  $sums
     * @return Generator<int, list<mixed>>
     */
    private function typedRows(TableReader $reader, array $columns, array &$sums): Generator
    {
        foreach ($reader->dataRows() as $row) {
            if (CellValue::isTotalRow($row)) {
                continue;
            }

            $typed = [];

            foreach ($columns as $index => $column) {
                $text = CellValue::text($row[$index] ?? null);

                if ($text === null) {
                    $typed[] = null;

                    continue;
                }

                $typed[] = match ($column['type']) {
                    'number' => $this->accumulate($sums, $index, CellValue::number($text)),
                    'date' => CellValue::date($text),
                    default => $text,
                };
            }

            yield $typed;
        }
    }

    /**
     * @param  array<int, float>  $sums
     */
    private function accumulate(array &$sums, int $index, ?float $value): ?float
    {
        if ($value !== null) {
            $sums[$index] += $value;
        }

        return $value;
    }

    /**
     * @param  list<array{name: string, label: string, type: string}>  $columns
     * @param  array<int, float>  $sums
     */
    private function verify(string $database, string $table, array $columns, int $written, int $expected, array $sums): void
    {
        $select = ['count() AS n'];

        foreach ($columns as $index => $column) {
            if ($column['type'] === 'number') {
                $select[] = "sum(`{$column['name']}`) AS s{$index}";
            }
        }

        $row = $this->clickHouse->command(sprintf('SELECT %s FROM %s.%s', implode(', ', $select), $database, $table))[0] ?? [];
        $stored = (int) ($row['n'] ?? -1);

        if ($written !== $expected || $stored !== $expected) {
            throw new RuntimeException(sprintf(
                'Загрузка не сошлась: прочитано %d строк, отправлено %d, в витрине %d. Таблица удалена, файл лучше загрузить заново.',
                $expected,
                $written,
                $stored,
            ));
        }

        foreach ($columns as $index => $column) {
            if ($column['type'] !== 'number') {
                continue;
            }

            $have = (float) ($row["s{$index}"] ?? 0.0);
            $want = $sums[$index];

            if (abs($have - $want) > 1e-6 + 1e-9 * abs($want)) {
                throw new RuntimeException(sprintf(
                    'Загрузка не сошлась по столбцу «%s»: в файле сумма %s, в витрине %s. Таблица удалена.',
                    $column['label'],
                    (string) $want,
                    (string) $have,
                ));
            }
        }
    }

    /**
     * Отчёт: что прочитано, что не вошло в данные и почему, сошлись ли итоги файла.
     *
     * @param  array{headers: list<string>, header_row: int, above: int, width: int}  $header
     * @param  list<array{name: string, label: string, type: string}>  $columns
     * @param  list<ColumnProfile>  $profiles
     * @param  list<array{row: int, cells: list<mixed>}>  $totals
     * @param  array<int, float>  $sums
     * @return array<string, mixed>
     */
    private function report(array $header, array $columns, array $profiles, int $read, int $written, array $totals, int $totalsCount, array $sums, int $ignoredCells): array
    {
        $warnings = array_values(array_filter(array_map(static fn (ColumnProfile $profile): ?string => $profile->warning(), $profiles)));

        if ($header['above'] > 0) {
            $warnings[] = sprintf('Над заголовком таблицы пропущено строк: %d (это название или примечания, а не данные).', $header['above']);
        }

        if ($ignoredCells > 0) {
            $warnings[] = sprintf('Правее заголовка есть заполненные ячейки (%d) — у них нет названия столбца, они не загружены.', $ignoredCells);
        }

        $excluded = [];
        $control = [];

        foreach (array_slice($totals, 0, self::REPORTED_TOTALS) as $total) {
            $values = [];

            foreach ($columns as $index => $column) {
                $number = CellValue::text($total['cells'][$index] ?? null);
                $parsed = $number === null ? null : CellValue::number($number);

                if ($parsed !== null && $column['type'] === 'number') {
                    $values[$column['label']] = $parsed;
                }
            }

            $label = '';

            foreach ($total['cells'] as $cell) {
                $label = CellValue::text($cell) ?? '';

                if ($label !== '') {
                    break;
                }
            }

            $excluded[] = ['row' => $total['row'], 'label' => $label, 'values' => $values];
        }

        // Итог в файле сверяется с суммой загруженных строк — по последней
        // итоговой строке: общий итог обычно стоит последним.
        if ($totals !== []) {
            $last = end($totals);

            foreach ($columns as $index => $column) {
                if ($column['type'] !== 'number') {
                    continue;
                }

                $text = CellValue::text($last['cells'][$index] ?? null);
                $fileTotal = $text === null ? null : CellValue::number($text);

                if ($fileTotal === null) {
                    continue;
                }

                $match = abs($fileTotal - $sums[$index]) <= max(0.01, 1e-6 * abs($fileTotal));
                $control[] = ['column' => $column['label'], 'file_total' => $fileTotal, 'loaded_sum' => round($sums[$index], 6), 'match' => $match];

                if (! $match) {
                    $warnings[] = sprintf(
                        'Итог в файле по «%s» (%s) не равен сумме строк (%s) — в самом файле итог не сходится со строками.',
                        $column['label'],
                        (string) $fileTotal,
                        (string) round($sums[$index], 6),
                    );
                }
            }
        }

        return [
            'header_row' => $header['header_row'],
            'rows_above_header' => $header['above'],
            'rows_read' => $read,
            'rows_loaded' => $written,
            'excluded_totals_count' => $totalsCount,
            'excluded_totals' => $excluded,
            'control' => $control,
            'verified' => true,
            'warnings' => $warnings,
        ];
    }

    private function tooManyRows(bool $isCsv, int $limit): string
    {
        $formatted = number_format($limit, 0, ',', ' ');

        return $isCsv
            ? "В файле больше {$formatted} строк данных — это предел для загрузки за раз."
            : "В файле больше {$formatted} строк. Сохраните его как csv (Файл → Сохранить как → CSV): csv загружается потоком, без такого предела и в десятки раз быстрее.";
    }

    /**
     * @param  list<array{name: string, label: string, type: string}>  $columns
     */
    private function createTableSql(string $database, string $table, array $columns): string
    {
        $types = ['number' => 'Nullable(Float64)', 'date' => 'Nullable(Date)', 'string' => 'Nullable(String)'];

        $definitions = array_map(
            static fn (array $column): string => sprintf('`%s` %s', $column['name'], $types[$column['type']]),
            $columns,
        );

        return sprintf(
            'CREATE TABLE %s.%s (%s) ENGINE = MergeTree() ORDER BY tuple()',
            $database,
            $table,
            implode(', ', $definitions),
        );
    }

    private function dropQuietly(string $table): void
    {
        try {
            $this->clickHouse->command(sprintf('DROP TABLE IF EXISTS %s.%s', config('services.clickhouse.database', 'analytics'), $table));
        } catch (\Throwable) {
            // Таблицы могло и не быть: главное — не заслонить настоящую причину отказа.
        }
    }
}
