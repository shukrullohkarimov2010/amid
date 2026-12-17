<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Services\Data\ClickHouseService;
use Closure;

/**
 * Пул запросов одного анализа: один и тот же запрос не выполняется дважды и не списывает бюджет дважды.
 *
 * Шаги анализа независимы друг от друга и нередко нуждаются в одних и тех же числах (итог периода нужен и сверке, и
 * разложению). Пул хранит результат по ключу, в который входит отпечаток области доступа: результат, полученный под
 * одной областью, не отдаётся под другой, даже если пул по ошибке дожил до другого пользователя.
 *
 * Выполнение — последовательное. Пул не параллелит запросы: очередь приложения синхронна, а лимит времени бюджета
 * важнее выигрыша от параллелизма на запросах по несколько сотен миллисекунд.
 */
final class QueryPool
{
    /** @var array<string, mixed> */
    private array $memo = [];

    /** @var list<array{id: string, purpose: string, rows: int, ms: int, cached: bool}> */
    private array $log = [];

    private int $sequence = 0;

    public function __construct(
        private readonly AnalysisBudget $budget,
        private readonly string $scopeHash,
        private readonly string $analysisId = 'insight',
        private readonly ?ClickHouseService $clickHouse = null,
    ) {}

    /**
     * Прочитать запрос к витрине. Повтор того же текста под той же областью — из памяти, без траты бюджета.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws BudgetExhaustedException
     */
    public function read(string $sql, string $purpose): array
    {
        if ($this->clickHouse === null) {
            throw new \LogicException('У пула нет источника: запросы к витрине выполнить нечем.');
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->remember($purpose, ['sql' => $sql], fn (): array => $this->clickHouse->readQuery($sql));

        return $rows;
    }

    /**
     * Выполнить вычисление один раз на ключ: повтор берётся из памяти и бюджет не списывает.
     *
     * Результат вычисления — список строк (или иная структура); число строк в журнал берётся, если это массив.
     *
     * @param  array<string, mixed>  $key  параметры запроса, определяющие его результат
     * @param  Closure(): mixed  $compute
     *
     * @throws BudgetExhaustedException
     */
    public function remember(string $purpose, array $key, Closure $compute): mixed
    {
        $hash = sha1($this->scopeHash.'|'.$purpose.'|'.json_encode($key, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $id = $this->analysisId.'-'.(++$this->sequence);

        if (array_key_exists($hash, $this->memo)) {
            $this->log[] = ['id' => $id, 'purpose' => $purpose, 'rows' => $this->rowCount($this->memo[$hash]), 'ms' => 0, 'cached' => true];

            return $this->memo[$hash];
        }

        $this->budget->spend();

        $started = microtime(true);
        $result = $compute();
        $milliseconds = (int) round((microtime(true) - $started) * 1000);

        $this->memo[$hash] = $result;
        $this->log[] = ['id' => $id, 'purpose' => $purpose, 'rows' => $this->rowCount($result), 'ms' => $milliseconds, 'cached' => false];

        return $result;
    }

    /**
     * Идентификатор последнего записанного запроса (для ссылок из находок).
     */
    public function lastId(): string
    {
        return $this->log === [] ? '' : $this->log[array_key_last($this->log)]['id'];
    }

    /**
     * @return list<array{id: string, purpose: string, rows: int, ms: int, cached: bool}>
     */
    public function log(): array
    {
        return $this->log;
    }

    /**
     * Сколько запросов реально ушло в витрину.
     */
    public function executed(): int
    {
        return count(array_filter($this->log, static fn (array $entry): bool => ! $entry['cached']));
    }

    private function rowCount(mixed $result): int
    {
        return is_array($result) ? count($result) : 0;
    }
}
