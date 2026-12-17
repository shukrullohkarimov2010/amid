<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Authorization\AccessScope;

/**
 * Происхождение результата инструмента: ключ `provenance` (контракт C4, `tool.provenance/1`).
 *
 * Отвечает на вопросы, которые число само о себе не говорит: за какие дни оно посчитано и полон
 * ли последний из них, ограничен ли результат областью доступа пользователя, что проверено и
 * почему результат пуст. Ключ только добавляется к результату; существующие ключи не меняются,
 * а потребитель обязан игнорировать неизвестные.
 */
final class Provenance
{
    public const SCHEMA = 'tool.provenance/1';

    /**
     * Проверка «последний день загружен не полностью».
     *
     * Статусы: `pass` — период не затронут (полный день либо неполный не входит),
     * `warn` — неполный день входит в период и ответ обязан это назвать.
     * Обработка: `excluded` — неполный день из периода убран, `flagged` — оставлен с пометкой,
     * `none` — проверять нечего.
     *
     * @param  array<string, mixed>  $data  данные результата инструмента (с ключами `period`, `data_*`)
     * @return array{id: string, status: string, handled: string, detail: string}|null null — период неизвестен или проверка к нему не относится
     */
    public static function partialLastDayCheck(array $data): ?array
    {
        $period = $data['period'] ?? null;

        if (! is_array($period) || ! isset($period['end']) || ! array_key_exists('data_complete_through', $data)) {
            return null;
        }

        $partial = array_values(array_filter((array) ($data['data_partial_days'] ?? []), 'is_array'));
        $through = $data['data_complete_through'];

        if ($partial === []) {
            return [
                'id' => 'partial_last_day',
                'status' => 'pass',
                'handled' => 'none',
                'detail' => 'Последний загруженный день полон.',
            ];
        }

        $dates = array_map(static fn (array $day): string => (string) ($day['date'] ?? ''), $partial);
        $inside = array_values(array_filter(
            $dates,
            static fn (string $date): bool => $date >= substr((string) ($period['start'] ?? ''), 0, 10) && $date <= substr((string) $period['end'], 0, 10),
        ));

        $shares = array_map(static fn (array $day): string => sprintf('%s: %d%%', (string) ($day['date'] ?? ''), (int) round(((float) ($day['share'] ?? 0)) * 100)), $partial);

        if ($inside === []) {
            $excluded = (array) ($period['partial_days_excluded'] ?? []);

            return [
                'id' => 'partial_last_day',
                'status' => 'pass',
                'handled' => $excluded !== [] ? 'excluded' : 'none',
                'detail' => sprintf(
                    'Неполно загружено: %s от обычного объёма того же дня недели; в период не входит%s.',
                    implode('; ', $shares),
                    is_string($through) && $through !== '' ? ' (последний полный день — '.$through.')' : '',
                ),
            ];
        }

        // Инструменты рядов (тренд, аномалии) сами исключают недогруженный шаг из сравнения и называют его в `partial_periods`.
        $handled = array_map(static fn (mixed $period): string => substr((string) $period, 0, 10), (array) ($data['partial_periods'] ?? []));

        if (array_diff($inside, $handled) === []) {
            return [
                'id' => 'partial_last_day',
                'status' => 'pass',
                'handled' => 'excluded',
                'detail' => sprintf(
                    'Неполно загружено: %s от обычного объёма того же дня недели; в ряду он помечен неполным и в расчёт нормы и отклонений не входит.',
                    implode('; ', $shares),
                ),
            ];
        }

        return [
            'id' => 'partial_last_day',
            'status' => 'warn',
            'handled' => 'flagged',
            'detail' => sprintf(
                'В период входит неполно загруженный день (%s от обычного объёма того же дня недели). Итог за него занижен, а сравнение с полными днями искажено.',
                implode('; ', $shares),
            ),
        ];
    }

    /**
     * Область доступа пользователя на момент построения результата: категории и магазины (контракт C2).
     *
     * @return array{limited: bool, categories_count: int, stores_count: int|null, note: string|null}
     */
    public static function scope(): array
    {
        $access = AccessScope::active();
        $categories = $access->categories;
        $stores = $access->stores;

        $parts = [];

        if ($categories !== null) {
            $parts[] = sprintf('категориям (%d)', count($categories));
        }

        if ($stores !== null) {
            $parts[] = sprintf('магазинам (%d)', count($stores));
        }

        return [
            'limited' => $access->isRestricted(),
            'categories_count' => $categories === null ? 0 : count($categories),
            'stores_count' => $stores === null ? null : count($stores),
            'note' => $parts === [] ? null : sprintf(
                'Результат посчитан только по доступным пользователю %s. Итог по всей сети ему не показывается: '
                    .'назвать это число итогом сети, а долю от него — долей в выручке сети нельзя.',
                implode(' и ', $parts),
            ),
        ];
    }

    /**
     * Стабильный отпечаток области: входит в ключ любого кэша, зависящего от прав.
     */
    public static function scopeHash(): string
    {
        return AccessScope::active()->hash;
    }

    /**
     * Почему результат пуст, если это видно по самому результату; иначе `none`.
     *
     * @param  array<string, mixed>  $data
     */
    public static function emptyReason(array $data): EmptyReason
    {
        if (($data['no_data_for_period'] ?? false) === true) {
            return EmptyReason::NoRowsInPeriod;
        }

        if (($data['not_found'] ?? []) !== [] && is_array($data['not_found'] ?? null)) {
            return EmptyReason::EntityNotFound;
        }

        return EmptyReason::None;
    }

    /**
     * Блок provenance для результата инструмента.
     *
     * @param  array<string, mixed>  $data  содержимое `data` результата
     * @return array<string, mixed>
     */
    public static function build(string $tool, array $data): array
    {
        $period = is_array($data['period'] ?? null) ? $data['period'] : null;
        $through = $data['data_complete_through'] ?? null;
        $check = self::partialLastDayCheck($data);

        return [
            'schema' => self::SCHEMA,
            'tool' => $tool,
            'table' => is_string($data['table'] ?? null) ? $data['table'] : null,
            'period' => $period === null ? null : [
                'start' => $period['start'] ?? null,
                'end' => $period['end'] ?? null,
                'days' => $period['days'] ?? null,
                'complete_through' => is_string($through) ? $through : null,
                'is_partial' => ($check['status'] ?? 'pass') === 'warn',
                'partial_days_excluded' => array_values((array) ($period['partial_days_excluded'] ?? [])),
                'tz' => (string) config('semantic-layer.company.timezone', 'UTC'),
            ],
            'scope' => self::scope(),
            'scope_hash' => self::scopeHash(),
            'checks' => [...($check === null ? [] : [$check]), ...self::dataChecks($data)],
            // C7: проверки, не пройденные так, что вывод нельзя подавать как факт; пусто — вывод остаётся фактом.
            'conclusion_blocked_by' => DataChecks::blocking(array_values(array_filter((array) ($data['data_checks'] ?? []), 'is_array'))),
            'metrics' => self::metrics($data),
            'empty_reason' => self::emptyReason($data)->value,
        ];
    }

    /**
     * Проверки данных реестра слоя, проведённые инструментом (`data_checks` в данных результата), в виде записей provenance.
     *
     * Цифры проверки (`facts`) остаются в данных результата: в provenance — статус, обработка, пояснение и то, что проверка затрагивает.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{id: string, status: string, handled: string, detail: string, affects: list<string>, severity: string}>
     */
    private static function dataChecks(array $data): array
    {
        $checks = [];

        foreach ((array) ($data['data_checks'] ?? []) as $check) {
            if (! is_array($check) || ! isset($check['id'], $check['status'])) {
                continue;
            }

            $checks[] = [
                'id' => (string) $check['id'],
                'status' => (string) $check['status'],
                'handled' => (string) ($check['handled'] ?? 'none'),
                'detail' => (string) ($check['detail'] ?? ''),
                'affects' => array_values(array_map('strval', (array) ($check['affects'] ?? []))),
                'severity' => (string) ($check['severity'] ?? 'warns'),
            ];
        }

        return $checks;
    }

    /**
     * Показатели результата и то, можно ли складывать их строки (DATA-016).
     *
     * `additive` — складываются ли строки В ЭТОМ разрезе (результат `dimensions`): число чеков по магазинам
     * складывается, по категориям — нет (чек с товарами трёх категорий входит в каждую). `additive_along` — то же по
     * видам разреза вообще. Потребитель, которому нужен итог неаддитивного показателя, берёт его из `totals`
     * результата (посчитан запросом без разрезов) или пишет «итог не определён», но строки не складывает.
     *
     * Только для результатов, где известны таблица и показатели схемы; остальным — пустой список.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{id: string, status: string, additive: bool, additive_along: array<string, bool>, caveats: list<string>, caveat_texts: array<string, array<string, string>>}>
     */
    public static function metrics(array $data): array
    {
        $table = $data['table'] ?? null;
        $described = $data['measures'] ?? null;

        if (! is_string($table) || ! is_array($described)) {
            return [];
        }

        $schema = new AnalyticsSchema;

        if (! $schema->hasTable($table)) {
            return [];
        }

        $layer = new SemanticLayer($schema);
        $dimensions = array_values(array_filter((array) ($data['dimensions'] ?? []), 'is_string'));
        $metrics = [];

        foreach ($described as $key => $value) {
            $id = is_string($key) ? $key : (is_string($value) ? $value : null);

            if ($id === null || ! $schema->hasMeasure($table, $id)) {
                continue;
            }

            $metrics[] = [
                'id' => $id,
                'status' => $layer->measureStatus($table, $id),
                'additive' => $layer->isAdditive($table, $id, $dimensions),
                'additive_along' => $layer->additivity($table, $id),
                'caveats' => $layer->measureCaveats($table, $id),
                // Готовые фразы оговорок на ru/tg/en из реестра проверок: текст ответа берёт их дословно.
                'caveat_texts' => self::caveatTexts($layer, $layer->measureCaveats($table, $id)),
            ];
        }

        return $metrics;
    }

    /**
     * Фразы оговорок по языкам: идентификатор оговорки => язык => фраза.
     *
     * @param  list<string>  $caveats
     * @return array<string, array<string, string>>
     */
    private static function caveatTexts(SemanticLayer $layer, array $caveats): array
    {
        $texts = [];

        foreach ($caveats as $id) {
            foreach (['ru', 'tg', 'en'] as $language) {
                $text = $layer->caveatText($id, $language);

                if ($text !== '') {
                    $texts[$id][$language] = $text;
                }
            }
        }

        return $texts;
    }
}
