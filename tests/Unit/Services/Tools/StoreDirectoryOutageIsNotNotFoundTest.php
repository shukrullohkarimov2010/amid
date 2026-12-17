<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Справочник магазинов не ответил — это не «такого магазина нет в данных».
 *
 * Магазин, которого нет среди продаж, проверяется по справочнику. Сбой справочника читался пустым списком, и ответ
 * утверждал «значения нет в данных» о магазине, который источник просто не смог проверить.
 */
final class StoreDirectoryOutageIsNotNotFoundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function ask(): array
    {
        return app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => 'Магазин Амид- 9']],
        ]);
    }

    public function test_a_failed_directory_is_a_failed_check_not_a_missing_store(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->body();

            return match (true) {
                str_contains($body, '.stores') => Http::response('Service Unavailable', 503),
                str_contains($body, 'SELECT DISTINCT warehouse AS value FROM') => Http::response(json_encode(['value' => 'Магазин Амид- 4'], JSON_UNESCAPED_UNICODE)),
                default => Http::response(''),
            };
        });

        $result = $this->ask();

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('filter_value_not_found', $result['data'] ?? []);
        $this->assertNotSame('', (string) ($result['error'] ?? ''));
    }

    public function test_a_store_missing_from_both_lists_is_still_not_found(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->body();

            return match (true) {
                str_contains($body, '.stores') => Http::response(json_encode(['name' => 'Магазин Амид- 4'], JSON_UNESCAPED_UNICODE)),
                str_contains($body, 'SELECT DISTINCT warehouse AS value FROM') => Http::response(json_encode(['value' => 'Магазин Амид- 4'], JSON_UNESCAPED_UNICODE)),
                default => Http::response(''),
            };
        });

        $result = $this->ask();

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['filter_value_not_found']);
    }
}
