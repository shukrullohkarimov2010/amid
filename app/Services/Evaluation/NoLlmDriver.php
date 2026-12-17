<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\Enums\FinishReason;
use App\Exceptions\LlmConnectionException;

/**
 * Драйвер «без модели» для прогона уровня plan.
 *
 * Любое обращение к модели считается и отклоняется исключением соединения: код приложения при этом идёт
 * по тому же запасному пути, что и при недоступной модели, — берёт вывод инструментов. Так проверяется всё,
 * что делает код (разбор вопроса, план, выбор источника, SQL, числа, виджеты), без платных вызовов и
 * без отправки данных наружу. Число отклонённых обращений показывает, сколько вызовов модели понадобилось бы
 * на этом вопросе минимум.
 */
final class NoLlmDriver implements LLMDriver
{
    private int $refused = 0;

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        $this->refused++;

        return new LLMResponse(content: '', toolCalls: [], finishReason: FinishReason::Error);
    }

    public function embed(string $text): array
    {
        $this->refused++;

        throw LlmConnectionException::embeddingFailed('Уровень plan: обращение к модели отключено.');
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        $this->refused++;

        return [];
    }

    public function refusedCalls(): int
    {
        return $this->refused;
    }

    public function resetCounter(): void
    {
        $this->refused = 0;
    }
}
