<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\TestCase;

/**
 * Сбой, тайм-аут и пустой результат — разные ответы.
 *
 * Прежде исключение инструмента читалось как «не понял вопрос», тяжёлый запрос — как «источник недоступен»,
 * а одна неудачная проверка свежести пять минут утверждала, что в витрине нет данных о продажах.
 */
final class CheckFailedIsNotNoDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function answerFor(string $code): string
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('noAnswerText');
        $method->setAccessible(true);

        return $method->invoke($agent, [], [new ToolCall('x', 'run_pivot_query', [], ['success' => false, 'code' => $code, 'error' => 'сбой'])]);
    }

    public function test_a_crashed_tool_says_the_check_failed(): void
    {
        $answer = $this->answerFor('tool_failed');

        $this->assertStringStartsWith('Проверить не удалось', $answer);
        $this->assertStringContainsString('не значит, что данных нет', $answer);
    }

    public function test_a_timed_out_query_asks_to_narrow_it(): void
    {
        $answer = $this->answerFor('data_source_timeout');

        $this->assertStringContainsString('не уложился в отведённое время', $answer);
        $this->assertStringContainsString('Сузьте период', $answer);
    }

    public function test_a_query_that_ran_too_long_is_not_reported_as_an_outage(): void
    {
        Http::fake(['*' => Http::response('Code: 159. DB::Exception: Timeout exceeded (TIMEOUT_EXCEEDED)', 500)]);

        $result = app(PivotQueryTool::class)->execute(['measures' => ['revenue'], 'period' => 'last_30_days']);

        $this->assertFalse($result['success']);
        $this->assertSame('data_source_timeout', $result['code']);
    }

    public function test_a_failed_freshness_check_is_not_remembered(): void
    {
        $down = true;

        Http::fake(function (Request $request) use (&$down) {
            if ($down) {
                return Http::response('', 500);
            }

            return Http::response(str_contains($request->body(), 'first_date')
                ? '{"first_date":"2026-09-06","last_date":"2026-12-04","rows":10}'
                : '{"updated_at":"2026-12-04 03:00:00","balance_date":"2026-12-04"}');
        });

        $probe = app(DataFreshnessProbe::class);

        $this->assertFalse($probe->probe()['available']);

        $down = false;

        $this->assertTrue($probe->probe()['available']);
        $this->assertSame('2026-12-04', $probe->probe()['sales_last_date']);
    }
}
