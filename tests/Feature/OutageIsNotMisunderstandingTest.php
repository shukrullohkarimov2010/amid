<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Agent\AgentService;
use App\Services\Tools\InventoryTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Отказ источника не должен выглядеть как непонятый вопрос.
 *
 * Пока 1С молчала, «какой самый дорогой товар» отвечался фразой «Я не понял,
 * что именно посчитать — переформулируйте»: вопрос был понят полностью и план
 * составлен, но отказ инструмента приходил без кода, приложение не узнавало в
 * нём отказ источника и отправляло человека переписывать правильный вопрос.
 */
class OutageIsNotMisunderstandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_outage_error_of_the_inventory_tool_carries_the_outage_code(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $tool = new InventoryTool;
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('module.warehouse'));
        // Без этого права пользователь ограничен закреплёнными категориями, а здесь их нет: пришёл бы отказ по доступу.
        $user->givePermissionTo(Permission::findOrCreate('view_all_categories'));

        $result = $tool->execute(['action' => 'all_products', 'sort_by' => 'price_desc', 'limit' => 1], $user);

        $this->assertFalse($result['success'] ?? true);
        $this->assertSame('data_source_unavailable', $result['code'] ?? null);
    }

    public function test_the_source_text_of_the_tool_has_no_uncoded_outage_error(): void
    {
        $source = (string) file_get_contents((new ReflectionClass(InventoryTool::class))->getFileName());

        // Каждое «1С недоступна» обязано нести код, иначе агент не отличит
        // отказ источника от непонятого вопроса.
        $bare = preg_match_all(
            "/error\('Источник данных 1С недоступен[^']*'\)/u",
            $source,
        );

        $this->assertSame(0, $bare, 'В InventoryTool остались ошибки недоступности 1С без кода.');
    }

    public function test_a_planned_call_that_failed_on_the_source_gets_the_outage_text_not_the_misunderstanding_one(): void
    {
        $agent = app(AgentService::class);
        $reflection = new ReflectionClass($agent);
        $method = $reflection->getMethod('noAnswerText');
        $method->setAccessible(true);

        $outage = $reflection->getConstant('SOURCE_UNAVAILABLE');
        $misunderstood = $reflection->getConstant('CANNOT_INTERPRET');

        $failedOnSource = new ToolCall('x', 'run_pivot_query', [], [
            'success' => false,
            'error' => 'Источник данных 1С недоступен.',
            'code' => 'data_source_unavailable',
        ]);
        $failedForOtherReason = new ToolCall('y', 'run_pivot_query', [], [
            'success' => false,
            'error' => 'Неизвестное действие.',
            'code' => null,
        ]);

        $this->assertSame($outage, $method->invoke($agent, [], [$failedOnSource]));
        $this->assertSame($misunderstood, $method->invoke($agent, [], [$failedForOtherReason]));
        $this->assertSame($misunderstood, $method->invoke($agent, [], []));
    }

    public function test_a_silent_one_c_service_is_named_and_the_working_mart_is_offered(): void
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('noAnswerText');
        $method->setAccessible(true);

        $failed = new ToolCall('x', 'get_sales', [], [
            'success' => false,
            'error' => 'Источник данных 1С недоступен.',
            'code' => 'data_source_unavailable',
        ]);

        $text = (string) $method->invoke($agent, [], [$failed]);

        $this->assertStringContainsString('Служба 1С по HTTP сейчас не отвечает', $text);
        $this->assertStringNotContainsString('Повторите попытку позже', $text, 'Чат целиком не сломан: витрина работает.');
    }
}
