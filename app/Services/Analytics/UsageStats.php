<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\ChatMessage;
use App\Models\QueryLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Статистика использования ассистента для страниц «Рабочее место» и «Аналитика».
 *
 * Ответы чата живут в двух местах, и друг друга они не дублируют: обычный чат (потоковый путь) сохраняет ответ
 * ассистента в `chat_messages` вместе с метаданными (источник, время выполнения), а API-вызов `ask` пишет строку в
 * `query_logs`. Страницы, читавшие только `query_logs`, показывали нули при полной истории чата. Здесь обе таблицы читаются
 * как один поток ответов; ничего не записывается и не достраивается, пропущенное значение остаётся пустым.
 */
final class UsageStats
{
    /**
     * Все ответы с начала периода: время, автор, источник и время выполнения, без текста вопроса.
     *
     * @return Collection<int, object{at: Carbon, user_id: int|null, source: string, ms: int|null}>
     */
    public function answersSince(Carbon $from): Collection
    {
        // Граница может прийти по часам компании, а в базе время сервера.
        $from = $from->copy()->setTimezone((string) config('app.timezone', 'UTC'));

        $logged = QueryLog::query()
            ->where('created_at', '>=', $from)
            ->get(['created_at', 'user_id', 'source', 'execution_time_ms'])
            ->map(fn (QueryLog $log): object => (object) [
                'at' => $log->created_at,
                'user_id' => $log->user_id,
                'source' => (string) $log->source,
                'ms' => (int) $log->execution_time_ms,
            ]);

        // Из метаданных берутся только два поля: сами метаданные тяжёлые (графики, вызовы инструментов).
        $chatted = ChatMessage::query()
            ->where('role', 'assistant')
            ->where('created_at', '>=', $from)
            ->selectRaw("created_at, user_id, json_extract(meta, '$.source') as src, json_extract(meta, '$.execution_time_ms') as ms")
            ->get()
            ->map(fn (ChatMessage $message): object => (object) [
                'at' => $message->created_at,
                'user_id' => $message->user_id,
                'source' => $this->plain($message->getAttribute('src')) ?: 'llm',
                'ms' => $this->milliseconds($message->getAttribute('ms')),
            ]);

        return $logged->concat($chatted)->values();
    }

    /**
     * Последние ответы с текстом вопроса и автором, новые первыми.
     *
     * Вопрос ответа из чата — ближайшее перед ним сообщение пользователя в том же диалоге.
     *
     * @return Collection<int, object{query: string, source: string, execution_time_ms: int|null, created_at: Carbon, user: User|null}>
     */
    public function recent(int $limit): Collection
    {
        $logged = QueryLog::query()
            ->with('user:id,name')
            ->select(['id', 'user_id', 'query', 'source', 'execution_time_ms', 'created_at'])
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (QueryLog $log): object => (object) [
                'query' => (string) $log->query,
                'source' => (string) $log->source,
                'execution_time_ms' => (int) $log->execution_time_ms,
                'created_at' => $log->created_at,
                'user' => $log->user,
            ]);

        // Сначала только номера последних ответов: сортировка строк с вынутыми из JSON полями упирается в память
        // сортировки MySQL («Out of sort memory») на большой таблице, а сортировка одних номеров — нет.
        $latestIds = ChatMessage::query()
            ->where('role', 'assistant')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id');

        $answers = ChatMessage::query()
            ->whereIn('id', $latestIds)
            ->selectRaw("id, conversation_id, created_at, json_extract(meta, '$.source') as src, json_extract(meta, '$.execution_time_ms') as ms")
            ->get()
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->values();

        $questions = $answers->map(fn (ChatMessage $answer): ?ChatMessage => ChatMessage::query()
            ->where('conversation_id', $answer->conversation_id)
            ->where('role', 'user')
            ->where('id', '<', $answer->id)
            ->orderByDesc('id')
            ->first(['id', 'user_id', 'content']));

        $authors = User::query()->whereIn('id', $questions->filter()->pluck('user_id')->filter()->unique())->get(['id', 'name'])->keyBy('id');

        $chatted = $answers->map(fn (ChatMessage $answer, int $index): ?object => $questions[$index] === null ? null : (object) [
            'query' => mb_substr((string) $questions[$index]->content, 0, 1000),
            'source' => $this->plain($answer->getAttribute('src')) ?: 'llm',
            'execution_time_ms' => $this->milliseconds($answer->getAttribute('ms')),
            'created_at' => $answer->created_at,
            'user' => $authors->get($questions[$index]->user_id),
        ])->filter();

        return $logged->concat($chatted)->sortByDesc(fn (object $row): int => $row->created_at?->getTimestamp() ?? 0)->take($limit)->values();
    }

    /**
     * Время выполнения из метаданных; у ответа без этого поля оно неизвестно (null), а не ноль.
     */
    private function milliseconds(mixed $value): ?int
    {
        $plain = $this->plain($value);

        return is_numeric($plain) ? (int) round((float) $plain) : null;
    }

    /**
     * Значение, вынутое из JSON: MySQL отдаёт строки в кавычках, SQLite без них.
     */
    private function plain(mixed $value): string
    {
        return trim((string) $value, '"');
    }
}
