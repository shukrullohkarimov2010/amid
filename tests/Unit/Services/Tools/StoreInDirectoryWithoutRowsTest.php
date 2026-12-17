<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Магазин есть в справочнике магазинов, а строк в таблице у него нет.
 *
 * Живой случай: «сколько продал Амид-9 в ноябре». Последние чеки «Магазин Амид- 9» — январь, витрина продаж
 * начинается с сентября, и отбор по складу объявлялся «значения нет в данных»: ответ звучал как «такого магазина
 * нет в базе». Магазин есть — нет продаж за проверенный период, и ответ обязан говорить именно это.
 */
final class StoreInDirectoryWithoutRowsTest extends TestCase
{
    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->queries = [];
    }

    /**
     * @param  list<string>  $directory  названия справочника магазинов
     * @param  array<string, mixed>  $lastRow  ответ на запрос о последней строке магазина
     */
    private function fakeClickHouse(array $directory, array $lastRow = ['store_rows' => 0, 'store_last_date' => '1970-01-01', 'table_first_date' => '2026-09-06']): void
    {
        Http::fake(function (Request $request) use ($directory, $lastRow) {
            $body = $request->body();
            $this->queries[] = $body;

            $rows = match (true) {
                preg_match('/SELECT DISTINCT warehouse AS value FROM/', $body) === 1 => [['value' => 'Магазин Амид- 4 (Шелкокомбинат)'], ['value' => 'Магазин Амид-19 (Ф5 ДушанбеЦУМ)']],
                str_contains($body, '.stores') => array_map(static fn (string $name): array => ['name' => $name], $directory),
                str_contains($body, 'AS store_last_date') => [$lastRow],
                str_contains($body, 'AS available_rows') => [['available_rows' => 1000, 'period_rows' => 0]],
                str_contains($body, 'min(date) AS first_date') => [['first_date' => '2026-09-06', 'last_date' => '2026-12-04', 'rows' => 1000]],
                str_contains($body, 'max(updated_at) AS updated_at') => [['updated_at' => '2026-12-04 03:00:00']],
                default => [],
            };

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function revenueOf(string $warehouse): array
    {
        return app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => $warehouse]],
        ])['data'];
    }

    private function aggregateWasRun(string $warehouse): bool
    {
        foreach ($this->queries as $sql) {
            if (str_contains($sql, 'm_revenue') && str_contains($sql, "warehouse = '{$warehouse}'")) {
                return true;
            }
        }

        return false;
    }

    public function test_a_store_from_the_directory_without_sales_is_not_called_missing(): void
    {
        $this->fakeClickHouse(['Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид- 9']);

        $data = $this->revenueOf('Магазин Амид- 9');

        $this->assertArrayNotHasKey('filter_value_not_found', $data);
        $this->assertArrayNotHasKey('filters_not_found', $data);
        $this->assertTrue($this->aggregateWasRun('Магазин Амид- 9'), 'расчёт выполняется с отбором по магазину');
        $this->assertSame('Магазин Амид- 9', $data['in_directory_without_rows'][0]['resolved']);
        $this->assertStringContainsString('«Магазин Амид- 9» есть в справочнике магазинов', $data['conclusion']);
        $this->assertStringContainsString('нет ни одной (данные загружены с 06.09.2026)', $data['conclusion']);
        $this->assertStringContainsString('не пиши, что такого магазина нет в базе', $data['answer_guidance']);
    }

    public function test_the_last_row_of_the_store_is_named_when_there_is_one(): void
    {
        $this->fakeClickHouse(['Магазин Амид- 9'], ['store_rows' => 12, 'store_last_date' => '2026-10-15', 'table_first_date' => '2026-09-06']);

        $data = $this->revenueOf('магазин амид- 9');

        $this->assertSame('2026-10-15', $data['in_directory_without_rows'][0]['last_row_date']);
        $this->assertStringContainsString('последняя строка по нему в этих данных — 15.10.2026', $data['conclusion']);
        $this->assertTrue($this->aggregateWasRun('Магазин Амид- 9'), 'отбор идёт в написании справочника');
    }

    public function test_a_store_missing_from_the_directory_too_is_still_not_found(): void
    {
        $this->fakeClickHouse(['Магазин Амид- 4 (Шелкокомбинат)']);

        $data = $this->revenueOf('Магазин Амид-99');

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('Магазин Амид-99', $data['filters_not_found'][0]['requested']);
        $this->assertArrayNotHasKey('in_directory_without_rows', $data);
        $this->assertFalse($this->aggregateWasRun('Магазин Амид-99'));
    }

    public function test_an_unreachable_directory_keeps_the_old_answer(): void
    {
        $this->fakeClickHouse([]);

        $data = $this->revenueOf('Магазин Амид- 9');

        $this->assertTrue($data['filter_value_not_found']);
    }
}
