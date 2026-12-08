<?php

declare(strict_types=1);

namespace App\Contracts;

use App\DTO\LLMResponse;
use App\DTO\ToolCallDefinition;
use App\Exceptions\LlmConnectionException;

interface LLMDriver
{
    /**
     * Send a chat completion request to the LLM.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<int, ToolCallDefinition>  $tools
     * @param  array<string, mixed>  $options
     */
    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse;

    /**
     * Generate an embedding vector for the given text.
     *
     * Неудача обязана быть исключением, а НЕ вектором из нулей. Нулевой
     * вектор неотличим от настоящего по форме, и вызывающий код сохранял
     * его в базу знаний: документ после этого не находился никогда,
     * а ошибки не было ни в ответе, ни в журнале вызывающего.
     *
     * @return array<int, float>
     *
     * @throws LlmConnectionException если векторизация не удалась
     */
    public function embed(string $text): array;

    /**
     * Stream a chat completion response.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<int, ToolCallDefinition>  $tools
     * @return iterable<string>
     */
    public function stream(array $messages, array $tools = []): iterable;
}
