<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;

/**
 * Обёртка над настоящим драйвером модели: считает обращения (платные вызовы) и пропускает их дальше.
 *
 * Нужна уровню full: сколько вызовов живой модели ушло на каждый вопрос и на весь прогон.
 */
final class CountingLlmDriver implements LLMDriver
{
    private int $chatCalls = 0;

    private int $streamCalls = 0;

    private int $embedCalls = 0;

    private int $limit;

    public function __construct(private readonly LLMDriver $inner, int $limit = PHP_INT_MAX)
    {
        $this->limit = $limit;
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        $this->guard();
        $this->chatCalls++;

        return $this->inner->chat($messages, $tools, $options);
    }

    public function embed(string $text): array
    {
        $this->embedCalls++;

        return $this->inner->embed($text);
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        $this->guard();
        $this->streamCalls++;

        return $this->inner->stream($messages, $tools);
    }

    public function totalCalls(): int
    {
        return $this->chatCalls + $this->streamCalls;
    }

    /**
     * @return array{chat: int, stream: int, embed: int, total: int}
     */
    public function breakdown(): array
    {
        return ['chat' => $this->chatCalls, 'stream' => $this->streamCalls, 'embed' => $this->embedCalls, 'total' => $this->totalCalls()];
    }

    /**
     * Предохранитель расходов: после лимита вызовов дальнейшие обращения к платной модели отклоняются.
     */
    private function guard(): void
    {
        if ($this->totalCalls() >= $this->limit) {
            throw new \RuntimeException('Лимит платных вызовов модели в этом прогоне исчерпан ('.$this->limit.').');
        }
    }
}
