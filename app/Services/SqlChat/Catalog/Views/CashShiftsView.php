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
        return 'Одна строка — одна кассовая смена: магазин, номер, когда открыта и закрыта, сколько длилась. Число смен = count(); обычная длительность — медиана (quantileExact(0.5)), а не среднее: некоторые смены забыли закрыть, и они тянутся сутками. '
            .'Кассира, номера кассы, выручки и чеков смены в данных нет; продажи по сменам не разложить (несколько касс работают одновременно) — для этого есть hour в sales.';
    }

    public function columns(): array
    {
        return [
            new Column('date', 'Date', 'дата смены'),
            ...$this->storeColumnsFor(),
            new Column('shift_number', 'Float64', 'номер смены по учёту кассы (у разных касс номера повторяются)'),
            new Column('opened_at', 'Nullable(DateTime)', 'когда открыта'),
            new Column('closed_at', 'Nullable(DateTime)', 'когда закрыта'),
            new Column('shift_hours', 'Nullable(Float64)', 'длительность смены в часах', 'ч'),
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
        return ['Кассовые смены загружены за ограниченный период. Кто работал в смену и на какой кассе, в данных не указано.'];
    }

    protected function select(string $where): string
    {
        return 'SELECT t.date AS date, '.Fragments::storeName('t.warehouse').' AS store, '.Fragments::storeNumber('t.warehouse').' AS store_number, '
            .'t.shift_number AS shift_number, t.opened_at AS opened_at, t.closed_at AS closed_at, '
            ."if(t.closed_at > t.opened_at, dateDiff('minute', t.opened_at, t.closed_at) / 60, NULL) AS shift_hours "
            .'FROM '.Fragments::table('cash_shifts')." AS t WHERE {$where} AND t.shift_number > 0";
    }
}
