<?php

declare(strict_types=1);

namespace App\DTO\Analytics;

use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;

/**
 * Проверенное описание аналитического запроса.
 *
 * Модель не пишет SQL — она заполняет эту структуру, а QueryCompiler
 * превращает её в запрос. Существование объекта PivotSpec означает,
 * что таблица, показатели, разрезы и фильтры уже сверены со схемой.
 */
final readonly class PivotSpec
{
    public const MAX_DIMENSIONS = 3;

    public const MAX_MEASURES = 8;

    public const MAX_LIMIT = 1000;

    public const DEFAULT_LIMIT = 50;

    /** Предел смещения: глубже страниц таблицы не бывает, а безразмерное число — это лишняя нагрузка на витрину. */
    public const MAX_OFFSET = 1_000_000;

    /**
     * @param  list<string>  $measures
     * @param  list<string>  $dimensions
     * @param  list<AnalyticsFilter>  $filters
     * @param  array{start: string, end: string, label: string, days: int}|null  $period
     * @param  list<array{measure: string, min_share_percent?: float, max_value?: float, min_value?: float, at_least?: float, at_most?: float, above_average?: bool}>  $materiality
     */
    public function __construct(
        public string $table,
        public array $measures,
        public array $dimensions,
        public array $filters,
        public ?array $period,
        public ?string $orderBy,
        public string $orderDirection,
        public int $limit,
        public array $materiality = [],
        public int $offset = 0,
    ) {}

    /**
     * Собрать спецификацию из аргументов инструмента.
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function fromArray(
        array $arguments,
        AnalyticsSchema $schema,
        PeriodResolver $periods,
    ): self {
        $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);

        if (! $schema->hasTable($table)) {
            throw InvalidAnalyticsQueryException::unknownTable($table, $schema->tables());
        }

        $measures = self::validateMeasures($arguments['measures'] ?? [], $schema, $table);
        $dimensions = self::validateDimensions($arguments['dimensions'] ?? [], $schema, $table);
        $filters = self::buildFilters($arguments['filters'] ?? [], $schema, $table);

        // Период применяется только к таблицам с датой. Для справочника
        // номенклатуры и снимка остатков он бессмысленен, и молча его
        // игнорировать нельзя — иначе агент сообщит пользователю период,
        // которого в расчёте не было.
        $period = null;

        if ($schema->dateColumn($table) !== null) {
            $period = $periods->resolve(
                self::nullableString($arguments['period'] ?? null),
                self::nullableString($arguments['period_start'] ?? null),
                self::nullableString($arguments['period_end'] ?? null),
            );
        } elseif (self::periodRequested($arguments)) {
            throw InvalidAnalyticsQueryException::tableHasNoDate($table);
        }

        return new self(
            table: $table,
            measures: $measures,
            dimensions: $dimensions,
            filters: $filters,
            period: $period,
            orderBy: self::validateOrderBy($arguments['order_by'] ?? null, $measures, $dimensions),
            orderDirection: strtolower((string) ($arguments['order_direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc',
            limit: self::validateLimit($arguments['limit'] ?? null),
            materiality: self::validateMateriality($arguments['materiality'] ?? [], $schema, $table),
            offset: self::validateOffset($arguments['offset'] ?? null),
        );
    }

    /**
     * Разобрать порог существенности: какую долю показателя позиция обязана
     * занимать, чтобы попасть в рейтинг.
     *
     * Нужен на нижнем конце рейтинга по отношению. Двадцать худших позиций
     * по рентабельности — это двадцать случайных мелочей: термос с оборотом
     * 2777 рублей уходит в минус на округлении, и прибыль вниз он не тянет.
     * Вопрос «что тянет прибыль вниз при заметном обороте» без такого порога
     * получает формально верный и практически бесполезный ответ.
     *
     * Порог задан долей, а не суммой: доля не зависит ни от валюты, ни от
     * размера сети, ни от длины периода, и потому не устаревает.
     *
     * Второй вид порога — прямое ограничение значения (`max_value`,
     * `min_value`). Он нужен там, где спрашивают не про край рейтинга,
     * а про признак: «позиции с отрицательной маржой» — это `margin < 0`,
     * а не «двадцать самых нижних». Разница видна на живом прогоне: с
     * сортировкой инструмент вернул двадцать самых прибыльных товаров,
     * и модель добросовестно доложила, что убыточных позиций нет — при
     * пятнадцати таких позициях в витрине. Отбор по признаку такой ответ
     * делает невозможным: строк либо нет, либо они те самые.
     *
     * @return list<array{measure: string, min_share_percent?: float, max_value?: float, min_value?: float, at_least?: float, at_most?: float, above_average?: bool}>
     */
    private static function validateMateriality(mixed $raw, AnalyticsSchema $schema, string $table): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $parsed = [];

        foreach ($raw as $item) {
            if (! is_array($item) || ! isset($item['measure'])) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'порог существенности описывается объектом {measure, min_share_percent}',
                );
            }

            $measure = (string) $item['measure'];

            if (! $schema->hasMeasure($table, $measure)) {
                throw InvalidAnalyticsQueryException::unknownMeasure(
                    $measure,
                    $table,
                    array_keys($schema->measures($table)),
                );
            }

            $entry = ['measure' => $measure];

            // Ограничение значения работает с любым показателем: у отношения
            // «меньше нуля» определено ровно так же, как у суммы.
            foreach (['max_value', 'min_value', 'at_least', 'at_most'] as $bound) {
                if (array_key_exists($bound, $item)) {
                    if (! is_numeric($item[$bound])) {
                        throw InvalidAnalyticsQueryException::invalidFilter(
                            $bound.' задаётся числом',
                        );
                    }

                    $entry[$bound] = (float) $item[$bound];
                }
            }

            // «Выше среднего»: сравнение с самой выборкой, а не с числом из вопроса.
            if (! empty($item['above_average'])) {
                $entry['above_average'] = true;
            }

            if (array_key_exists('min_share_percent', $item)) {
                // Долю от итога имеет смысл считать только для складывающихся
                // показателей: сумма рентабельностей по позициям не равна
                // рентабельности отбора, и «доля» от неё ничего не значит.
                if (! $schema->isAdditiveMeasure($table, $measure)) {
                    throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                        'показатель «%s» — отношение, доля в нём не определена. '
                            .'Порог существенности задавайте по складывающемуся показателю: '
                            .'выручке, марже или количеству.',
                        $measure,
                    ));
                }

                $share = (float) $item['min_share_percent'];

                if ($share <= 0.0 || $share >= 100.0) {
                    throw InvalidAnalyticsQueryException::invalidFilter(
                        'min_share_percent задаётся числом больше 0 и меньше 100',
                    );
                }

                $entry['min_share_percent'] = $share;
            }

            if (count($entry) === 1) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'порог описывается объектом {measure, min_share_percent} либо {measure, max_value|min_value|at_least|at_most|above_average}',
                );
            }

            $parsed[] = $entry;
        }

        return $parsed;
    }

    /**
     * @return list<string>
     */
    private static function validateMeasures(mixed $raw, AnalyticsSchema $schema, string $table): array
    {
        $measures = is_array($raw) ? array_values($raw) : (is_string($raw) && $raw !== '' ? [$raw] : []);

        if ($measures === []) {
            throw InvalidAnalyticsQueryException::emptySelection();
        }

        if (count($measures) > self::MAX_MEASURES) {
            throw InvalidAnalyticsQueryException::invalidFilter(
                'слишком много показателей: максимум '.self::MAX_MEASURES,
            );
        }

        $validated = [];

        foreach ($measures as $measure) {
            if (! is_string($measure)) {
                throw InvalidAnalyticsQueryException::invalidFilter('имя показателя должно быть строкой');
            }

            // Бросает исключение со списком допустимых значений, если показателя нет.
            $schema->measureExpression($table, $measure);

            if (! in_array($measure, $validated, true)) {
                $validated[] = $measure;
            }
        }

        return $validated;
    }

    /**
     * @return list<string>
     */
    private static function validateDimensions(mixed $raw, AnalyticsSchema $schema, string $table): array
    {
        $dimensions = is_array($raw) ? array_values($raw) : (is_string($raw) && $raw !== '' ? [$raw] : []);

        if (count($dimensions) > self::MAX_DIMENSIONS) {
            throw InvalidAnalyticsQueryException::tooManyDimensions(self::MAX_DIMENSIONS);
        }

        $validated = [];

        foreach ($dimensions as $dimension) {
            if (! is_string($dimension)) {
                throw InvalidAnalyticsQueryException::invalidFilter('имя разреза должно быть строкой');
            }

            $schema->dimensionExpression($table, $dimension);

            if (! in_array($dimension, $validated, true)) {
                $validated[] = $dimension;
            }
        }

        return $validated;
    }

    /**
     * @return list<AnalyticsFilter>
     */
    private static function buildFilters(mixed $raw, AnalyticsSchema $schema, string $table): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $filters = [];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'каждый фильтр описывается объектом {column, operator, value}',
                );
            }

            $filters[] = AnalyticsFilter::fromArray($item, $schema, $table);
        }

        return $filters;
    }

    /**
     * @param  list<string>  $measures
     * @param  list<string>  $dimensions
     */
    private static function validateOrderBy(mixed $raw, array $measures, array $dimensions): ?string
    {
        if ($raw === null || $raw === '') {
            // По умолчанию сортируем по первому показателю: для вопросов
            // вида «топ товаров» это единственный осмысленный порядок.
            return $measures[0] ?? null;
        }

        if (! is_string($raw)) {
            throw InvalidAnalyticsQueryException::invalidFilter('order_by должен быть строкой');
        }

        if (! in_array($raw, $measures, true) && ! in_array($raw, $dimensions, true)) {
            throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                'сортировка по «%s» невозможна: указывайте один из запрошенных показателей (%s) или разрезов (%s)',
                $raw,
                implode(', ', $measures) ?: '—',
                implode(', ', $dimensions) ?: '—',
            ));
        }

        return $raw;
    }

    /**
     * Сколько строк пропустить: страницы таблицы показателей. Модели параметр не показывается — его задаёт приложение.
     */
    private static function validateOffset(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return 0;
        }

        if (! is_int($raw) && ! (is_string($raw) && ctype_digit($raw))) {
            throw InvalidAnalyticsQueryException::invalidFilter('offset должен быть целым числом');
        }

        // Страница вне диапазона — ошибка, а не «первая страница»: молчаливая подмена показала бы не те строки.
        if ((int) $raw < 0 || (int) $raw > self::MAX_OFFSET) {
            throw InvalidAnalyticsQueryException::invalidFilter('offset вне допустимого диапазона');
        }

        return (int) $raw;
    }

    private static function validateLimit(mixed $raw): int
    {
        if ($raw === null || $raw === '') {
            return self::DEFAULT_LIMIT;
        }

        if (! is_int($raw) && ! (is_string($raw) && ctype_digit($raw))) {
            throw InvalidAnalyticsQueryException::invalidFilter('limit должен быть целым числом');
        }

        return max(1, min((int) $raw, self::MAX_LIMIT));
    }

    private static function periodRequested(array $arguments): bool
    {
        foreach (['period', 'period_start', 'period_end'] as $key) {
            if (($arguments[$key] ?? null) !== null && $arguments[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
