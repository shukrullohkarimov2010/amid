<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTO\ToolCallDefinition;
use App\Models\User;

interface ToolInterface
{
    /**
     * Get the tool definition for LLM function calling.
     */
    public function definition(): ToolCallDefinition;

    /**
     * Execute the tool with given arguments.
     *
     * @param  array<string, mixed>  $arguments
     * @param  User|null  $user  The user executing the tool
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array;

    /**
     * Check if the user has permission to use this tool.
     */
    public function authorized(?User $user): bool;

    /**
     * Заявление инструмента о том, что он только читает данные.
     *
     * ToolRegistry отказывается регистрировать инструмент, вернувший false.
     * Это архитектурный запрет: чтобы у агента появилась возможность
     * что-либо изменить в 1С или витрине, недостаточно написать новый
     * инструмент — придётся сознательно снять защиту в реестре.
     */
    public function isReadOnly(): bool;
}
