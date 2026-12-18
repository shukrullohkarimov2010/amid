<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Analytics\TableGroups;
use Illuminate\Console\Command;

/**
 * Разложить таблицы витрины по смыслу и показать, чем каждая группа наполнена.
 *
 * Шаг после подключения источника и после загрузки данных: какие области бизнеса в витрине есть целиком, какие
 * частично, каких нет вовсе. Только читает витрину; результат запоминается на полчаса и виден на странице подключения.
 */
final class SemanticGroups extends Command
{
    protected $signature = 'semantic:groups {--json : Вывести результат в формате JSON}';

    protected $description = 'Показать группы таблиц витрины по смыслу и их наполнение';

    private const STATE_LABELS = [
        TableGroups::FULL => 'целиком',
        TableGroups::PARTIAL => 'частично',
        TableGroups::ABSENT => 'нет данных',
        TableGroups::UNKNOWN => 'не проверено',
    ];

    public function handle(TableGroups $groups): int
    {
        $snapshot = $groups->snapshot(fresh: true);

        if ($this->option('json')) {
            $this->line((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $this->unchecked($snapshot) ? self::FAILURE : self::SUCCESS;
        }

        foreach ($snapshot['groups'] as $group) {
            $this->line(sprintf('<options=bold>%s</> — %s (%d из %d таблиц)', $group['label'], self::STATE_LABELS[$group['state']] ?? $group['state'], $group['present'], $group['total']));

            foreach ($group['tables'] as $table) {
                $this->line(sprintf(
                    '  %-26s %-14s %s',
                    $table['name'],
                    self::STATE_LABELS[$table['state']] ?? ($table['state'] === TableGroups::PRESENT ? 'есть' : 'пусто'),
                    $table['rows'] === null ? '' : number_format($table['rows'], 0, ',', ' ').' строк'.($table['last_date'] ? ', до '.$table['last_date'] : ''),
                ));
            }
        }

        if ($this->unchecked($snapshot)) {
            $this->warn('Часть таблиц проверить не удалось: источник не ответил. Это не значит, что их нет.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{checked_at: string, groups: list<array<string, mixed>>}  $snapshot
     */
    private function unchecked(array $snapshot): bool
    {
        foreach ($snapshot['groups'] as $group) {
            if ($group['state'] === TableGroups::UNKNOWN) {
                return true;
            }
        }

        return false;
    }
}
