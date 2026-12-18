<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Services\Analytics\AnalyticsSchema;

/**
 * Фильтры страницы дашборда: период, магазин, категория для всех виджетов сразу.
 *
 * Фильтр не меняет дашборд: он хранится в адресе страницы (?period=…&store=…&category=…), не создаёт версию и не попадает в
 * сохранённые спецификации. Он накладывается на спецификацию виджета перед расчётом и действует только там, где не ломает замысел
 * автора. Виджет с зафиксированными датами остаётся на своих датах, виджет с названным магазином или категорией — на своих, а
 * остатки (у них нет периода) период не получают. Каждый такой случай называется в ответе виджета, а не молчит.
 *
 * Права не расширяются: фильтр только сужает или сдвигает окно, а область по категориям и магазинам смотрящего накладывает
 * инструмент при расчёте, как и всегда. Названия приводятся к записи данных (FilterNames) и отклоняются, если их нет в данных.
 */
final class PageFilters
{
    public const CUSTOM = 'custom';

    /** Самое длинное окно своего периода, дней: защита от запроса «за всю историю» вручную. */
    private const MAX_DAYS = 1830;

    public function __construct(
        private readonly FilterNames $names,
        private readonly WidgetSpec $specs,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Разобрать фильтры из параметров адреса.
     *
     * @param  array<string, mixed>  $query
     * @return array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}
     *
     * @throws \InvalidArgumentException текст ошибки — по-русски, его можно показать пользователю
     */
    public function parse(array $query): array
    {
        $filters = ['period' => null, 'from' => null, 'to' => null, 'store' => null, 'category' => null];
        $period = $this->text($query['period'] ?? null);

        if ($period !== null) {
            if ($period !== self::CUSTOM && ! array_key_exists($period, WidgetSpec::PERIOD_LABELS)) {
                throw new \InvalidArgumentException('Такого периода нет в списке: выберите период из списка или задайте свой.');
            }

            $filters['period'] = $period;
        }

        if ($period === self::CUSTOM) {
            $from = $this->text($query['from'] ?? null);
            $to = $this->text($query['to'] ?? null);

            if ($from === null || $to === null || ! $this->isDate($from) || ! $this->isDate($to)) {
                throw new \InvalidArgumentException('Свой период задаётся двумя датами: «с» и «по».');
            }

            if ($to < $from) {
                throw new \InvalidArgumentException('Конец периода раньше его начала.');
            }

            if ((strtotime($to) - strtotime($from)) / 86400 > self::MAX_DAYS) {
                throw new \InvalidArgumentException('Свой период не длиннее пяти лет.');
            }

            $filters['from'] = $from;
            $filters['to'] = $to;
        }

        $store = $this->text($query['store'] ?? null);
        $category = $this->text($query['category'] ?? null);

        // Названия приводятся к записи данных: «магазин 5» и «горошка» станут настоящими названиями, а неизвестное и
        // неоднозначное отклонится сразу, с подсказкой, а не покажет пустые виджеты.
        $filters['store'] = $store === null ? null : $this->names->store($store);
        $filters['category'] = $category === null ? null : $this->names->category($category);

        return $filters;
    }

    /**
     * @param  array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}  $filters
     */
    public function isEmpty(array $filters): bool
    {
        return $filters['period'] === null && $filters['store'] === null && $filters['category'] === null;
    }

    /**
     * Параметры адреса для ссылок и запросов виджетов: только то, что задано.
     *
     * @param  array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}  $filters
     * @return array<string, string>
     */
    public function query(array $filters): array
    {
        return array_filter([
            'period' => $filters['period'],
            'from' => $filters['from'],
            'to' => $filters['to'],
            'store' => $filters['store'],
            'category' => $filters['category'],
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * Наложить фильтры на спецификацию виджета.
     *
     * @param  array<string, mixed>  $spec  нормализованная спецификация
     * @param  array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}  $filters
     * @return array{spec: array<string, mixed>, applied: list<string>, skipped: list<string>}
     */
    public function apply(array $spec, array $filters): array
    {
        if ($this->isEmpty($filters)) {
            return ['spec' => $spec, 'applied' => [], 'skipped' => []];
        }

        $arguments = is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [];
        $table = is_string($arguments['table'] ?? null) ? $arguments['table'] : AnalyticsSchema::TABLE_SALES;
        $applied = [];
        $skipped = [];

        if ($filters['period'] !== null) {
            if ($this->schema->dateColumn($table) === null) {
                $skipped[] = 'период: у остатков периода нет';
            } elseif (WidgetSpec::hasFixedPeriod($arguments)) {
                $skipped[] = 'период: в виджете зафиксированы даты';
            } else {
                unset($arguments['period'], $arguments['period_start'], $arguments['period_end']);

                if ($filters['period'] === self::CUSTOM) {
                    $arguments['period_start'] = (string) $filters['from'];
                    $arguments['period_end'] = (string) $filters['to'];
                } else {
                    $arguments['period'] = $filters['period'];
                }

                $applied[] = 'период';
            }
        }

        foreach (['store' => ['warehouse', 'магазин'], 'category' => ['category', 'категория']] as $key => [$column, $label]) {
            if ($filters[$key] === null) {
                continue;
            }

            if (! $this->schema->hasColumn($table, $column)) {
                $skipped[] = $label.': у этих данных такого отбора нет';

                continue;
            }

            // Виджет, который сравнивает магазины (или категории), фильтром «один магазин» превратился бы в одну строку: он остаётся как есть.
            if (in_array($column, (array) ($arguments['dimensions'] ?? []), true)) {
                $skipped[] = $label.': виджет сравнивает '.($key === 'store' ? 'магазины' : 'категории');

                continue;
            }

            $own = array_filter((array) ($arguments['filters'] ?? []), static fn (mixed $filter): bool => is_array($filter) && ($filter['column'] ?? null) === $column);

            if ($own !== []) {
                $skipped[] = $label.': в виджете он уже задан';

                continue;
            }

            $arguments['filters'] = [...array_values((array) ($arguments['filters'] ?? [])), ['column' => $column, 'operator' => 'eq', 'value' => $filters[$key]]];
            $applied[] = $label;
        }

        $spec['arguments'] = $arguments;

        // Нормализация — ещё один рубеж: спецификация после наложения фильтров проходит ту же проверку, что и при сохранении.
        return ['spec' => $this->specs->normalize($spec), 'applied' => $applied, 'skipped' => $skipped];
    }

    /**
     * Фильтры словами: «период: прошлый месяц; магазин: …; категория: …».
     *
     * @param  array{period: ?string, from: ?string, to: ?string, store: ?string, category: ?string}  $filters
     */
    public function describe(array $filters): string
    {
        $parts = [];

        if ($filters['period'] !== null) {
            $parts[] = 'период: '.($filters['period'] === self::CUSTOM
                ? WidgetSpec::periodLabel(['period_start' => (string) $filters['from'], 'period_end' => (string) $filters['to']])
                : WidgetSpec::PERIOD_LABELS[$filters['period']]);
        }

        if ($filters['store'] !== null) {
            $parts[] = 'магазин: '.$filters['store'];
        }

        if ($filters['category'] !== null) {
            $parts[] = 'категория: '.$filters['category'];
        }

        return implode('; ', $parts);
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || mb_strlen($value) > 160 ? null : $value;
    }

    private function isDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }
}
