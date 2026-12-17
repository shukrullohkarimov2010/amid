<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Разбор событий потока чата (SSE).
 *
 * Ответ приходит событиями token ИЛИ replace, местами с CRLF. Парсер, читающий только token, даёт ложные
 * «пустые ответы», поэтому здесь понимаются оба вида, а текст заменяется целиком по событию replace.
 */
final class SseParser
{
    private string $text = '';

    /** @var array<string, int> */
    private array $eventCounts = [];

    /** @var array<string, mixed>|null */
    private ?array $done = null;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<array<string, mixed>> */
    private array $stages = [];

    private string $buffer = '';

    /**
     * Принять очередной кусок потока (кусок может содержать несколько событий или часть события).
     */
    public function feed(string $chunk): void
    {
        $this->buffer .= $chunk;
        $blocks = preg_split('/\r?\n\r?\n/', $this->buffer) ?: [];
        $this->buffer = (string) array_pop($blocks);

        foreach ($blocks as $block) {
            $this->consume($block);
        }
    }

    /**
     * Дочитать остаток буфера (последнее событие может прийти без завершающей пустой строки).
     */
    public function finish(): void
    {
        if (trim($this->buffer) !== '') {
            $this->consume($this->buffer);
        }

        $this->buffer = '';
    }

    private function consume(string $block): void
    {
        $event = null;
        $data = [];

        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if (str_starts_with($line, 'event:')) {
                $event = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data[] = ltrim(substr($line, 5), ' ');
            }
        }

        if ($event === null) {
            return;
        }

        $this->eventCounts[$event] = ($this->eventCounts[$event] ?? 0) + 1;
        $decoded = json_decode(implode("\n", $data), true);

        if (! is_array($decoded)) {
            $decoded = [];
        }

        switch ($event) {
            case 'token':
                $this->text .= (string) ($decoded['token'] ?? '');

                break;
            case 'replace':
                $this->text = (string) ($decoded['replace'] ?? $this->text);

                break;
            case 'done':
                $this->done = $decoded;

                break;
            case 'stage':
                $this->stages[] = $decoded;

                break;
            case 'error':
            case 'verification_failed':
                $this->errors[] = $event.': '.(is_string($decoded['error'] ?? null) ? $decoded['error'] : mb_substr(implode(' ', $data), 0, 300));

                break;
            default:
                break;
        }
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function done(): ?array
    {
        return $this->done;
    }

    /**
     * @return array<string, int>
     */
    public function eventCounts(): array
    {
        return $this->eventCounts;
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
