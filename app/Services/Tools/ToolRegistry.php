<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\ToolInterface;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Registry of all available tools.
 *
 * Manages tool registration, discovery, and authorization.
 * ТЗ Section 7.2 — Tools are access-controlled outside the LLM.
 */
final class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    /**
     * Register a tool.
     *
     * Инструмент, не заявивший себя как read-only, не регистрируется:
     * агент физически не получает доступа к операциям записи.
     *
     * @throws \LogicException если инструмент допускает изменение данных
     */
    public function register(ToolInterface $tool): void
    {
        $definition = $tool->definition();

        if (! $tool->isReadOnly()) {
            Log::critical('Attempt to register a write-capable tool', [
                'name' => $definition->name,
                'class' => $tool::class,
            ]);

            throw new \LogicException(sprintf(
                'Инструмент %s (%s) не является read-only и не может быть зарегистрирован.',
                $definition->name,
                $tool::class,
            ));
        }

        $this->tools[$definition->name] = $tool;

        Log::debug('Tool registered', [
            'name' => $definition->name,
            'description' => $definition->description,
        ]);
    }

    /**
     * Get a tool by name.
     */
    public function get(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * Get all registered tools.
     *
     * @return array<string, ToolInterface>
     */
    public function all(): array
    {
        return $this->tools;
    }

    /**
     * Get tools that a user is authorized to use.
     *
     * @return array<int, ToolInterface>
     */
    public function getAuthorizedTools(?User $user): array
    {
        return array_filter(
            $this->tools,
            fn (ToolInterface $tool): bool => $tool->authorized($user),
        );
    }
}
