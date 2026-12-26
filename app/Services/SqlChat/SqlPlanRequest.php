<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Всё, что планировщик получает на вход одним вызовом модели.
 */
final readonly class SqlPlanRequest
{
    /**
     * @param  array<string, array{last_date: string|null, last_day_complete: bool}>  $windows  представление => последний загруженный день
     * @param  list<array{role: string, content: string}>  $history  последние реплики диалога
     * @param  list<array{question: string, interpretation: string, sql: string|null, period: array<string, mixed>|null, selection?:array|null}>  $turns  прошлые ходы с их запросами
     * @param  string  $hints  опознанные сущности (подсказка, а не решение)
     * @param  string  $roleNote  что видно роли пользователя
     * @param  array{start: string, end: string}|null  $periodOverride  период, выбранный на панели: обязателен
     * @param  list<string>  $candidates  слова и названия, подтверждённые справочниками: ими можно отбирать по названию
     */
    public function __construct(
        public string $question,
        public string $today,
        public string $catalogText,
        public array $windows = [],
        public array $history = [],
        public array $turns = [],
        public string $hints = '',
        public string $roleNote = '',
        public ?array $periodOverride = null,
        public string $language = 'ru',
        public array $candidates = [],
    ) {}

    public function asksForWholeNetwork(): bool
    {
        return preg_match('/\b(?:по всей сети|во всей сети|по сети в целом|вся сеть)\b/iu', $this->question) === 1;
    }
}
