<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\Analytics\PivotSpec;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use App\Support\Measures;
use Illuminate\Support\Carbon;

/**
 * Спецификация виджета: что посчитать, а не что получилось.
 *
 * В версии дашборда, в правиле оповещения и в отчёте по расписанию хранится одна и та же форма:
 * имя инструмента, его аргументы (показатель, разрез, отбор, период), заголовок и тип диаграммы.
 * Числа не хранятся — их каждый раз считает тот же инструмент, что отвечает в чате, под правами
 * того, кто смотрит (дашборд) или кому принадлежит правило (оповещение, отчёт).
 *
 * Период хранится в относительном виде («последние 7 дней», «прошлый месяц»): сохранённый виджет
 * всегда показывает свежее окно. Фиксированные даты разрешены, но помечаются как фиксированные.
 *
 * Здесь же проверка: спецификация, которую инструмент не примет, не сохраняется. Проверка идёт
 * по схеме витрины (AnalyticsSchema), к ClickHouse не обращается.
 */
final class WidgetSpec
{
    /** Единственный инструмент, который дашборд умеет повторять: сводный запрос по витрине. */
    public const TOOL = 'run_pivot_query';

    /** Сколько виджетов в одной версии дашборда. */
    public const MAX_WIDGETS = 24;

    /** Сколько строк виджета показывается: дашборд — обзор, а не выгрузка. */
    public const MAX_LIMIT = 200;

    /** Строк в рейтинге по умолчанию, когда задан разрез. */
    public const DEFAULT_LIMIT = 10;

    public const CHART_AUTO = 'auto';

    /**
     * Тип диаграммы → как он просится у сборщика виджетов (тем же языком, что вопрос в чате).
     *
     * @var array<string, string|null>
     */
    public const CHART_TYPES = [
        'auto' => null,
        'bar' => 'столбчатая диаграмма',
        'hbar' => 'горизонтальные столбцы',
        'line' => 'линейный график',
        'pie' => 'круговая диаграмма',
        'doughnut' => 'кольцевая диаграмма',
        'kpi' => null,
        'table' => null,
    ];

    /**
     * Подписи типов диаграммы для формы.
     *
     * @var array<string, string>
     */
    public const CHART_LABELS = [
        'auto' => 'Подобрать автоматически',
        'bar' => 'Столбцы',
        'hbar' => 'Горизонтальные столбцы',
        'line' => 'Линия',
        'pie' => 'Круговая',
        'doughnut' => 'Кольцевая',
        'kpi' => 'Число',
        'table' => 'Таблица',
    ];

    /**
     * Именованные периоды и их названия по-русски. Порядок — для выпадающего списка.
     *
     * @var array<string, string>
     */
    public const PERIOD_LABELS = [
        'today' => 'сегодня',
        'yesterday' => 'вчера',
        'last_7_days' => 'последние 7 дней',
        'last_30_days' => 'последние 30 дней',
        'last_90_days' => 'последние 90 дней',
        'this_week' => 'эта неделя',
        'last_week' => 'прошлая неделя',
        'this_month' => 'этот месяц',
        'last_month' => 'прошлый месяц',
        'this_quarter' => 'этот квартал',
        'last_quarter' => 'прошлый квартал',
        'this_year' => 'этот год',
        'last_year' => 'прошлый год',
        'last_12_months' => 'последние 12 месяцев',
        'all_time' => 'всё время',
    ];

    /** Период по умолчанию, когда его не назвали. */
    public const DEFAULT_PERIOD = 'last_30_days';

    /** Параметры инструмента, которые дашборд умеет повторять. Всё остальное — отказ, а не молчаливое отбрасывание. */
    private const ALLOWED_ARGUMENTS = [
        'table', 'measures', 'dimensions', 'filters', 'period', 'period_start', 'period_end',
        'order_by', 'order_direction', 'limit', 'share_of_whole',
    ];

    /**
     * Пометки плана из чата, которые меняют только вид ответа, а не числа: период по умолчанию, перечень строкой, форма итога.
     *
     * Кадр диалога хранит план целиком, вместе с этими пометками. Дашборд повторяет запрос по существу, поэтому пометки
     * отбрасываются явно — по списку, а не «всё лишнее»: параметр, который меняет выборку (порог, ранг, смещение страницы,
     * отбор по справочнику), в списке не стоит, и такой запрос по-прежнему отклоняется.
     *
     * @var list<string>
     */
    public const PRESENTATION_FLAGS = ['assumed_period', 'list_measures', 'list_page', 'ratio_in_order', 'summary_measures'];

    private const MAX_FILTERS = 10;

    private const MAX_FILTER_VALUES = 100;

    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Аргументы плана из чата без пометок вида ответа.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function withoutPresentationFlags(array $arguments): array
    {
        return array_diff_key($arguments, array_flip(self::PRESENTATION_FLAGS));
    }

    /**
     * Привести спецификацию к нормальному виду.
     *
     * @param  array<string, mixed>  $input  {title?, tool?, arguments, chart_type?}
     * @return array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}
     *
     * @throws \InvalidArgumentException текст ошибки — по-русски, его можно показать пользователю
     */
    public function normalize(array $input): array
    {
        $tool = $input['tool'] ?? self::TOOL;

        if ($tool !== self::TOOL) {
            throw new \InvalidArgumentException('Этот инструмент нельзя сохранить в дашборд: поддерживаются только сводные запросы по витрине.');
        }

        $arguments = $input['arguments'] ?? null;

        if (! is_array($arguments)) {
            throw new \InvalidArgumentException('У виджета не указан запрос.');
        }

        $unsupported = array_values(array_diff(array_keys($arguments), self::ALLOWED_ARGUMENTS));

        if ($unsupported !== []) {
            throw new \InvalidArgumentException(
                'Этот запрос нельзя сохранить в дашборд: он использует параметры ('.implode(', ', array_map('strval', $unsupported)).'), '
                .'которые дашборд не умеет повторять. Сохранить его неточно значило бы показывать другие числа, чем в чате.',
            );
        }

        $normalized = $this->normalizeArguments($arguments);
        $chartType = $input['chart_type'] ?? self::CHART_AUTO;

        if (! is_string($chartType) || ! array_key_exists($chartType, self::CHART_TYPES)) {
            throw new \InvalidArgumentException('Неизвестный тип диаграммы.');
        }

        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';

        if (mb_strlen($title) > 160) {
            throw new \InvalidArgumentException('Заголовок виджета слишком длинный: не больше 160 знаков.');
        }

        return [
            'title' => $title !== '' ? $title : $this->defaultTitle($normalized),
            'tool' => self::TOOL,
            'arguments' => $normalized,
            'chart_type' => $chartType,
        ];
    }

    /**
     * Нормализовать список виджетов версии.
     *
     * @param  array<int, mixed>  $widgets
     * @return list<array{title: string, tool: string, arguments: array<string, mixed>, chart_type: string}>
     */
    public function normalizeAll(array $widgets): array
    {
        if (count($widgets) > self::MAX_WIDGETS) {
            throw new \InvalidArgumentException('В дашборде не может быть больше '.self::MAX_WIDGETS.' виджетов.');
        }

        $result = [];

        foreach ($widgets as $widget) {
            if (! is_array($widget)) {
                throw new \InvalidArgumentException('Виджет описан неверно.');
            }

            $result[] = $this->normalize($widget);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function normalizeArguments(array $arguments): array
    {
        $table = $arguments['table'] ?? AnalyticsSchema::TABLE_SALES;

        if (! is_string($table) || ! $this->schema->hasTable($table)) {
            throw new \InvalidArgumentException('Такой таблицы данных нет.');
        }

        $measures = $arguments['measures'] ?? null;

        if (! is_array($measures) || $measures === [] || ! array_is_list($measures) || count($measures) > PivotSpec::MAX_MEASURES) {
            throw new \InvalidArgumentException('Выберите хотя бы один показатель (не больше '.PivotSpec::MAX_MEASURES.').');
        }

        foreach ($measures as $measure) {
            if (! is_string($measure) || ! $this->schema->hasMeasure($table, $measure)) {
                throw new \InvalidArgumentException('Показателя «'.(is_scalar($measure) ? (string) $measure : '?').'» в этой таблице нет.');
            }
        }

        $dimensions = $arguments['dimensions'] ?? [];

        if (! is_array($dimensions) || ! array_is_list($dimensions) || count($dimensions) > PivotSpec::MAX_DIMENSIONS) {
            throw new \InvalidArgumentException('Разрезов может быть не больше '.PivotSpec::MAX_DIMENSIONS.'.');
        }

        foreach ($dimensions as $dimension) {
            if (! is_string($dimension) || ! $this->schema->hasDimension($table, $dimension)) {
                throw new \InvalidArgumentException('Разреза «'.(is_scalar($dimension) ? (string) $dimension : '?').'» в этой таблице нет.');
            }
        }

        $result = ['table' => $table, 'measures' => array_values($measures), 'dimensions' => array_values($dimensions)];

        $filters = $this->normalizeFilters($arguments['filters'] ?? [], $table);

        if ($filters !== []) {
            $result['filters'] = $filters;
        }

        $result += $this->normalizePeriod($arguments, $table);

        $orderBy = $arguments['order_by'] ?? null;

        if ($orderBy !== null && $orderBy !== '') {
            if (! is_string($orderBy) || ! in_array($orderBy, [...$measures, ...$dimensions], true)) {
                throw new \InvalidArgumentException('Сортировать можно только по выбранным показателям и разрезам.');
            }

            $result['order_by'] = $orderBy;
            $result['order_direction'] = strtolower((string) ($arguments['order_direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }

        $limit = $arguments['limit'] ?? null;

        if ($limit !== null && $limit !== '') {
            if (! is_numeric($limit) || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT) {
                throw new \InvalidArgumentException('Число строк — от 1 до '.self::MAX_LIMIT.'.');
            }

            $result['limit'] = (int) $limit;
        } elseif ($dimensions !== []) {
            $result['limit'] = self::DEFAULT_LIMIT;
        }

        if (! empty($arguments['share_of_whole'])) {
            $result['share_of_whole'] = true;
        }

        return $result;
    }

    /**
     * @return list<array{column: string, operator: string, value: mixed}>
     */
    private function normalizeFilters(mixed $filters, string $table): array
    {
        if ($filters === null || $filters === []) {
            return [];
        }

        if (! is_array($filters) || ! array_is_list($filters) || count($filters) > self::MAX_FILTERS) {
            throw new \InvalidArgumentException('Отборов может быть не больше '.self::MAX_FILTERS.'.');
        }

        $result = [];

        foreach ($filters as $filter) {
            $column = is_array($filter) ? ($filter['column'] ?? null) : null;
            $operator = is_array($filter) ? ($filter['operator'] ?? 'eq') : null;
            $value = is_array($filter) ? ($filter['value'] ?? null) : null;

            if (! is_string($column) || (! $this->schema->hasColumn($table, $column) && $this->schema->derivedFilter($table, $column) === null)) {
                throw new \InvalidArgumentException('Отбор по «'.(is_scalar($column) ? (string) $column : '?').'» невозможен: такой колонки нет.');
            }

            if (! is_string($operator) || ! in_array($operator, AnalyticsFilter::OPERATORS, true)) {
                throw new \InvalidArgumentException('Условие отбора «'.(is_scalar($operator) ? (string) $operator : '?').'» не поддерживается.');
            }

            $values = is_array($value) ? $value : [$value];

            if ($values === [] || count($values) > self::MAX_FILTER_VALUES) {
                throw new \InvalidArgumentException('У отбора «'.$column.'» должно быть значение (не больше '.self::MAX_FILTER_VALUES.').');
            }

            foreach ($values as $item) {
                if (! is_scalar($item) || (is_string($item) && mb_strlen($item) > 300)) {
                    throw new \InvalidArgumentException('Значение отбора «'.$column.'» задано неверно.');
                }
            }

            $result[] = ['column' => $column, 'operator' => $operator, 'value' => $value];
        }

        return $result;
    }

    /**
     * Период: именованный (относительный) либо пара дат. Таблица без даты (остатки) периода не имеет.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, string>
     */
    private function normalizePeriod(array $arguments, string $table): array
    {
        $start = $arguments['period_start'] ?? null;
        $end = $arguments['period_end'] ?? null;
        $named = $arguments['period'] ?? null;
        $hasPeriod = ($named !== null && $named !== '') || ($start !== null && $start !== '') || ($end !== null && $end !== '');

        if ($this->schema->dateColumn($table) === null) {
            if ($hasPeriod) {
                throw new \InvalidArgumentException('У этих данных нет дат: это срез на текущий момент, период для них не задаётся.');
            }

            return [];
        }

        if ($named !== null && $named !== '') {
            if (! is_string($named) || ! in_array($named, (new PeriodResolver)->availablePeriods(), true)) {
                throw new \InvalidArgumentException('Период «'.(is_scalar($named) ? (string) $named : '?').'» не поддерживается.');
            }

            return ['period' => $named];
        }

        if (($start === null || $start === '') && ($end === null || $end === '')) {
            return ['period' => self::DEFAULT_PERIOD];
        }

        if (! is_string($start) || ! is_string($end) || ! $this->isDate($start) || ! $this->isDate($end)) {
            throw new \InvalidArgumentException('Даты периода указываются в формате ГГГГ-ММ-ДД, обе границы сразу.');
        }

        if ($end < $start) {
            throw new \InvalidArgumentException('Конец периода раньше его начала.');
        }

        return ['period_start' => $start, 'period_end' => $end];
    }

    private function isDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Заголовок по умолчанию: «Выручка по категориям».
     *
     * @param  array<string, mixed>  $arguments
     */
    public function defaultTitle(array $arguments): string
    {
        $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);
        $labels = array_map(
            fn (string $measure): string => $this->measureLabel($table, $measure),
            array_values(array_filter((array) ($arguments['measures'] ?? []), 'is_string')),
        );
        $title = implode(', ', $labels);
        $dimension = (array) ($arguments['dimensions'] ?? []) !== [] ? (string) ((array) $arguments['dimensions'])[0] : null;

        if ($dimension !== null) {
            $title .= ' '.self::byDimension($dimension);
        }

        return mb_substr($title, 0, 160);
    }

    public function measureLabel(string $table, string $measure): string
    {
        try {
            return (string) $this->schema->measure($table, $measure)['label'];
        } catch (\Throwable) {
            return Measures::TITLES[$measure] ?? $measure;
        }
    }

    /**
     * «по категориям», «по дням»: разрез в творительном обороте для заголовка.
     */
    public static function byDimension(string $dimension): string
    {
        return match ($dimension) {
            'category' => 'по категориям',
            'warehouse' => 'по магазинам',
            'product_name' => 'по товарам',
            'sku' => 'по артикулам',
            'day', 'date' => 'по дням',
            'week' => 'по неделям',
            'month' => 'по месяцам',
            'quarter' => 'по кварталам',
            'year' => 'по годам',
            'weekday' => 'по дням недели',
            default => 'по полю «'.(Measures::TITLES[$dimension] ?? $dimension).'»',
        };
    }

    /**
     * Период словами для подписи: «последние 7 дней» или «01.12.2026 — 15.12.2026».
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function periodLabel(array $arguments): string
    {
        $named = $arguments['period'] ?? null;

        if (is_string($named) && isset(self::PERIOD_LABELS[$named])) {
            return self::PERIOD_LABELS[$named];
        }

        $start = $arguments['period_start'] ?? null;
        $end = $arguments['period_end'] ?? null;

        if (is_string($start) && is_string($end)) {
            return self::dmy($start).' — '.self::dmy($end);
        }

        return 'текущий срез';
    }

    /**
     * Название периода для фразы «за …»: «за прошлую неделю», а не «за прошлая неделя».
     *
     * Меняются только женские названия (неделя): у остальных винительный падеж совпадает с именительным.
     */
    public static function afterFor(string $label): string
    {
        return str_replace(['прошлая неделя', 'эта неделя', 'Прошлая неделя', 'Эта неделя'], ['прошлую неделю', 'эту неделю', 'Прошлую неделю', 'Эту неделю'], $label);
    }

    /**
     * Фиксированные ли у спецификации даты (а не скользящее окно).
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function hasFixedPeriod(array $arguments): bool
    {
        return ! isset($arguments['period']) && isset($arguments['period_start'], $arguments['period_end']);
    }

    private static function dmy(string $iso): string
    {
        return implode('.', array_reverse(explode('-', substr($iso, 0, 10))));
    }
}
