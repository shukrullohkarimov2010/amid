<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Alerts\ReportRunner;
use Illuminate\Console\Command;

/**
 * Отчёты по расписанию, которым подошло время.
 *
 * Идемпотентна: отчёт строится, только если наступило новое место расписания после последнего выполнения. Отчёт,
 * который не удалось построить (источник недоступен), пробуется заново не чаще раза в час и не больше трёх раз за одно место
 * расписания. Планировщик вызывает её каждые пять минут: отчёт приходит почти в заданное время, а не в начале следующего часа.
 */
final class ReportsRun extends Command
{
    protected $signature = 'reports:run
        {--report= : Выполнить один отчёт по его номеру}
        {--force : Выполнить независимо от расписания}';

    protected $description = 'Построить и разослать отчёты по расписанию, которым подошло время';

    public function handle(ReportRunner $runner): int
    {
        $report = $this->option('report');
        $counts = $runner->runDue(null, is_string($report) && ctype_digit($report) ? (int) $report : null, (bool) $this->option('force'));

        $this->info(sprintf('Выполнено отчётов: %d, пропущено по расписанию: %d, сбоев: %d.', $counts['ran'], $counts['skipped'], $counts['failed']));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
