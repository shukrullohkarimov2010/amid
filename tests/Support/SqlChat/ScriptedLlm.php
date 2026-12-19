<?php

declare(strict_types=1);

namespace Tests\Support\SqlChat;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use Throwable;

/**
 * Языковая модель по сценарию: отвечает заготовленными текстами по очереди и запоминает, что ей показали.
 */
final class ScriptedLlm implements LLMDriver
{
    /** @var list<array<int, array{role: string, content: string}>> */
    public array $calls = [];

    /** @var list<array<string, mixed>> */
    public array $options = [];

    /**
     * @param  list<string|Throwable>  $replies
     */
    public function __construct(private array $replies = []) {}

    public function push(string|Throwable $reply): self
    {
        $this->replies[] = $reply;

        return $this;
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        $this->calls[] = $messages;
        $this->options[] = $options;
        $reply = array_shift($this->replies);

        if ($reply instanceof Throwable) {
            throw $reply;
        }

        return $reply === null
            ? new LLMResponse(content: '', finishReason: FinishReason::Error)
            : new LLMResponse(content: $reply);
    }

    public function embed(string $text): array
    {
        return [];
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        return [];
    }

    public function systemOf(int $call): string
    {
        return (string) ($this->calls[$call][0]['content'] ?? '');
    }

    public function userOf(int $call): string
    {
        return (string) ($this->calls[$call][1]['content'] ?? '');
    }
}
