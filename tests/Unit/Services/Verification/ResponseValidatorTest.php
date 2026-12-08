<?php

namespace Tests\Unit\Services\Verification;

use App\DTO\ToolCall;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\NumericComparator;
use App\Services\Verification\ResponseValidator;
use Tests\TestCase;

class ResponseValidatorTest extends TestCase
{
    private ResponseValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new ResponseValidator(
            new AnswerExtractor,
            new NumericComparator,
        );
    }

    public function test_valid_response_returns_high_confidence(): void
    {
        // Реальные данные из 1С: LLM упоминает только ключевые агрегаты
        // (253, 233), а не каждое число из вложенных структур.
        $response = 'По данным 1С (04.08.2026): Шампунь с артикулом CHEM001 на складах: '
            .'S01: 66 шт, S02: 63 шт. Итого: 253 шт (доступно 233).';

        $toolCall = $this->makeStockToolCall();

        $result = $this->validator->validate($response, [$toolCall]);

        $this->assertTrue($result['valid']);
        $this->assertGreaterThanOrEqual(0.7, $result['confidence']);
    }

    public function test_missing_product_name_lowers_confidence(): void
    {
        $response = 'Остатки по артикулу CHEM001: 253 шт.';

        $toolCall = $this->makeStockToolCall();

        $result = $this->validator->validate($response, [$toolCall]);

        $this->assertFalse($result['valid']);
        $this->assertLessThan(1.0, $result['confidence']);
    }

    public function test_wrong_numbers_fail_validation(): void
    {
        $response = 'Остатки: 100 шт.';

        $toolCall = $this->makeStockToolCall();

        $result = $this->validator->validate($response, [$toolCall]);

        $this->assertFalse($result['valid']);
    }

    public function test_empty_tool_calls_returns_valid(): void
    {
        $result = $this->validator->validate('Привет!', []);

        $this->assertTrue($result['valid']);
        $this->assertEquals(1.0, $result['confidence']);
    }

    private function makeStockToolCall(): ToolCall
    {
        return new ToolCall(
            id: 'call_1',
            name: 'get_inventory',
            arguments: ['action' => 'stock_by_sku', 'sku' => 'CHEM001'],
            result: [
                'success' => true,
                'data' => [
                    'sku' => 'CHEM001',
                    'product_name' => 'Шампунь Head & Shoulders 400 мл',
                    'warehouses' => [
                        ['warehouse' => 'S01', 'quantity' => 66, 'available' => 59],
                        ['warehouse' => 'S02', 'quantity' => 63, 'available' => 62],
                    ],
                    'total_quantity' => 253,
                    'total_available' => 233,
                    'data_source' => 'one-c',
                ],
            ],
        );
    }
}
