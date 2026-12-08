<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * Exception thrown when the LLM service (Ollama) is unavailable or connection fails.
 */
final class LlmConnectionException extends \RuntimeException
{
    public static function connectionFailed(string $message = ''): self
    {
        return new self($message ?: 'Не удалось подключиться к языковой модели.');
    }

    /**
     * Векторизация не удалась.
     *
     * Отдельный повод, а не общий отказ соединения: модель векторизации
     * ставится отдельно от основной (nomic-embed-text рядом с qwen), и она
     * может отсутствовать при полностью исправном чате. Настраивающему
     * нужно знать, какую из двух поднимать.
     */
    public static function embeddingFailed(string $reason = ''): self
    {
        return new self(
            'Не удалось векторизовать текст'.($reason === '' ? '.' : ': '.$reason)
        );
    }
}
