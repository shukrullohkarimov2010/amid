<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Monitoring\ProductionReadiness;
use Illuminate\Console\Command;

/**
 * Проверка настроек перед выпуском в работу: php artisan app:readiness-check
 *
 * Код возврата 1, если есть хотя бы один провал, — команда годится для шага развёртывания.
 * Значения секретов не печатаются.
 */
final class ReadinessCheck extends Command
{
    protected $signature = 'app:readiness-check {--strict : считать предупреждения провалом}';

    protected $description = 'Проверить, что окружение готово к рабочему запуску (отладка, HTTPS, учётная запись БД, драйверы)';

    public function handle(ProductionReadiness $readiness): int
    {
        $summary = $readiness->summary();

        foreach ($summary['checks'] as $check) {
            $mark = match ($check['status']) {
                'ok' => '<fg=green>OK  </>',
                'warning' => '<fg=yellow>WARN</>',
                default => '<fg=red>FAIL</>',
            };

            $this->line(sprintf('%s %-28s %s', $mark, $check['id'], $check['message']));
        }

        $this->newLine();
        $this->line(sprintf('Провалов: %d, предупреждений: %d.', $summary['failed'], $summary['warnings']));

        if ($summary['failed'] > 0 || ($this->option('strict') && $summary['warnings'] > 0)) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
