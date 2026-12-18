<?php

declare(strict_types=1);

namespace App\DTO\Agent;

use App\DTO\ToolCall;

/**
 * Итог одной попытки перестроить вызов по расхождению вопроса с посчитанным.
 *
 * Три исхода: чинить нечего или не вышло (`untouched` — ответ идёт прежним путём, уточнением), вызов перестроен и теперь
 * сошёлся с вопросом (`repaired` — вызовы, новый текст ответа и список изменений для пометки), либо источник отказал —
 * на перестроенном вызове или раньше в этом же вопросе (`outage` — это не «не понял», и отвечать нужно как при сбое источника).
 */
final readonly class MeaningRepairResult
{
    /**
     * @param  list<ToolCall>  $history  вызовы, по которым строится ответ (только у `repaired`)
     * @param  list<string>  $changes  что изменено, словами для пользователя
     */
    private function __construct(
        private string $status,
        public array $history = [],
        public string $content = '',
        public array $changes = [],
        public ?ToolCall $failed = null,
    ) {}

    public static function untouched(): self
    {
        return new self('untouched');
    }

    /**
     * @param  list<ToolCall>  $history
     * @param  list<string>  $changes
     */
    public static function repaired(array $history, string $content, array $changes): self
    {
        return new self('repaired', $history, $content, $changes);
    }

    /**
     * @param  ToolCall|null  $failed  перестроенный вызов, на котором источник отказал; null — отказ записан раньше, до починки
     */
    public static function outage(?ToolCall $failed = null): self
    {
        return new self('outage', failed: $failed);
    }

    public function isRepaired(): bool
    {
        return $this->status === 'repaired';
    }

    public function isOutage(): bool
    {
        return $this->status === 'outage';
    }
}
