<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Tools\PivotQueryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «Какая доля топ-10 товаров в общей выручке»: доля каждой строки в результате была, а сумму долей модель складывать
 * не вправе, и ответ приходил «определить нельзя». Доля показанных строк в итоге всего отбора считается инструментом.
 */
final class PivotShownShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $total
     */
    private function fake(array $rows, array $total): void
    {
        Http::fake(function (Request $request) use ($rows, $total) {
            $body = $request->body();
            $answer = str_contains($body, 'd_product_name') ? $rows : [$total];

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $answer,
            )));
        });
    }

    public function test_the_share_of_the_shown_rows_in_the_whole_selection_is_computed_by_the_tool(): void
    {
        $this->fake(
            [
                ['d_product_name' => 'Мясо филе', 'm_revenue' => 600.0],
                ['d_product_name' => 'Мясо рёбра', 'm_revenue' => 400.0],
            ],
            ['m_revenue' => 10_000.0],
        );

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period' => 'last_90_days', 'dimensions' => ['product_name'],
            'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 2,
        ]);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['data']['truncated']);
        $this->assertSame(10.0, $result['data']['shown_share_percent']);
        $this->assertStringContainsString('10%', $result['data']['answer_guidance']);
        $this->assertStringContainsString('своих сложений не делай', $result['data']['answer_guidance']);
    }

    public function test_a_selection_shown_in_full_has_no_share_of_shown_rows(): void
    {
        $this->fake(
            [
                ['d_product_name' => 'Мясо филе', 'm_revenue' => 600.0],
                ['d_product_name' => 'Мясо рёбра', 'm_revenue' => 400.0],
            ],
            ['m_revenue' => 1_000.0],
        );

        $result = app(PivotQueryTool::class)->execute([
            'measures' => ['revenue'], 'period' => 'last_90_days', 'dimensions' => ['product_name'],
            'order_by' => 'revenue', 'order_direction' => 'desc', 'limit' => 50,
        ]);

        $this->assertArrayNotHasKey('shown_share_percent', $result['data']);
    }
}
