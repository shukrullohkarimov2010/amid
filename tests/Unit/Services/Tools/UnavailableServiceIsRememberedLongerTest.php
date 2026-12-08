<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Tools\BaseTool;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Неподключённая служба 1С по HTTP не отвечала по 2–5 секунд, а её доступность проверяется на каждом вопросе.
 * «Не отвечает» помнится пять минут, «доступна» — столько, сколько задал инструмент.
 */
final class UnavailableServiceIsRememberedLongerTest extends TestCase
{
    private function tool(): BaseTool
    {
        return new class extends BaseTool
        {
            public int $probes = 0;

            public bool $answer = false;

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(name: 'probe_test', description: 'test', inputSchema: ['type' => 'object']);
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return [];
            }

            public function check(): bool
            {
                return $this->rememberAvailability('test:probe', 30, function (): bool {
                    $this->probes++;

                    return $this->answer;
                });
            }
        };
    }

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_an_unavailable_service_is_not_probed_again_for_five_minutes(): void
    {
        $tool = $this->tool();

        $this->assertFalse($tool->check());
        $this->travel(4)->minutes();
        $this->assertFalse($tool->check());
        $this->assertSame(1, $tool->probes, 'Недоступную службу проверяли на каждом вопросе.');

        $this->travel(2)->minutes();
        $tool->check();
        $this->assertSame(2, $tool->probes, 'Через пять минут служба проверяется снова.');
    }

    public function test_an_available_service_is_rechecked_after_its_own_short_period(): void
    {
        $tool = $this->tool();
        $tool->answer = true;

        $this->assertTrue($tool->check());
        $this->travel(31)->seconds();
        $tool->check();

        $this->assertSame(2, $tool->probes);
    }
}
