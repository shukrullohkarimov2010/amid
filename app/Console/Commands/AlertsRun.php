<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alerts\AlertRunner;
use Illuminate\Console\Command;

/**
 * Проверка правил оповещений, которым подошло время.
 *
 * Идемпотентна: правило проверяется, только если с последней проверки наступило новое место расписания (час, «09:00»,
 * будний день). Повторный запуск в тот же час ничего не делает. Планировщик вызывает её каждые 15 минут.
 */
final class AlertsRun extends Command
{
    protected $signature = 'alerts:run
        {--rule= : Проверить одно правило по его номеру}
        {--force : Проверить независимо от расписания}';

    protected $description = 'Проверить правила оповещений, которым подошло время, и записать события';

    public function handle(AlertRunner $runner): int
    {
        $rule = $this->option('rule');
        $counts = $runner->runDue(null, is_string($rule) && ctype_digit($rule) ? (int) $rule : null, (bool) $this->option('force'));

        $this->info(sprintf(
            'Проверено правил: %d (сработало: %d, не проверено: %d), пропущено по расписанию: %d, сбоев: %d.',
            $counts['checked'],
            $counts['triggered'],
            $counts['unverified'],
            $counts['skipped'],
            $counts['failed'],
        ));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
