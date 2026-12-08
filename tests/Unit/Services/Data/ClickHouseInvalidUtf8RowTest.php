<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Data;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Одна строка с невалидным UTF-8 (имя товара из 1С в чужой кодировке) превращала весь запрос в
 * «Источник данных недоступен» (найдено при вставке данных, аудит интерфейса, 2026-11-17).
 * Теперь строка остаётся в ответе с заменой негодных байтов, случай пишется в журнал, остальные строки целы.
 */
class ClickHouseInvalidUtf8RowTest extends TestCase
{
    private function service(string $body): ClickHouseService
    {
        Cache::flush();
        Http::fake(['*' => Http::response($body, 200)]);

        return new ClickHouseService;
    }

    public function test_a_row_with_broken_utf8_does_not_fail_the_whole_query(): void
    {
        Log::spy();

        $body = '{"product_name":"Молоко","revenue":100.5}'."\n"
            ."{\"product_name\":\"Сыр \xC3\x28 битый\",\"revenue\":200.25}\n"
            .'{"product_name":"Хлеб","revenue":50}'."\n";

        $rows = $this->service($body)->readQuery('SELECT product_name, revenue FROM sales');

        $this->assertCount(3, $rows);
        $this->assertSame(200.25, $rows[1]['revenue'], 'Числа битой строки сохраняются.');
        $this->assertSame('Молоко', $rows[0]['product_name']);
        $this->assertSame('Хлеб', $rows[2]['product_name']);
        $this->assertTrue(mb_check_encoding($rows[1]['product_name'], 'UTF-8'), 'Негодные байты заменены.');
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => str_contains($message, 'invalid UTF-8'),
        )->once();
    }

    public function test_a_line_that_is_not_json_still_fails_loudly(): void
    {
        $this->expectException(DataSourceUnavailableException::class);

        $this->service("{\"revenue\":1}\nthis is not json\n")->readQuery('SELECT revenue FROM sales');
    }

    public function test_clean_rows_do_not_write_a_warning(): void
    {
        Log::spy();

        $rows = $this->service('{"revenue":1}'."\n".'{"revenue":2}'."\n")->readQuery('SELECT revenue FROM sales');

        $this->assertCount(2, $rows);
        Log::shouldNotHaveReceived('warning');
    }
}
