<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Concerns;

use App\Services\Data\ClickHouseService;
use Tests\Support\PartitionResetHost;
use Tests\TestCase;

/**
 * Сброс партиций продаж — общее правило обеих выгрузок (из 1С и из MySQL).
 *
 * Регрессия, которую проверяет этот тест, уже случалась дважды на живых
 * прогонах: DROP PARTITION IF EXISTS в ClickHouse 26.8 молча ничего
 * не делает, и без проверки «осталось ли что-то после сброса» повторный
 * прогон выгрузки удваивал выручку — 154 099 строк июля стали 308 198,
 * потом 462 297. См. App\Console\Commands\Concerns\ResetsSalesPartitions.
 */
final class ResetsSalesPartitionsTest extends TestCase
{
    private function database(): string
    {
        return (string) config('services.clickhouse.database', 'analytics');
    }

    /**
     * Сброс трёхдневного периода обязан отправить ровно одну команду
     * DROP PARTITION на каждый день — не на месяц и не на весь период разом.
     * Партиция таблицы sales — день (toYYYYMMDD(date)), и более широкая
     * команда либо ничего не удалит, либо удалит не то.
     */
    public function test_it_drops_one_partition_per_day_in_the_range(): void
    {
        $database = $this->database();
        $dropped = [];

        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('command')->willReturnCallback(
            function (string $sql) use (&$dropped): array {
                if (str_contains($sql, 'DROP PARTITION')) {
                    $dropped[] = $sql;

                    return [];
                }

                // Проверка остатка — «ничего не осталось».
                return [['n' => 0]];
            }
        );

        $host = new PartitionResetHost($clickHouse);
        $host->reset(new \DateTimeImmutable('2099-03-10'), new \DateTimeImmutable('2099-03-12'));

        $this->assertSame(
            [
                sprintf('ALTER TABLE %s.sales DROP PARTITION 20990310', $database),
                sprintf('ALTER TABLE %s.sales DROP PARTITION 20990311', $database),
                sprintf('ALTER TABLE %s.sales DROP PARTITION 20990312', $database),
            ],
            $dropped,
            'сброс обязан пройтись по каждому дню периода ровно одной командой на день',
        );
    }

    /**
     * Один день — одна команда, а не диапазон «от и до».
     */
    public function test_a_single_day_range_drops_exactly_one_partition(): void
    {
        $dropped = [];

        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('command')->willReturnCallback(
            function (string $sql) use (&$dropped): array {
                if (str_contains($sql, 'DROP PARTITION')) {
                    $dropped[] = $sql;

                    return [];
                }

                return [['n' => 0]];
            }
        );

        $host = new PartitionResetHost($clickHouse);
        $day = new \DateTimeImmutable('2099-05-01');
        $host->reset($day, $day);

        $this->assertCount(1, $dropped);
        $this->assertStringContainsString('20990501', $dropped[0]);
    }

    /**
     * Успешный сброс сообщает о числе перезаливаемых дней — это то,
     * на что смотрит человек, запустивший выгрузку вручную.
     */
    public function test_a_successful_reset_reports_the_number_of_days(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('command')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'DROP PARTITION') ? [] : [['n' => 0]],
        );

        $host = new PartitionResetHost($clickHouse);
        $host->reset(new \DateTimeImmutable('2099-01-01'), new \DateTimeImmutable('2099-01-04'));

        $this->assertNotEmpty($host->infoMessages);
        $this->assertStringContainsString('4', implode(' ', $host->infoMessages));
    }

    /**
     * Это и есть регрессия, из-за которой правило появилось: если после
     * DROP PARTITION в периоде остались строки — команда ClickHouse
     * либо ничего не сделала (DROP PARTITION IF EXISTS на версии 26.8
     * молчит), либо партиция не совпала с тем, что реально хранится.
     * Заливать поверх в этом случае нельзя: получится то самое удвоение,
     * которое уже наблюдалось вживую. Отказ обязан остановить команду
     * ДО вставки новых строк.
     */
    public function test_it_refuses_to_proceed_when_rows_remain_after_the_drop(): void
    {
        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('command')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'DROP PARTITION') ? [] : [['n' => 42]],
        );

        $host = new PartitionResetHost($clickHouse);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/осталось 42 строк/u');

        $host->reset(new \DateTimeImmutable('2099-02-01'), new \DateTimeImmutable('2099-02-02'));
    }

    /**
     * Проверка остатка обязана смотреть именно на границы запрошенного
     * периода — иначе строка, случайно оставшаяся за его пределами,
     * либо ложно провалит проверку, либо настоящая утечка данных
     * внутри периода останется незамеченной.
     */
    public function test_the_leftover_check_queries_the_exact_requested_range(): void
    {
        $database = $this->database();
        $leftoverQuery = null;

        $clickHouse = $this->createMock(ClickHouseService::class);
        $clickHouse->method('command')->willReturnCallback(
            function (string $sql) use (&$leftoverQuery): array {
                if (str_contains($sql, 'DROP PARTITION')) {
                    return [];
                }

                $leftoverQuery = $sql;

                return [['n' => 0]];
            }
        );

        $host = new PartitionResetHost($clickHouse);
        $host->reset(new \DateTimeImmutable('2099-07-05'), new \DateTimeImmutable('2099-07-09'));

        $this->assertSame(
            sprintf(
                "SELECT count() AS n FROM %s.sales WHERE date BETWEEN '2099-07-05' AND '2099-07-09'",
                $database,
            ),
            $leftoverQuery,
        );
    }
}
