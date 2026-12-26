<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\OneCSetting;
use App\Services\Data\ClickHouseService;
use DateTimeImmutable;
use RuntimeException;

/**
 * Загрузка с сохранением истории: окно перечитывается из источника, а всё, что было в витрине раньше окна, переносится
 * в таблицу-тень до подмены. Подмена остаётся атомарной: при любом расхождении прежняя таблица не трогается.
 *
 * @property ClickHouseService $clickHouse
 */
trait KeepsMartHistory
{
    /**
     * Перенести строки раньше $from из действующей таблицы в тень, где уже лежит свежее окно.
     *
     * @return int сколько строк истории сохранено
     *
     * @throws RuntimeException свежее окно пусто, хотя в витрине эти дни есть, или счёт строк не сошёлся
     */
    private function keepHistory(string $table, DateTimeImmutable $from, int $freshRows, string $dateColumn = 'date'): int
    {
        $db = $this->database();
        $day = $from->format('Y-m-d');
        $current = $this->clickHouse->query("SELECT countIf({$dateColumn} < '{$day}') AS history_rows, countIf({$dateColumn} >= '{$day}') AS replaced_rows FROM {$db}.{$table}")[0] ?? [];

        if (! isset($current['history_rows'], $current['replaced_rows'])) {
            throw new RuntimeException("Не удалось прочитать прежние данные «{$table}». Таблица сохранена.");
        }

        if ($freshRows === 0 && (int) $current['replaced_rows'] > 0) {
            throw new RuntimeException("За последние дни источник не вернул ни одной строки «{$table}», хотя в витрине они есть. Прежняя таблица сохранена.");
        }

        $history = (int) $current['history_rows'];

        if ($history > 0) {
            $this->clickHouse->command("INSERT INTO {$db}.{$table}_new SELECT * FROM {$db}.{$table} WHERE {$dateColumn} < '{$day}' SETTINGS max_partitions_per_insert_block = 0");
        }

        $combined = $this->clickHouse->query("SELECT count() AS combined_rows FROM {$db}.{$table}_new")[0] ?? [];
        $this->assertSame("{$table}, строки вместе с прежними", $history + $freshRows, (int) ($combined['combined_rows'] ?? -1));

        return $history;
    }

    /**
     * С какого дня перечитать таблицу, чтобы не осталось пропуска: пустая берётся всем окном из настройки, а после
     * перерыва в загрузках — с последнего загруженного дня.
     */
    private function historyStart(string $table, DateTimeImmutable $from, DateTimeImmutable $to): DateTimeImmutable
    {
        $row = $this->clickHouse->query("SELECT maxOrNull(date) AS latest_date FROM {$this->database()}.{$table}")[0] ?? [];

        if (! array_key_exists('latest_date', $row)) {
            throw new RuntimeException("Не удалось прочитать дату последних данных «{$table}». Таблица сохранена.");
        }

        if ($row['latest_date'] === null) {
            $days = SqlServerRetailLoader::daysForMonths($to, max(1, (int) config('one-c-exchange.sqlserver_retail.window_months', 3)));

            return min($from, $to->modify(sprintf('-%d days', $days - 1)));
        }

        return min($from, new DateTimeImmutable((string) $row['latest_date'], $from->getTimezone()));
    }

    /**
     * Прежние данные витрины загружены из этой же базы: иначе смешались бы две разные компании.
     *
     * @throws RuntimeException база другая или неизвестна
     */
    private function assertSameSource(OneCSetting $settings): void
    {
        $recorded = $this->recordedSource();

        if ($recorded !== self::sourceUrl($settings)) {
            throw new RuntimeException('Не подтверждена исходная база продаж. Смешивать историю разных баз нельзя.');
        }
    }

    private function recordedSource(): ?string
    {
        $row = $this->clickHouse->query("SELECT source_base_url FROM {$this->database()}.etl_runs ORDER BY finished_at DESC LIMIT 1")[0] ?? [];

        return isset($row['source_base_url']) ? (string) $row['source_base_url'] : null;
    }

    private static function sourceUrl(OneCSetting $settings): string
    {
        return sprintf('%s://%s:%d/%s', $settings->sqlDriver(), $settings->mysql_host, $settings->sqlPort(), $settings->mysql_database);
    }
}
