<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;

/**
 * Готовый ответ по результату запроса: текст целиком (с обязательными частями кода) и вызов `sql_query` с данными.
 */
final readonly class ComposedAnswer
{
    /**
     * @param  bool  $modelText  в тексте есть формулировка модели (а не пересказ таблицы кодом)
     * @param  list<string>  $caveats  оговорки каталога, вошедшие в текст
     */
    public function __construct(
        public string $content,
        public ToolCall $toolCall,
        public AnswerStatus $status,
        public bool $modelText,
        public array $caveats,
    ) {}
}
