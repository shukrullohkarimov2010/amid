<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;

/**
 * Итог работы движка: что показать человеку и что положить в метаданные ответа.
 */
final readonly class SqlOutcome
{
    /** Ответ по данным: есть вызов `sql_query` с результатом. */
    public const ANSWER = 'answer';

    /** Уточняющий вопрос, отказ, «данных за период нет» или «не удалось»: текст написан кодом или моделью без чисел. */
    public const DIALOGUE = 'dialogue';

    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  list<array<string, mixed>>  $widgets
     * @param  list<string>  $suggestions
     * @param  array{question: string, options: list<string>}|null  $clarification
     * @param  array<string, mixed>  $extra  дополнительные поля метаданных ответа
     */
    public function __construct(
        public string $kind,
        public string $content,
        public AnswerStatus $status,
        public array $toolCalls = [],
        public array $widgets = [],
        public array $suggestions = [],
        public ?array $clarification = null,
        public array $extra = [],
    ) {}

    public function isAnswer(): bool
    {
        return $this->kind === self::ANSWER;
    }
}
