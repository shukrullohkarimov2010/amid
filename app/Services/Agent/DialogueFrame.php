<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;

/**
 * Кадр диалога: последний удавшийся запрос — разобранный вопрос и план, по которому он выполнен.
 *
 * Лежит в `chat_messages.meta.frame` сообщения ассистента. Ветка копирует meta сообщений вместе с кадром, поэтому
 * кадр ветки — кадр её последнего ответа. В кадре нет ни данных, ни прав: прав в плане не хранится, а область доступа
 * при наследовании берётся заново у нынешнего пользователя (`FollowUpResolver`).
 *
 * `resultDigest` — показанные строки для перерисовки без нового запроса (CONTRACTS C5); пока не заполняется,
 * перерисовка повторяет запрос.
 */
final readonly class DialogueFrame
{
    public const VERSION = 1;

    /**
     * @param  array{tool: string, arguments: array<string, mixed>, stage: string, rationale: string, period_is_deliberate: bool}  $plan
     * @param  array<string, mixed>|null  $resultDigest
     */
    public function __construct(
        public ParsedQuestion $parsed,
        public array $plan,
        public string $question = '',
        public ?array $resultDigest = null,
        public ?array $previousWindow = null,
        public bool $comparing = false,
    ) {}

    /**
     * Кадр по плану, который только что выполнен.
     */
    public static function fromPlan(QueryPlan $plan, string $question, string $language = 'ru', string $status = 'ok', string $scopeHash = ''): self
    {
        return new self(
            parsed: ParsedQuestion::fromPlan($plan, $language, $status, $scopeHash),
            plan: [
                'tool' => $plan->tool,
                'arguments' => $plan->arguments,
                'stage' => $plan->stage,
                'rationale' => $plan->rationale,
                'period_is_deliberate' => $plan->periodIsDeliberate,
            ],
            question: $question,
        );
    }

    /**
     * План кадра — тот, что выполнялся.
     */
    public function toPlan(): QueryPlan
    {
        return new QueryPlan(
            tool: $this->plan['tool'],
            arguments: $this->plan['arguments'],
            stage: $this->plan['stage'],
            rationale: $this->plan['rationale'],
            periodIsDeliberate: $this->plan['period_is_deliberate'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'question' => $this->question,
            'parsed' => $this->parsed->toArray(),
            'plan' => $this->plan,
            'result_digest' => $this->resultDigest,
            'previous_window' => $this->previousWindow,
            'comparing' => $this->comparing,
        ];
    }

    /**
     * Кадр из сохранённого массива; испорченный или чужой версии — null (кадра нет, диалог идёт по-старому).
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ! is_array($data['parsed'] ?? null) || ! is_array($data['plan'] ?? null)) {
            return null;
        }

        $parsed = ParsedQuestion::fromArray($data['parsed']);
        $plan = $data['plan'];

        if ($parsed === null || ! is_string($plan['tool'] ?? null) || ! is_array($plan['arguments'] ?? null)) {
            return null;
        }

        return new self(
            parsed: $parsed,
            plan: [
                'tool' => $plan['tool'],
                'arguments' => $plan['arguments'],
                'stage' => (string) ($plan['stage'] ?? ''),
                'rationale' => (string) ($plan['rationale'] ?? ''),
                'period_is_deliberate' => (bool) ($plan['period_is_deliberate'] ?? false),
            ],
            question: (string) ($data['question'] ?? ''),
            previousWindow: is_string($data['previous_window']['start'] ?? null) && is_string($data['previous_window']['end'] ?? null)
                ? ['start' => $data['previous_window']['start'], 'end' => $data['previous_window']['end']] : null,
            comparing: ($data['comparing'] ?? false) === true,
            resultDigest: is_array($data['result_digest'] ?? null) ? $data['result_digest'] : null,
        );
    }
}
