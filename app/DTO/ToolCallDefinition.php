<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class ToolCallDefinition
{
    /**
     * @param  string  $name  The name of the tool
     * @param  string  $description  Description of what the tool does
     * @param  array<string, mixed>  $inputSchema  JSON Schema for the tool's input
     * @param  bool  $requireAuth  Whether this tool requires authentication
     * @param  list<string>  $requiredPermissions  Permissions needed to use this tool
     * @param  bool  $returnsAuthoritativeNumbers  Возвращает ли инструмент цифры,
     *                                             которые ответ обязан воспроизвести без искажений
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
        public bool $requireAuth = true,
        public array $requiredPermissions = [],
        public bool $returnsAuthoritativeNumbers = true,
    ) {}
}
