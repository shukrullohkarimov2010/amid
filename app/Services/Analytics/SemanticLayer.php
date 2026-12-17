<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Семантический слой: читатель `config/semantic-layer.php`.
 *
 * Слой надстраивается над `AnalyticsSchema` и отвечает на вопросы, которые схема
 * сама не решает:
 *
 *  - какого показателя в данных нет вообще (чистая прибыль, расходы, скидки,
 *    план/факт, продавцы и покупатели как разрезы) и что отвечать вместо
 *    подмены близким — `absentMeasureIn()`;
 *  - с какой оговоркой можно отдать показатель, который есть, — статус
 *    `defined` или `partial` и список оговорок;
 *  - складывается ли показатель вдоль разреза — `isAdditive()`. Единственный
 *    источник ответа для итогов, виджетов и инструментов (DATA-016);
 *  - часовой пояс и неделя компании, пороги аналитики.
 *
 * Здесь нет ни одного названия магазина, категории, поставщика или суммы:
 * всё, что принадлежит компании, живёт в конфигурации.
 */
final class SemanticLayer
{
    public const STATUS_DEFINED = 'defined';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_ABSENT = 'absent';

    /**
     * Виды разрезов, по которым считается аддитивность.
     *
     * `other` — любой разрез, не отнесённый конфигурацией ни к одному виду
     * (поставщик, операция, документ и т. п.).
     *
     * @var list<string>
     */
    public const DIMENSION_KINDS = ['time', 'store', 'category', 'product', 'other'];

    /**
     * Виды, по которым считается итог, когда разрез неизвестен: «время»
     * сюда не входит — остатки на дату по датам не складывают, но итог по
     * строкам-датам задаёт тот, кто знает, что строки — даты.
     *
     * @var list<string>
     */
    private const CATEGORICAL_KINDS = ['store', 'category', 'product', 'other'];

    /**
     * Выведенная аддитивность по паре «таблица — показатель».
     *
     * @var array<string, array<string, bool>>
     */
    private array $derived = [];

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Какой отсутствующий в данных показатель или разрез назван в вопросе.
     *
     * Возвращает описание первого найденного либо null. Показатель из этого
     * списка нельзя заменять близким без слов: ответ строится по `answer_policy`.
     *
     * @return array{id: string, label: string, kind: string, status: string, answer_policy: string, nearest: list<string>, matched: string, language: string, also: list<string>}|null
     */
    public static function absentMeasureIn(string $question): ?array
    {
        $normalized = self::normalize($question);

        if ($normalized === '') {
            return null;
        }

        $found = [];

        foreach (self::absentConfig() as $id => $definition) {
            $hit = self::matchAbsent($normalized, $definition);

            if ($hit === null) {
                continue;
            }

            $found[] = [
                'id' => (string) $id,
                'label' => (string) ($definition['label'] ?? $id),
                'kind' => (string) ($definition['kind'] ?? 'measure'),
                'status' => self::STATUS_ABSENT,
                'answer_policy' => (string) ($definition['answer_policy'] ?? ''),
                'nearest' => array_values(array_map('strval', (array) ($definition['nearest'] ?? []))),
                'matched' => $hit['text'],
                'language' => $hit['language'],
            ];
        }

        if ($found === []) {
            return null;
        }

        $first = $found[0];
        $first['also'] = array_values(array_map(
            static fn (array $other): string => $other['id'],
            array_slice($found, 1),
        ));

        return $first;
    }

    /**
     * Все отсутствующие в данных показатели и разрезы: id → описание без правил распознавания.
     *
     * @return array<string, array{id: string, label: string, kind: string, status: string, answer_policy: string, nearest: list<string>}>
     */
    public function absentMeasures(): array
    {
        $result = [];

        foreach (self::absentConfig() as $id => $definition) {
            $result[(string) $id] = [
                'id' => (string) $id,
                'label' => (string) ($definition['label'] ?? $id),
                'kind' => (string) ($definition['kind'] ?? 'measure'),
                'status' => self::STATUS_ABSENT,
                'answer_policy' => (string) ($definition['answer_policy'] ?? ''),
                'nearest' => array_values(array_map('strval', (array) ($definition['nearest'] ?? []))),
            ];
        }

        return $result;
    }

    /**
     * Статус показателя: `defined`, `partial` (с оговоркой) или `absent`.
     *
     * Неизвестный схеме показатель, названный в списке отсутствующих, — `absent`.
     */
    public function measureStatus(string $table, string $measure): string
    {
        if (! $this->schema->hasTable($table) || ! $this->schema->hasMeasure($table, $measure)) {
            return self::STATUS_ABSENT;
        }

        $status = (string) ($this->measureOverride($table, $measure)['status'] ?? self::STATUS_DEFINED);

        return in_array($status, [self::STATUS_DEFINED, self::STATUS_PARTIAL, self::STATUS_ABSENT], true)
            ? $status
            : self::STATUS_DEFINED;
    }

    /**
     * Оговорки, которые ответ обязан назвать вместе с числом (идентификаторы реестра проверок).
     *
     * @return list<string>
     */
    public function measureCaveats(string $table, string $measure): array
    {
        return array_values(array_map('strval', (array) ($this->measureOverride($table, $measure)['caveats'] ?? [])));
    }

    /**
     * Аддитивность показателя вдоль каждого вида разреза.
     *
     * @return array{time: bool, store: bool, category: bool, product: bool, other: bool}
     */
    public function additivity(string $table, string $measure): array
    {
        $key = $table.'.'.$measure;

        if (! isset($this->derived[$key])) {
            $expression = $this->schema->measureExpression($table, $measure);
            $derived = $this->derive($table, $expression);

            foreach ((array) ($this->measureOverride($table, $measure)['additive'] ?? []) as $kind => $value) {
                if (in_array($kind, self::DIMENSION_KINDS, true)) {
                    $derived[$kind] = (bool) $value;
                }
            }

            $this->derived[$key] = $derived;
        }

        /** @var array{time: bool, store: bool, category: bool, product: bool, other: bool} */
        return $this->derived[$key];
    }

    /**
     * Можно ли складывать значения показателя по строкам разреза.
     *
     * @param  list<string>|null  $dimensions  колонки разреза (warehouse, category, date…);
     *                                         null — разрез неизвестен: проверяется сложение по магазинам,
     *                                         категориям, товарам и прочим разрезам, кроме времени
     */
    public function isAdditive(string $table, string $measure, ?array $dimensions = null): bool
    {
        if (! $this->schema->hasTable($table) || ! $this->schema->hasMeasure($table, $measure)) {
            return false;
        }

        $additivity = $this->additivity($table, $measure);
        $kinds = $dimensions === null
            ? self::CATEGORICAL_KINDS
            : array_values(array_unique(array_map(fn (string $column): string => self::dimensionKind($column), $dimensions)));

        foreach ($kinds as $kind) {
            if (! ($additivity[$kind] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Аддитивность показателя по его имени, когда таблица неизвестна (виджеты, итоги).
     *
     * Показатель с этим именем может быть описан в нескольких таблицах; итог
     * допустим, только если он допустим в каждой. Null — схема такого показателя
     * не знает, решать по имени.
     *
     * @param  list<string>|null  $dimensions
     */
    public function isAdditiveByName(string $measure, ?array $dimensions = null): ?bool
    {
        $verdict = null;

        foreach ($this->schema->tables() as $table) {
            if (! $this->schema->hasMeasure($table, $measure)) {
                continue;
            }

            $verdict = ($verdict ?? true) && $this->isAdditive($table, $measure, $dimensions);
        }

        return $verdict;
    }

    /**
     * Вид разреза по имени колонки: time, store, category, product или other.
     */
    public static function dimensionKind(string $column): string
    {
        $column = strtolower($column);

        foreach ((array) config('semantic-layer.dimension_kinds', []) as $kind => $columns) {
            if (in_array($column, array_map('strtolower', (array) $columns), true)) {
                return (string) $kind;
            }
        }

        return 'other';
    }

    public function companyTimezone(): string
    {
        $timezone = (string) config('semantic-layer.company.timezone', 'UTC');

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : 'UTC';
    }

    /**
     * Первый день недели компании: 1 — понедельник … 7 — воскресенье.
     */
    public function weekStartsOn(): int
    {
        $day = (int) config('semantic-layer.company.week_starts_on', 1);

        return $day >= 1 && $day <= 7 ? $day : 1;
    }

    public function threshold(string $key, mixed $default = null): mixed
    {
        return config('semantic-layer.thresholds.'.$key, $default);
    }

    /**
     * Запись проверки данных из реестра (`checks`); пусто — такой проверки нет.
     *
     * @return array<string, mixed>
     */
    public function check(string $id): array
    {
        $definition = config('semantic-layer.checks.'.$id);

        return is_array($definition) ? $definition : [];
    }

    /**
     * Значение настройки проверки (порог, список) из реестра; по умолчанию — переданное.
     */
    public function checkSetting(string $id, string $key, mixed $default = null): mixed
    {
        return $this->check($id)[$key] ?? $default;
    }

    /**
     * Проверка снимает со статуса факта вывод, когда не пройдена (C7), или только требует оговорки.
     */
    public function checkBlocksConclusion(string $id): bool
    {
        return ($this->check($id)['severity'] ?? 'warns') === 'blocks_conclusion';
    }

    /**
     * Проверки реестра, относящиеся к таблице.
     *
     * @return list<string>
     */
    public function checksFor(string $table): array
    {
        $ids = [];

        foreach ((array) config('semantic-layer.checks', []) as $id => $definition) {
            $applies = (array) ($definition['applies'] ?? []);

            if (in_array($table, $applies, true) || in_array('*', $applies, true)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * Готовая фраза оговорки проверки на языке (`ru`, `tg`, `en`); без перевода — русская; пусто — фразы нет.
     */
    public function caveatText(string $id, string $language = 'ru'): string
    {
        $texts = (array) ($this->check($id)['caveat'] ?? []);

        return (string) ($texts[$language] ?? $texts['ru'] ?? '');
    }

    /**
     * Нормализация вопроса для сопоставления: нижний регистр, «ё» → «е», всё, что не буква и не цифра, — пробел.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace('ё', 'е', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim($text);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function absentConfig(): array
    {
        return (array) config('semantic-layer.absent', []);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array{text: string, language: string}|null
     */
    private static function matchAbsent(string $normalized, array $definition): ?array
    {
        foreach ((array) ($definition['exclude'] ?? []) as $excluded) {
            if (preg_match('~(?<![\p{L}\p{N}])'.preg_quote(self::normalize((string) $excluded), '~').'~iu', $normalized) === 1) {
                return null;
            }
        }

        foreach ((array) ($definition['match'] ?? []) as $language => $patterns) {
            foreach ((array) $patterns as $pattern) {
                if (preg_match('~(?<![\p{L}\p{N}])(?:'.$pattern.')~iu', $normalized, $matches) === 1) {
                    return ['text' => trim((string) $matches[0]), 'language' => (string) $language];
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function measureOverride(string $table, string $measure): array
    {
        $map = (array) config('semantic-layer.measures', []);

        return (array) ($map[$table.'.'.$measure] ?? []);
    }

    /**
     * Аддитивность по выражению показателя.
     *
     * @return array{time: bool, store: bool, category: bool, product: bool, other: bool}
     */
    private function derive(string $table, string $expression): array
    {
        $none = ['time' => false, 'store' => false, 'category' => false, 'product' => false, 'other' => false];

        if (str_contains($expression, '/')
            || preg_match('/\b(?:avg|min|max|any|anyLast|median|quantile\w*|argMin|argMax|stddev\w*|var\w*)(?:If)?\s*\(/i', $expression) === 1) {
            return $none;
        }

        $result = ['time' => true, 'store' => true, 'category' => true, 'product' => true, 'other' => true];

        if (preg_match_all('/\buniq\w*\s*\(\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)/i', $expression, $distinct) > 0) {
            $keys = (array) config('semantic-layer.distinct_keys', []);

            foreach ($distinct[1] as $column) {
                $along = array_map('strval', (array) ($keys[$column] ?? []));

                foreach (self::DIMENSION_KINDS as $kind) {
                    $result[$kind] = $result[$kind] && in_array($kind, $along, true);
                }
            }
        } elseif (preg_match('/\b(?:sum|count)\w*\s*\(/i', $expression) !== 1) {
            return $none;
        }

        if (in_array($table, (array) config('semantic-layer.snapshot_tables', []), true)) {
            $result['time'] = false;
        }

        return $result;
    }
}
