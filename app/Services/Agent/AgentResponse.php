<?php

declare(strict_types=1);

namespace App\Services\Agent;

final readonly class AgentResponse
{
    /**
     * @param  string  $content  The final response text
     * @param  string  $source  Source of the response: 'llm', 'cache', 'error'
     * @param  int|null  $userId  The user who made the request
     * @param  string  $query  The original query
     * @param  int  $executionTimeMs  Execution time in milliseconds
     * @param  array<string, mixed>  $metadata  Additional metadata
     */
    public function __construct(
        public string $content,
        public string $source,
        public ?int $userId,
        public string $query,
        public int $executionTimeMs,
        public array $metadata = [],
    ) {}

    /**
     * Convert to array for API response.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'content' => $this->content,
            'source' => $this->source,
            'execution_time_ms' => $this->executionTimeMs,
            'timestamp' => now()->toIso8601String(),
            'metadata' => $this->metadata,
        ];
    }
}
