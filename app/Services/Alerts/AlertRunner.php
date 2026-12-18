<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Models\AlertRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Запуск проверок правил по расписанию. Идемпотентен: правило проверяется, только если с последней проверки
 * наступило новое место расписания (час, «09:00», будний день), поэтому повторный запуск в тот же час ничего не делает.
 *
 * Правило, которое в прошлый раз проверить не удалось, перепроверяется не дожидаясь следующего места расписания —
 * через четверть часа, иначе суточное правило после сбоя источника молчало бы до завтра.
 */
final class AlertRunner
{
    /** Через сколько минут перепроверять правило в состоянии «не проверено». */
    public const RETRY_UNVERIFIED_AFTER_MINUTES = 15;

    public function __construct(private readonly AlertEvaluator $evaluator) {}

    /**
     * @return array{checked: int, triggered: int, unverified: int, skipped: int, failed: int}
     */
    public function runDue(?CarbonInterface $now = null, ?int $ruleId = null, bool $force = false): array
    {
        $now ??= now();
        $counts = ['checked' => 0, 'triggered' => 0, 'unverified' => 0, 'skipped' => 0, 'failed' => 0];

        $rules = AlertRule::query()
            ->where('is_active', true)
            ->when($ruleId !== null, fn ($query) => $query->whereKey($ruleId))
            ->with('owner')
            ->orderBy('id')
            ->get();

        foreach ($rules as $rule) {
            if (! $force && ! $this->isDue($rule, $now)) {
                $counts['skipped']++;

                continue;
            }

            try {
                $this->evaluator->check($rule, $now);
            } catch (\Throwable $e) {
                // Одно сломанное правило не останавливает остальные. Его состояние не меняется: «ок» по сбою писать нельзя.
                Log::error('Alert rule check crashed', ['rule_id' => $rule->getKey(), 'error' => $e->getMessage()]);
                $counts['failed']++;

                continue;
            }

            $counts['checked']++;

            if ($rule->last_state === AlertRule::STATE_TRIGGERED) {
                $counts['triggered']++;
            } elseif ($rule->last_state === AlertRule::STATE_UNVERIFIED) {
                $counts['unverified']++;
            }
        }

        return $counts;
    }

    public function isDue(AlertRule $rule, CarbonInterface $now): bool
    {
        $slot = ScheduleSlots::latestForRule($rule, $now);

        if (ScheduleSlots::isDue($slot, $rule->last_checked_at, $rule->created_at)) {
            return true;
        }

        return $rule->last_state === AlertRule::STATE_UNVERIFIED
            && $rule->last_checked_at !== null
            && $rule->last_checked_at->copy()->addMinutes(self::RETRY_UNVERIFIED_AFTER_MINUTES)->lessThanOrEqualTo($now);
    }
}
