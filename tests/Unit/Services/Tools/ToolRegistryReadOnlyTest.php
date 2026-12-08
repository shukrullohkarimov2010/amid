<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Contracts\ToolInterface;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Tools\BaseTool;
use App\Services\Tools\ToolRegistry;
use LogicException;
use Tests\TestCase;

/**
 * Архитектурный запрет на запись.
 *
 * Чтобы у агента появилась возможность что-либо изменить в 1С или витрине,
 * недостаточно написать новый инструмент — придётся сознательно снять
 * защиту в реестре. Этот тест закрепляет такое положение дел.
 */
class ToolRegistryReadOnlyTest extends TestCase
{
    public function test_it_registers_a_read_only_tool(): void
    {
        $registry = new ToolRegistry;
        $registry->register($this->makeTool('safe_tool', readOnly: true));

        $this->assertNotNull($registry->get('safe_tool'));
    }

    public function test_it_refuses_to_register_a_write_capable_tool(): void
    {
        $registry = new ToolRegistry;

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/не является read-only/u');

        $registry->register($this->makeTool('write_tool', readOnly: false));
    }

    public function test_a_rejected_tool_is_not_reachable(): void
    {
        $registry = new ToolRegistry;

        try {
            $registry->register($this->makeTool('write_tool', readOnly: false));
        } catch (LogicException) {
            // Ожидаемо.
        }

        $this->assertNull($registry->get('write_tool'));
        $this->assertSame([], $registry->all());
    }

    /**
     * Каждый инструмент, реально зарегистрированный в приложении,
     * обязан быть только читающим.
     */
    public function test_every_tool_registered_in_the_application_is_read_only(): void
    {
        $registry = app(ToolRegistry::class);

        $this->assertNotEmpty($registry->all());

        foreach ($registry->all() as $name => $tool) {
            $this->assertTrue(
                $tool->isReadOnly(),
                "Инструмент {$name} не заявлен как read-only.",
            );
        }
    }

    private function makeTool(string $name, bool $readOnly): ToolInterface
    {
        return new class($name, $readOnly) extends BaseTool
        {
            public function __construct(
                private readonly string $toolName,
                private readonly bool $readOnly,
            ) {}

            public function isReadOnly(): bool
            {
                return $this->readOnly;
            }

            public function definition(): ToolCallDefinition
            {
                return new ToolCallDefinition(
                    name: $this->toolName,
                    description: 'Тестовый инструмент',
                    inputSchema: ['type' => 'object', 'properties' => []],
                );
            }

            public function execute(array $arguments, ?User $user = null): array
            {
                return ['success' => true];
            }
        };
    }
}
