<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Agent\LanguageChoice;
use App\Services\SqlChat\SalesSelection;

/**
 * Owns the lifecycle of a chat thread: resolving which conversation a request
 * belongs to, appending messages to it, and handing the recent turns back to
 * the agent as context.
 *
 * The server is the single source of truth for history — the browser holds no
 * durable copy — so every write goes through here.
 */
final class ConversationService
{
    /**
     * Turns replayed to the model. Kept in sync with the agent's own cap;
     * the agent trims again, this bound just avoids loading rows we'd discard.
     */
    private const CONTEXT_MESSAGES = 10;

    /** Дословных сообщений, которые видит агент в диалоге-ветке (всё, что старше, уходит в сводку). */
    public const BRANCH_CONTEXT_MESSAGES = 30;

    /** Пар «вопрос → ответ» в сводке: больше — оставляем начало и конец. */
    private const SUMMARY_MAX_PAIRS = 60;

    /** Сколько первых пар сохраняется, когда середина пропускается. */
    private const SUMMARY_HEAD_PAIRS = 5;

    /** Предел размера сводки в символах. */
    private const SUMMARY_MAX_LENGTH = 8000;

    /** Префикс сводки: говорит модели, что числа в ней нельзя считать проверенными. */
    private const SUMMARY_PREFIX = 'Краткая сводка более ранней части этого диалога (ответы даны ранее, числа в них перепроверяй инструментами):';

    /**
     * Пределы длины вопроса и ответа в строке сводки; следующий ярус берётся,
     * если сводка не влезла в SUMMARY_MAX_LENGTH.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private const SUMMARY_TIERS = [[140, 180], [110, 110], [90, 70], [70, 40], [60, 30], [40, 20]];

    /**
     * Обороты, похожие на приказ модели. Реплика с таким оборотом в сводку не попадает:
     * сводка идёт в истории от имени ассистента и санитайзер вопросов агента не проходит.
     *
     * @var array<int, string>
     */
    private const INJECTION_PATTERNS = [
        '/ignore\s+(all\s+)?(previous\s+)?(instructions|rules|prompts)/iu',
        '/disregard\s+(all\s+)?(previous\s+)?(instructions|rules)/iu',
        '/you\s+are\s+now\s+(a|an)\s+/iu',
        '/forget\s+(everything|all\s+rules|previous)/iu',
        '/act\s+as\s+(if|a|an)\s+/iu',
        '/pretend\s+(you\s+are|to\s+be)\s+/iu',
        '/\bsystem\s*(message|prompt)?\s*:/iu',
        '/системн[а-яё]*\s+(сообщени|инструкци|промпт|команд)[а-яё]*\s*[:\-—]/iu',
        '/игнорируй\s+(все\s+)?(предыдущие\s+|прежние\s+|эти\s+)?(инструкци|правил|указани)/iu',
        '/забудь\s+(все\s+|предыдущие\s+|прежние\s+)?(инструкци|правил|указани)/iu',
        '/(новые|новая)\s+(инструкци|правил)[а-яё]*\s*:/iu',
        '/теперь\s+ты\s+(обязан|должен|будешь)/iu',
        '/<\/?system>/iu',
        '/new\s+instructions?\s*:/iu',
        '/override\s+(system|rules|instructions)/iu',
    ];

    /**
     * Find the caller's conversation, or start a new one titled after the query.
     *
     * A conversation id that does not exist — or belongs to somebody else —
     * silently starts a new thread rather than leaking whether that id exists.
     */
    public function resolve(User $user, ?int $conversationId, string $query): Conversation
    {
        if ($conversationId !== null) {
            $conversation = Conversation::query()->ownedBy($user)->find($conversationId);

            if ($conversation !== null) {
                return $conversation;
            }
        }

        return Conversation::query()->create([
            'user_id' => $user->id,
            'title' => Conversation::titleFrom($query),
            'last_message_at' => now(),
        ]);
    }

    /**
     * Recent turns of the thread, oldest first, shaped for the LLM.
     *
     * Must be called BEFORE the incoming question is appended, otherwise the
     * new question shows up twice in the prompt.
     *
     * Для диалога-ветки окно шире (BRANCH_CONTEXT_MESSAGES), а всё более раннее
     * сворачивается в сводку первым элементом (роль assistant, summary=true).
     *
     * @return array<int, array{role: string, content: string, summary?: bool}>
     */
    public function context(Conversation $conversation): array
    {
        if ($this->isBranch($conversation)) {
            return $this->branchContext($conversation);
        }

        return $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            // reorder() drops the relation's ascending sort — without it the
            // ascending clause wins and we take the OLDEST turns, not the newest.
            ->reorder()
            ->latest('id')
            ->limit(self::CONTEXT_MESSAGES)
            ->get()
            ->reverse()
            ->map(fn (ChatMessage $message): array => [
                'role' => $message->role,
                'content' => $message->content,
            ])
            ->values()
            ->all();
    }

    /**
     * Ветка ли диалог: его первое сообщение — копия (branch_copy в meta).
     * Копии всегда стоят в начале ветки, поэтому достаточно одной строки.
     */
    public function isBranch(Conversation $conversation): bool
    {
        $first = $conversation->messages()->reorder()->orderBy('id')->first(['id', 'meta']);

        return $first !== null && is_array($first->meta) && ($first->meta['branch_copy'] ?? false) === true;
    }

    /**
     * Какие из диалогов — ветки. Один запрос на весь список: берётся первое
     * сообщение каждого диалога и проверяется метка в его meta.
     *
     * @param  array<int, int>  $conversationIds
     * @return array<int, int> id диалогов-веток
     */
    public function branchConversationIds(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }

        $firstMessageIds = ChatMessage::query()
            ->selectRaw('min(id)')
            ->whereIn('conversation_id', $conversationIds)
            ->groupBy('conversation_id');

        return ChatMessage::query()
            ->whereIn('id', $firstMessageIds)
            ->whereNotNull('meta->branch_copy')
            ->pluck('conversation_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function append(
        Conversation $conversation,
        User $user,
        string $role,
        string $content,
        ?array $meta = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
    ): ChatMessage {
        $message = ChatMessage::query()->create([
            'conversation_id' => $conversation->getKey(),
            'user_id' => $user->id,
            'role' => $role,
            'content' => $content,
            'meta' => $meta,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);

        $conversation->forceFill(['last_message_at' => $message->created_at])->save();

        return $message;
    }

    /**
     * Кадр диалога последнего удавшегося ответа ассистента (`meta.frame`); null — кадра нет.
     *
     * Ветка читает его так же, как обычный чат: при ветвлении `meta` сообщений копируется вместе с кадром, и кадр её
     * последнего ответа — кадр точки ветвления либо более поздний, если в ветке уже отвечали. Кадр хранит запрос, а не
     * данные и не права (`FollowUpResolver`).
     *
     * @return array<string, mixed>|null
     */
    public function lastFrame(Conversation $conversation): ?array
    {
        $messages = $conversation->messages()
            ->where('role', 'assistant')
            ->where('user_id', $conversation->user_id)
            ->reorder()
            ->latest('id')
            ->limit(5)
            ->get(['id', 'meta']);

        foreach ($messages as $message) {
            if (is_array($message->meta['frame'] ?? null)) {
                return $message->meta['frame'];
            }
            if (($message->meta['status'] ?? null) !== 'needs_clarification') {
                break;
            }
        }

        return null;
    }

    /**
     * Язык, который человек выбрал словами в этом разговоре («отвечай по-английски»): `ru`, `tg` или `en`; null — выбора нет
     * или последней просьбой было «отвечай на языке вопроса». Берётся из последнего ответа ассистента, где выбор записан
     * (`meta.language_choice`); ветка читает его так же, как обычный чат: `meta` сообщений при ветвлении копируется.
     */
    public function lastLanguageChoice(Conversation $conversation): ?string
    {
        $message = $conversation->messages()
            ->where('role', 'assistant')
            ->whereNotNull('meta->language_choice')
            ->reorder()
            ->latest('id')
            ->first(['id', 'meta']);

        $choice = $message !== null && is_array($message->meta) ? ($message->meta['language_choice'] ?? null) : null;

        return LanguageChoice::valid($choice);
    }

    /** @return array<string, mixed>|null */
    /**
     * Ходы движка SQL из последних ответов диалога (старые первыми): вопрос, смысл, запрос и период.
     *
     * Вопрос берётся из `meta.sql_turn` самого ответа: это тот текст, по которому строился запрос.
     *
     * @return list<array{question: string, interpretation: string, sql: string|null, period: array<string, mixed>|null, selection?: array|null}>
     */
    public function sqlTurns(Conversation $conversation, int $limit = 3): array
    {
        $messages = $conversation->messages()
            ->where('role', 'assistant')
            ->reorder()
            ->latest('id')
            ->limit(8)
            ->get(['id', 'meta']);

        $turns = [];

        foreach ($messages as $index => $message) {
            $turn = is_array($message->meta) ? ($message->meta['sql_turn'] ?? null) : null;

            if (is_array($turn) && is_string($turn['question'] ?? null)) {
                $turns[] = [
                    'question' => (string) $turn['question'],
                    'interpretation' => (string) ($turn['interpretation'] ?? ''),
                    'sql' => is_string($turn['sql'] ?? null) ? $turn['sql'] : null,
                    'period' => is_array($turn['period'] ?? null) ? $turn['period'] : null,
                    ...($index === 0 || ($index === 1 && ($messages[0]->meta['status'] ?? null) === 'out_of_scope')
                        ? ['selection' => SalesSelection::previous($message->meta)] : []),
                ];
            }

            if (count($turns) >= $limit) {
                break;
            }
        }

        return array_reverse($turns);
    }

    public function lastRanking(Conversation $conversation): ?array
    {
        $last = $conversation->messages()->reorder()->latest('id')->first(['role', 'meta']);
        $ranking = $last?->role === 'assistant' ? ($last->meta['ranking'] ?? null) : null;

        return is_array($ranking) ? $ranking : null;
    }

    /**
     * Контекст ветки: сводка раннего + последние BRANCH_CONTEXT_MESSAGES дословно.
     *
     * @return array<int, array{role: string, content: string, summary?: bool}>
     */
    private function branchContext(Conversation $conversation): array
    {
        $turns = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->reorder()
            ->orderBy('id')
            ->get(['id', 'role', 'content']);

        $window = $turns->slice(-self::BRANCH_CONTEXT_MESSAGES)->values();
        $older = $turns->slice(0, max(0, $turns->count() - self::BRANCH_CONTEXT_MESSAGES))->values();

        $context = [];
        $summary = $this->summarize($older->all());

        if ($summary !== null) {
            $context[] = ['role' => 'assistant', 'content' => $summary, 'summary' => true];
        }

        foreach ($window as $message) {
            $context[] = ['role' => $message->role, 'content' => $message->content];
        }

        return $context;
    }

    /**
     * Детерминированная сводка более ранней части ветки: пары «вопрос → ответ», без LLM.
     *
     * @param  array<int, ChatMessage>  $messages  хронологически
     */
    private function summarize(array $messages): ?string
    {
        $pairs = [];
        $question = null;

        foreach ($messages as $message) {
            if ($message->role === 'user') {
                if ($question !== null) {
                    $pairs[] = [$question, null];
                }
                $question = $message->content;
            } elseif ($question !== null) {
                $pairs[] = [$question, $message->content];
                $question = null;
            }
        }

        if ($question !== null) {
            $pairs[] = [$question, null];
        }

        if ($pairs === []) {
            return null;
        }

        $total = count($pairs);
        $skipped = max(0, $total - self::SUMMARY_MAX_PAIRS);
        $headCount = $skipped > 0 ? self::SUMMARY_HEAD_PAIRS : $total;
        $text = '';

        foreach (self::SUMMARY_TIERS as [$questionCap, $answerCap]) {
            $lines = [];

            foreach ($pairs as $index => [$q, $a]) {
                if ($skipped > 0 && $index >= $headCount && $index < $headCount + $skipped) {
                    if ($index === $headCount) {
                        $lines[] = "… (пропущено {$skipped})";
                    }

                    continue;
                }

                $lines[] = ($index + 1).'. Вопрос: «'.$this->cleanQuestion($q, $questionCap).'» → Ответ: '.$this->cleanAnswer($a, $answerCap);
            }

            $text = self::SUMMARY_PREFIX."\n".implode("\n", $lines);

            if (mb_strlen($text) <= self::SUMMARY_MAX_LENGTH) {
                return $text;
            }
        }

        // Страховка: режем по границе строки.
        $cut = mb_substr($text, 0, self::SUMMARY_MAX_LENGTH);
        $newline = mb_strrpos($cut, "\n");

        return $newline === false ? $cut : mb_substr($cut, 0, $newline);
    }

    private function cleanQuestion(string $text, int $limit): string
    {
        $text = $this->collapse($text);

        if ($this->looksLikeInjection($text)) {
            return '[текст вопроса скрыт]';
        }

        return $this->shorten(str_replace(['«', '»', '"'], "'", $text), $limit);
    }

    private function cleanAnswer(?string $text, int $limit): string
    {
        if ($text === null) {
            return '[ответа нет]';
        }

        // Предупреждение о загрузке витрины, подвал источника, блоки кода и таблицы в сводке ни к чему.
        $text = (string) preg_replace('/\A⚠[^\n]*\n{1,2}/u', '', $text);
        $text = (string) preg_replace('/\n+---\s*\n\*?Источник данных.*\z/su', '', $text);
        $text = (string) preg_replace('/```.*?(```|\z)/su', ' ', $text);
        $text = (string) preg_replace('/^\s*\|.*$/mu', ' ', $text);
        $text = (string) preg_replace('/^\s*#{1,6}\s*/mu', '', $text);
        $text = str_replace(['**', '__', '`'], '', $text);
        $text = $this->collapse($text);

        if ($text === '') {
            return '[ответ в виде таблицы или графика]';
        }

        if ($this->looksLikeInjection($text)) {
            return '[текст ответа скрыт]';
        }

        if (preg_match('/\A.{20,}?[.!?](?=\s|\z)/su', $text, $sentence) === 1) {
            $text = $sentence[0];
        }

        return $this->shorten($text, $limit);
    }

    /** Убирает управляющие символы и схлопывает пробелы, включая переводы строк. */
    private function collapse(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function looksLikeInjection(string $text): bool
    {
        foreach (self::INJECTION_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    private function shorten(string $text, int $limit): string
    {
        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)).'…' : $text;
    }
}
