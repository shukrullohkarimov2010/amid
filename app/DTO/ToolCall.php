<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class ToolCall
{
    /**
     * @param  string  $id  Unique identifier for this tool call
     * @param  string  $name  The name of the tool to call
     * @param  array<string, mixed>  $arguments  The arguments to pass to the tool
     * @param  array<string, mixed>|null  $result  The immutable raw result returned by the tool
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $arguments,
        public ?array $result = null,
    ) {}
}
