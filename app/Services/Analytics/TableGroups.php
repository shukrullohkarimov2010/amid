<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;

/**
 * Группы таблиц витрины по смыслу и то, чем каждая группа наполнена.
 *
 * Это отдельный шаг «после подключения источника»: сначала таблицы схемы раскладываются по областям бизнеса
 * (`config/semantic-layer.php`, ключ `table_groups`), затем проверяется, какие из них физически есть в витрине, сколько в
 * них строк и до какого числа они доходят. Результат показывается на странице подключения и служит сжатым каталогом
 * для подсказки модели: группа и список доступных таблиц вместо трёх десятков описаний подряд.
 *
 * Правила честности те же, что у остального слоя: таблицы, которой в витрине нет, сказано «нет»; если проверить не
 * удалось (источник не отвечает), сказано «не проверено», а не «нет». Ни названий магазинов, ни сумм здесь не хранится.
 */
final class TableGroups
{
    /** Таблица есть и в ней есть строки. */
    public const PRESENT = 'present';

    /** Таблица есть, но строк в ней нет. */
    public const EMPTY = 'empty';

    /** Таблицы нет в витрине: данные такого рода в неё не выгружаются. */
    public const ABSENT = 'absent';

    /** Проверить не удалось: источник не ответил. Это не «таблицы нет». */
    public const UNKNOWN = 'unknown';

    /** Состояния группы целиком: все таблицы есть / часть таблиц есть. Остальные — как у таблицы. */
    public const FULL = 'full';

    public const PARTIAL = 'partial';

    /** Группа для таблиц схемы, которых нет ни в одной группе конфигурации: так таблица не пропадает из обзора. */
    public const OTHER = 'other';

    private const CACHE_KEY = 'semantic.table_groups';

    private const CACHE_SECONDS = 1800;

    public function __construct(
        private readonly AnalyticsSchema $schema,
        private readonly ClickHouseService $clickHouse,
    ) {}

    /**
     * Группы из конфигурации, сверенные со схемой: неизвестные таблицы отброшены, каждая таблица схемы — ровно в одной группе.
     *
     * @return list<array{id: string, label: string, description: string, tables: list<string>}>
     */
    public function groups(): array
    {
        $known = $this->schema->tables();
        $placed = [];
        $groups = [];

        foreach ((array) config('semantic-layer.table_groups', []) as $id => $group) {
            $tables = [];

            foreach ((array) ($group['tables'] ?? []) as $table) {
                if (in_array($table, $known, true) && ! isset($placed[$table])) {
                    $tables[] = $table;
                    $placed[$table] = true;
                }
            }

            if ($tables !== []) {
                $groups[] = ['id' => (string) $id, 'label' => (string) ($group['label'] ?? $id), 'description' => (string) ($group['description'] ?? ''), 'tables' => $tables];
            }
        }

        $left = array_values(array_filter($known, static fn (string $table): bool => ! isset($placed[$table])));

        if ($left !== []) {
            $groups[] = ['id' => self::OTHER, 'label' => 'Прочее', 'description' => 'Таблицы, которым в конфигурации ещё не назначена область.', 'tables' => $left];
        }

        return $groups;
    }

    /** Идентификатор группы таблицы; неизвестная таблица — `null`. */
    public function groupOf(string $table): ?string
    {
        foreach ($this->groups() as $group) {
            if (in_array($table, $group['tables'], true)) {
                return $group['id'];
            }
        }

        return null;
    }

    /**
     * Проверить витрину: какие таблицы есть, сколько в них строк, до какого числа они доходят.
     *
     * Каждая таблица — один дешёвый запрос `count()`. Если источник перестал отвечать, остальные таблицы помечаются
     * «не проверено» и опрос прекращается: тридцать подряд ожиданий ответа не нужны, а выдумывать «нет» нельзя.
     *
     * @return array{checked_at: string, groups: list<array<string, mixed>>}
     */
    public function snapshot(bool $fresh = false): array
    {
        if (! $fresh && is_array($cached = Cache::get(self::CACHE_KEY))) {
            return $cached;
        }

        $outage = false;
        $groups = [];

        foreach ($this->groups() as $group) {
            $tables = [];

            foreach ($group['tables'] as $table) {
                $probe = $outage ? ['state' => self::UNKNOWN, 'rows' => null, 'last_date' => null] : $this->probe($table);
                $outage = $outage || $probe['state'] === self::UNKNOWN;
                $tables[] = ['name' => $table, 'label' => $this->schema->table($table)['label']] + $probe;
            }

            $present = count(array_filter($tables, static fn (array $t): bool => $t['state'] === self::PRESENT));

            $groups[] = [
                ...$group,
                'state' => $this->groupState($tables),
                'present' => $present,
                'total' => count($tables),
                'tables' => $tables,
            ];
        }

        $snapshot = ['checked_at' => now()->toDateTimeString(), 'groups' => $groups];

        // Результат, в котором есть непроверенное, не запоминается: следующий просмотр должен попробовать ещё раз.
        if (! $outage) {
            Cache::put(self::CACHE_KEY, $snapshot, self::CACHE_SECONDS);
        }

        return $snapshot;
    }

    /** Уже проверенное, если оно в кэше; витрина не трогается. */
    public function cached(): ?array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) ? $cached : null;
    }

    /** Забыть запомненное: после новой загрузки данных обзор должен показать новое. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Сжатый каталог для подсказки модели: только группы, в которых есть доступные таблицы, и показатели по ним.
     * Таблицы, которых в витрине нет, не называются: предлагать то, чего нельзя посчитать, незачем.
     *
     * @param  array{checked_at: string, groups: list<array<string, mixed>>}|null  $snapshot
     * @return list<array{group: string, label: string, tables: list<array{table: string, label: string, measures: list<string>}>}>
     */
    public function catalog(?array $snapshot = null): array
    {
        $snapshot ??= $this->cached() ?? $this->snapshot();
        $catalog = [];

        foreach ($snapshot['groups'] as $group) {
            $tables = [];

            foreach ($group['tables'] as $table) {
                if (! in_array($table['state'], [self::PRESENT, self::UNKNOWN], true)) {
                    continue;
                }

                $measures = array_values(array_map(static fn (array $m): string => (string) $m['label'], $this->schema->measures($table['name'])));
                $tables[] = ['table' => $table['name'], 'label' => $table['label'], 'measures' => $measures];
            }

            if ($tables !== []) {
                $catalog[] = ['group' => $group['id'], 'label' => $group['label'], 'tables' => $tables];
            }
        }

        return $catalog;
    }

    /**
     * @return array{state: string, rows: int|null, last_date: string|null}
     */
    private function probe(string $table): array
    {
        $name = $this->schema->qualifiedName($table);

        try {
            $rows = (int) ($this->clickHouse->readQuery("SELECT count() AS n FROM {$name}")[0]['n'] ?? 0);
        } catch (DataSourceUnavailableException $exception) {
            return $exception->reason() === DataSourceUnavailableException::REASON_SCHEMA_MISSING
                ? ['state' => self::ABSENT, 'rows' => null, 'last_date' => null]
                : ['state' => self::UNKNOWN, 'rows' => null, 'last_date' => null];
        }

        $lastDate = null;
        $dateColumn = $this->schema->dateColumn($table);

        if ($rows > 0 && $dateColumn !== null) {
            try {
                $value = $this->clickHouse->readQuery("SELECT max({$dateColumn}) AS d FROM {$name}")[0]['d'] ?? null;
                $lastDate = is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
            } catch (DataSourceUnavailableException) {
                // Дата необязательна: число строк уже известно, а отсутствие даты не делает таблицу недоступной.
            }
        }

        return ['state' => $rows > 0 ? self::PRESENT : self::EMPTY, 'rows' => $rows, 'last_date' => $lastDate];
    }

    /**
     * @param  list<array<string, mixed>>  $tables
     */
    private function groupState(array $tables): string
    {
        $states = array_column($tables, 'state');

        if (in_array(self::UNKNOWN, $states, true)) {
            return self::UNKNOWN;
        }

        $present = count(array_keys($states, self::PRESENT, true));

        return match (true) {
            $present === count($states) => self::FULL,
            $present > 0 => self::PARTIAL,
            default => self::ABSENT,
        };
    }
}
