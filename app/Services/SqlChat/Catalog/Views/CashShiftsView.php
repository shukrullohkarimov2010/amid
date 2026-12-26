<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog\Views;

use App\Services\SqlChat\Catalog\Column;
use App\Services\SqlChat\Catalog\CommonColumns;
use App\Services\SqlChat\Catalog\Fragments;
use App\Services\SqlChat\Catalog\ViewSpec;

/**
 * Кассовые смены магазинов. В источнике у большинства смен есть строка-двойник с номером 0 и тем же временем: она отброшена.
 */
final class CashShiftsView extends ViewSpec
{
    use CommonColumns;

    public function name(): string
    {
        return 'cash_shifts';
    }

    public function title(): string
    {
        return 'Кассовые смены';
    }

    public function description(): string
    {
        return 'Смена. Число count(), типичные часы quantileExact(0.5)(shift_hours). Неизвестные часы не заменяй нулём. Кассира, номера кассы, выручки и чеков смены в данных нет.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата смены'),
            ...$this->storeColumnsFor(),
            new Column('shift_number', 'Float64', 'номер смены по учёту кассы (у разных касс номера повторяются)'),
            new Column('opened_at', 'Nullable(DateTime)', 'когда открыта'),
            new Column('closed_at', 'Nullable(DateTime)', 'когда закрыта'),
            new Column('shift_hours', 'Nullable(Float64)', 'часы по отметкам 1С, NULL при ошибке времени', 'ч'),
            new Column('shift_time_status', 'String', 'время смены: корректно, совпадает, закрытие раньше открытия, нет отметки'),
        ];
    }

    public function sourceTable(): string
    {
        return 'cash_shifts';
    }

    public function categoryColumn(): ?string
    {
        return null;
    }

    public function caveats(array $usedColumns): array
    {
        $notes = ['Кассовые смены загружены за ограниченный период. Кто работал в смену и на какой кассе, в данных не указано.'];
        if (in_array('shift_hours', $usedColumns, true)) {
            $notes[] = 'При совпадении отметок 1С интервал равен нулю. Если отметки нет или закрытие раньше открытия, длительность неизвестна. Смена учитывается в общем числе смен.';
        }

        return $notes;
    }

    protected function select(string $where): string
    {
        return 'SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            .'t.shift_number AS shift_number, t.opened_at AS opened_at, t.closed_at AS closed_at, '
            ."if(t.closed_at >= t.opened_at, dateDiff('second', t.opened_at, t.closed_at) / 3600, NULL) AS shift_hours, "
            ."multiIf(isNull(t.opened_at) OR isNull(t.closed_at), 'нет отметки', t.closed_at < t.opened_at, 'закрытие раньше открытия', "
            ."t.closed_at = t.opened_at, 'совпадает', 'корректно') AS shift_time_status "
            .'FROM '.Fragments::table('cash_shifts')." AS t WHERE {$where} AND t.shift_number > 0";
    }
}
