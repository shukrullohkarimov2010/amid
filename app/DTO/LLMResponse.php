<?php

declare(strict_types=1);

namespace App\DTO;

use App\Enums\FinishReason;

final readonly class LLMResponse
{
    /**
     * @param  string  $content  The response text content
     * @param  array<int, ToolCall>  $toolCalls  Any tool calls the model wants to make
     * @param  FinishReason  $finishReason  Why the model stopped generating
     * @param  array<string, mixed>  $metadata  Additional metadata (token counts, model name, etc.)
     * @param  string|null  $model  The model used
     */
    public function __construct(
        public string $content = '',
        public array $toolCalls = [],
        public FinishReason $finishReason = FinishReason::Stop,
        public array $metadata = [],
        public ?string $model = null,
    ) {}
}
