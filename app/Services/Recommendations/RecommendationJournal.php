<?php

declare(strict_types=1);

namespace App\Services\Recommendations;

use App\DTO\ToolCall;
use App\Models\Recommendation;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Журнал: что агент посоветовал, кому и по каким числам.
 *
 * Записывает приложение, а не модель. Модель к таблице не обращается ни на
 * чтение, ни на запись: она формулирует ответ, а разбор её ответа обратно
 * в пары товар — магазин был бы гаданием по тексту. Источник записи —
 * результат инструмента, то есть ровно те строки, по которым совет и был
 * посчитан.
 *
 * Запись никогда не мешает ответу. Недоступная база — повод для строчки
 * в логе, а не для отказа: пользователь спрашивал про продажи, и упавший
 * журнал не должен превращать готовый ответ в ошибку.
 */
final class RecommendationJournal
{
    /**
     * Сколько дней тот же совет по той же паре считается повтором.
     *
     * Один и тот же вопрос задают несколько раз в неделю, и без этого окна
     * журнал за месяц состоял бы из тридцати копий одной строки, а замер
     * эффекта считал бы одну рекомендацию тридцатью.
     */
    private const REPEAT_WINDOW_DAYS = 30;

    /** Сколько строк одного ответа попадает в журнал. */
    private const MAX_PER_ANSWER = 10;

    /**
     * Причина, при которой действовать не рекомендуется.
     *
     * «Новинка ещё разгоняется» — это совет ничего не делать, и мерить
     * через месяц «сработало ли» здесь нечего: срабатывать было нечему.
     */
    private const NO_ACTION_CAUSE = 'новинка';

    /**
     * Записать рекомендации, попавшие в ответ.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return int сколько строк записано
     */
    public function record(?User $user, array $toolCalls): int
    {
        if ($user === null) {
            return 0;
        }

        try {
            return $this->store($user, $toolCalls);
        } catch (\Throwable $e) {
            Log::warning('Не удалось записать рекомендации в журнал', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }

    /**
     * Рекомендации, по которым уже можно мерить эффект.
     *
     * Зрелость считается по данным, а не по календарю: рекомендация,
     * выданная три недели назад по витрине, которая с тех пор не
     * обновлялась, не измерима — сравнивать не с чем.
     *
     * @return list<Recommendation>
     */
    public function ripe(User $user, string $lastDataDate, int $minElapsedDays, int $limit): array
    {
        $boundary = date('Y-m-d', strtotime($lastDataDate.' -'.$minElapsedDays.' days'));

        $rows = Recommendation::query()
            ->where('user_id', $user->id)
            ->whereDate('period_end', '<=', $boundary)
            ->orderByDesc('created_at')
            ->limit($limit * 4)
            ->get();

        // По одной паре берётся самый свежий совет. Более ранние остаются
        // в журнале, но в замер не идут: измерять эффект рекомендации,
        // которую уже сменила другая, нечестно — действовали по последней.
        $latest = [];

        foreach ($rows as $row) {
            $latest[$row->pairKey()] ??= $row;
        }

        return array_slice(array_values($latest), 0, $limit);
    }

    /**
     * Сколько советов вообще записано за пользователем.
     *
     * Нужно, чтобы отличить «агент ничего не советовал» от «советовал,
     * но мерить ещё рано»: для пользователя это разные ответы, и второй
     * без этого числа звучал бы как первый.
     */
    public function count(User $user): int
    {
        return Recommendation::query()->where('user_id', $user->id)->count();
    }

    /**
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function store(User $user, array $toolCalls): int
    {
        $written = 0;

        foreach ($toolCalls as $call) {
            $parsed = $this->underperformanceData($call);

            if ($parsed === null) {
                continue;
            }

            [$rows, $period] = $parsed;

            foreach (array_slice($rows, 0, self::MAX_PER_ANSWER) as $row) {
                if (! is_array($row) || ! $this->actionable($row)) {
                    continue;
                }

                if ($this->recentlyRecorded($user, $row)) {
                    continue;
                }

                Recommendation::create([
                    'user_id' => $user->id,
                    'product_name' => (string) $row['product_name'],
                    'sku' => $this->stringOrNull($row['sku'] ?? null),
                    'category' => $this->stringOrNull($row['category'] ?? null),
                    'warehouse' => (string) $row['warehouse'],
                    'cause' => (string) $row['cause'],
                    'action' => (string) $row['action'],
                    'shortfall' => (float) ($row['shortfall'] ?? 0),
                    'fact' => (float) ($row['fact'] ?? 0),
                    'expected' => (float) ($row['expected'] ?? 0),
                    'period_start' => $period['start'],
                    'period_end' => $period['end'],
                ]);

                $written++;
            }
        }

        if ($written > 0) {
            Log::info('Рекомендации записаны в журнал', [
                'user_id' => $user->id,
                'count' => $written,
            ]);
        }

        return $written;
    }

    /**
     * Строки и окно успешного разбора недобора.
     *
     * @return array{0: array<int, mixed>, 1: array{start: string, end: string}}|null
     */
    private function underperformanceData(ToolCall $call): ?array
    {
        if ($call->name !== 'analyze_underperformance' || ! is_array($call->result)) {
            return null;
        }

        if (($call->result['success'] ?? false) !== true) {
            return null;
        }

        $data = $call->result['data'] ?? null;

        if (! is_array($data) || ! is_array($data['rows'] ?? null) || $data['rows'] === []) {
            return null;
        }

        $period = $data['period'] ?? null;

        // Без окна рекомендация не измерима: неизвестно, от какой границы
        // отсчитывать «что было после». Записывать её незачем.
        if (! is_array($period) || ! is_string($period['start'] ?? null) || ! is_string($period['end'] ?? null)) {
            return null;
        }

        return [$data['rows'], ['start' => $period['start'], 'end' => $period['end']]];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function actionable(array $row): bool
    {
        if (! is_string($row['product_name'] ?? null) || ! is_string($row['warehouse'] ?? null)) {
            return false;
        }

        if (! is_string($row['cause'] ?? null) || ! is_string($row['action'] ?? null)) {
            return false;
        }

        return $row['cause'] !== self::NO_ACTION_CAUSE;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function recentlyRecorded(User $user, array $row): bool
    {
        return Recommendation::query()
            ->where('user_id', $user->id)
            ->where('product_name', $row['product_name'])
            ->where('warehouse', $row['warehouse'])
            // Причина входит в сравнение: сменилась причина — сменился и
            // совет. «Довезти» после «сравнять цену» — это другая
            // рекомендация, и мерить её надо отдельно.
            ->where('cause', $row['cause'])
            ->where('created_at', '>=', now()->subDays(self::REPEAT_WINDOW_DAYS))
            ->exists();
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
