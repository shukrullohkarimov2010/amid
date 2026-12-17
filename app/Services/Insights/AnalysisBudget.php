<?php

declare(strict_types=1);

namespace App\Services\Insights;

use Closure;

/**
 * Бюджет одного анализа: сколько запросов к витрине, сколько секунд и как глубоко спускаться (контракт C7).
 *
 * Пределы берутся из `config/semantic-layer.php → insights.budget`, а не из кода. Исчерпание бюджета не обрывает
 * анализ молча и не уходит в бесконечный цикл: шаг записывает, что осталось непроверенным, результат помечается
 * `coverage.truncated = true`, а ответ называет непроверенное.
 *
 * Время идёт от создания бюджета (стенные часы), потому что для пользователя важно, сколько он ждёт ответа,
 * а не сколько работал сервер. Часы подменяемы — для проверки исчерпания времени без ожидания.
 */
final class AnalysisBudget
{
    private readonly float $startedAt;

    private int $queries = 0;

    /** @var list<string> */
    private array $notChecked = [];

    private ?string $exhaustedBy = null;

    /**
     * @param  Closure(): float|null  $clock  секунды с дробной частью; по умолчанию — microtime(true)
     */
    public function __construct(
        public readonly int $maxQueries = 12,
        public readonly float $maxSeconds = 20.0,
        public readonly int $maxDepth = 3,
        public readonly int $groupsPerLevel = 5,
        public readonly float $minCumulativeShare = 0.8,
        private readonly ?Closure $clock = null,
    ) {
        $this->startedAt = $this->now();
    }

    public static function fromConfig(?Closure $clock = null): self
    {
        $budget = (array) config('semantic-layer.insights.budget', []);

        return new self(
            maxQueries: max(1, (int) ($budget['max_queries'] ?? 12)),
            maxSeconds: max(0.1, (float) ($budget['max_seconds'] ?? 20)),
            maxDepth: max(1, (int) ($budget['max_depth'] ?? 3)),
            groupsPerLevel: max(1, (int) ($budget['groups_per_level'] ?? 5)),
            minCumulativeShare: min(1.0, max(0.1, (float) ($budget['min_cumulative_share'] ?? 0.8))),
            clock: $clock,
        );
    }

    /**
     * Можно ли выполнить ещё один запрос.
     */
    public function canSpend(): bool
    {
        return $this->exhaustionReason() === null;
    }

    /**
     * Списать запрос; при исчерпании бюджета — исключение, и запрос не выполняется.
     *
     * @throws BudgetExhaustedException
     */
    public function spend(): void
    {
        $reason = $this->exhaustionReason();

        if ($reason !== null) {
            $this->exhaustedBy ??= $reason;

            throw new BudgetExhaustedException($reason);
        }

        $this->queries++;
    }

    /**
     * Чем исчерпан бюджет: `queries`, `time` либо null, если ещё нет.
     */
    public function exhaustionReason(): ?string
    {
        if ($this->queries >= $this->maxQueries) {
            return BudgetExhaustedException::QUERIES;
        }

        return $this->elapsedSeconds() >= $this->maxSeconds ? BudgetExhaustedException::TIME : null;
    }

    public function queries(): int
    {
        return $this->queries;
    }

    public function elapsedSeconds(): float
    {
        return max(0.0, $this->now() - $this->startedAt);
    }

    public function elapsedMilliseconds(): int
    {
        return (int) round($this->elapsedSeconds() * 1000);
    }

    /**
     * Записать, что осталось непроверенным из-за бюджета (повтор не дублируется).
     */
    public function noteNotChecked(string $what): void
    {
        if (! in_array($what, $this->notChecked, true)) {
            $this->notChecked[] = $what;
        }
    }

    /**
     * @return list<string>
     */
    public function notChecked(): array
    {
        return $this->notChecked;
    }

    /**
     * Результат неполон: бюджет мешал проверить часть разрезов.
     */
    public function truncated(): bool
    {
        return $this->notChecked !== [];
    }

    public function exhaustedBy(): ?string
    {
        return $this->exhaustedBy;
    }

    /**
     * Группы, которые стоит раскрывать на следующем уровне: самые весомые, дающие вместе не меньше заданной доли
     * общего вклада, но не больше `groupsPerLevel` штук.
     *
     * @param  array<string, float>  $contributions  группа => вклад (по модулю), любой порядок
     * @return list<string>
     */
    public function groupsToDescendInto(array $contributions): array
    {
        $contributions = array_filter(array_map(static fn (float $value): float => abs($value), $contributions), static fn (float $value): bool => $value > 0.0);
        arsort($contributions);
        $total = array_sum($contributions);

        if ($total <= 0.0) {
            return [];
        }

        $selected = [];
        $cumulative = 0.0;

        foreach ($contributions as $group => $value) {
            if (count($selected) >= $this->groupsPerLevel || $cumulative / $total >= $this->minCumulativeShare) {
                break;
            }

            $selected[] = (string) $group;
            $cumulative += $value;
        }

        return $selected;
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : (float) ($this->clock)();
    }
}
