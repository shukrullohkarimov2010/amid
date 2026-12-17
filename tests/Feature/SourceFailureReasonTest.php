<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Analytics\EmptyReason;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * «Витрина недоступна» — ответ на один-единственный отказ: сеть. Остальные причины различимы.
 *
 * Класс ошибок задаётся кодом ClickHouse (имя в скобках в конце текста ответа или заголовок),
 * а не фразой вокруг него: фразы меняются между версиями сервера.
 */
class SourceFailureReasonTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function failures(): array
    {
        return [
            'нет таблицы' => [404, 'Code: 60. DB::Exception: Table analytics.some_table does not exist. (UNKNOWN_TABLE) (version 26.9.1.1)', 'schema_missing', 'schema_missing'],
            'нет столбца' => [500, 'Code: 47. DB::Exception: Unknown expression identifier `some_column` in scope. (UNKNOWN_IDENTIFIER)', 'schema_missing', 'schema_missing'],
            'лимит результата' => [500, 'Code: 396. DB::Exception: Limit for result exceeded, max rows: 200.00 thousand. (TOO_MANY_ROWS_OR_BYTES)', 'limit_exceeded', 'data_source_limit'],
            'лимит чтения' => [500, 'Code: 158. DB::Exception: Limit for rows (controlled by max_rows_to_read) exceeded. (TOO_MANY_ROWS)', 'limit_exceeded', 'data_source_limit'],
            'память' => [500, 'Code: 241. DB::Exception: Memory limit (for query) exceeded. (MEMORY_LIMIT_EXCEEDED)', 'memory', 'data_source_limit'],
            'таймаут' => [500, 'Code: 159. DB::Exception: Timeout exceeded: elapsed 30 seconds. (TIMEOUT_EXCEEDED)', 'timeout', 'data_source_timeout'],
            'синтаксис' => [400, 'Code: 62. DB::Exception: Syntax error: failed at position 12. (SYNTAX_ERROR)', 'syntax', 'tool_failed'],
            'агрегат' => [500, 'Code: 184. DB::Exception: Aggregate function found inside another aggregate function. (ILLEGAL_AGGREGATION)', 'syntax', 'tool_failed'],
            'сервер не отвечает' => [503, 'Service Unavailable', 'network', 'data_source_unavailable'],
            'неизвестная ошибка' => [500, 'something went wrong', 'unknown', 'tool_failed'],
        ];
    }

    #[DataProvider('failures')]
    public function test_the_reason_is_taken_from_the_clickhouse_error_code(int $status, string $body, string $reason): void
    {
        $this->assertSame($reason, DataSourceUnavailableException::classifyClickHouse($status, $body));
        $this->assertSame($reason, DataSourceUnavailableException::fromClickHouseResponse($status, $body)->reason());
    }

    public function test_the_numeric_code_header_is_used_when_the_body_carries_no_name(): void
    {
        $this->assertSame('schema_missing', DataSourceUnavailableException::classifyClickHouse(404, 'no name here', '60'));
        $this->assertSame('memory', DataSourceUnavailableException::classifyClickHouse(500, 'no name here', '241'));
    }

    public function test_a_timeout_stays_a_timeout_for_callers_that_check_the_flag(): void
    {
        $exception = DataSourceUnavailableException::fromClickHouseResponse(500, 'Code: 159. (TIMEOUT_EXCEEDED)');

        $this->assertTrue($exception->timedOut);
        $this->assertSame('timeout', $exception->reason());
        $this->assertSame('timeout', DataSourceUnavailableException::clickHouseTimeout()->reason());
    }

    public function test_a_plain_source_outage_keeps_its_old_meaning(): void
    {
        $this->assertSame('network', DataSourceUnavailableException::clickHouse()->reason());
        $this->assertSame('network', DataSourceUnavailableException::clickHouse('сообщение')->reason());
    }

    #[DataProvider('failures')]
    public function test_a_tool_reports_the_reason_and_a_matching_code(int $status, string $body, string $reason, string $code): void
    {
        Http::fake(fn () => Http::response($body, $status));

        $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue'], 'period' => 'last_month']);

        $this->assertFalse($result['success']);
        $this->assertSame($code, $result['code']);
        $this->assertSame($reason, $result['reason']);
    }

    public function test_a_schema_table_missing_from_the_warehouse_is_a_data_gap_not_an_outage(): void
    {
        Http::fake(fn () => Http::response('Code: 60. DB::Exception: Table analytics.assortment does not exist. (UNKNOWN_TABLE)', 404));

        $result = app(PivotQueryTool::class)->execute(['table' => 'assortment', 'measures' => ['assortment_positions']]);

        $this->assertFalse($result['success']);
        $this->assertSame('schema_missing', $result['reason']);
        $this->assertNotSame('data_source_unavailable', $result['code']);
        $this->assertStringNotContainsString('временно недоступна', $result['error']);
        $this->assertStringContainsString('нет', $result['error']);
    }

    public function test_only_the_schema_reason_makes_an_empty_reason(): void
    {
        $this->assertSame(
            EmptyReason::SchemaMissing,
            EmptyReason::fromUnavailable(DataSourceUnavailableException::fromClickHouseResponse(404, '(UNKNOWN_TABLE)')),
        );
        $this->assertSame(
            EmptyReason::None,
            EmptyReason::fromUnavailable(DataSourceUnavailableException::fromClickHouseResponse(503, 'down')),
        );
    }

    public function test_every_empty_reason_has_a_description_and_the_contract_values(): void
    {
        $expected = ['none', 'no_rows_in_period', 'entity_not_found', 'zero_value', 'history_too_short', 'schema_missing', 'forbidden_scope', 'not_defined', 'partial_data'];

        $this->assertSame($expected, array_map(fn (EmptyReason $reason): string => $reason->value, EmptyReason::cases()));

        foreach (EmptyReason::cases() as $reason) {
            $this->assertNotSame('', $reason->describe());
        }
    }
}
