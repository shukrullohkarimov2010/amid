<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Models\User;

/**
 * Вопрос, который получает движок SQL: очищенный текст, кто спрашивает и что уже было в диалоге.
 */
final readonly class SqlQuestion
{
    /**
     * @param  list<array{role: string, content: string}>  $history  реплики диалога (последние)
     * @param  list<array{question: string, interpretation: string, sql: string|null, period: array<string, mixed>|null, selection?:array|null}>  $turns  прошлые ходы движка с их запросами
     * @param  array{start: string, end: string}|null  $periodOverride  период, выбранный на панели
     * @param  list<string>  $askedBefore  вопросы, которые уже задавались или предлагались: не предлагать снова
     */
    public function __construct(
        public string $text,
        public ?User $user,
        public string $language = 'ru',
        public array $history = [],
        public array $turns = [],
        public ?array $periodOverride = null,
        public array $askedBefore = [],
    ) {}
}
