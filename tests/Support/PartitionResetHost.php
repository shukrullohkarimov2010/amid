<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Commands\Concerns\ResetsSalesPartitions;
use App\Services\Data\ClickHouseService;

/**
 * Хозяин трейта ResetsSalesPartitions для юнит-теста.
 *
 * Трейт написан для консольных команд и рассчитывает на их свойство
 * `$clickHouse` и метод `info()`. Обе команды-выгрузчики (из 1С и из MySQL)
 * тянут за собой HTTP/PDO-зависимости, которых для проверки самого правила
 * сброса партиций не нужно, — этот класс даёт трейту минимальное окружение,
 * которое ему на самом деле требуется, и ничего лишнего.
 */
final class PartitionResetHost
{
    /** @var list<string> сообщения, переданные в info() — для проверки в тесте */
    public array $infoMessages = [];

    public function __construct(public readonly ClickHouseService $clickHouse) {}

    public function reset(\DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $this->dropSalesPartitions($from, $to);
    }

    /**
     * Сигнатура упрощена относительно Illuminate\Console\Command::info():
     * трейту нужен только текст сообщения.
     */
    public function info(string $message): void
    {
        $this->infoMessages[] = $message;
    }

    use ResetsSalesPartitions;
}
