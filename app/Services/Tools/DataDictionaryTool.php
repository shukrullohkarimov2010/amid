<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;

/**
 * Справочник витрины: какие таблицы, поля, показатели и значения существуют.
 *
 * Это основной инструмент против галлюцинаций. Без него модель вынуждена
 * угадывать, как называется категория или склад, и уверенно подставляет
 * правдоподобное — «Бытовая химия» вместо «Химия бытовая», после чего
 * получает пустой результат и объясняет его отсутствием продаж.
 *
 * Инструмент возвращает реальные значения из данных, поэтому дальше агент
 * фильтрует по тому, что действительно есть.
 */
final class DataDictionaryTool extends AnalyticsBaseTool
{
    /**
     * Сколько значений перечислять для одной колонки.
     *
     * Ограничение не косметическое: полный список артикулов не поместится
     * в контекст модели и вытеснит из него сами данные.
     */
    private const MAX_VALUES_PER_COLUMN = 100;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'describe_data',
            description: 'Показать структуру витрины данных: доступные таблицы, поля, показатели, '
                .'разрезы, а также реальные значения категорий, складов и статусов и глубину данных. '
                .'ВЫЗЫВАЙ ЭТОТ ИНСТРУМЕНТ ПЕРВЫМ, если в вопросе упомянуты категория, склад, статус '
                .'или период, и ты не уверен в точном названии. Никогда не угадывай значения фильтров.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'table' => [
                        'type' => 'string',
                        'description' => 'Таблица, которую нужно описать. Без указания — краткая сводка по всем.',
                        'enum' => [
                            AnalyticsSchema::TABLE_SALES,
                            AnalyticsSchema::TABLE_STOCK,
                            AnalyticsSchema::TABLE_NOMENCLATURE,
                            AnalyticsSchema::TABLE_ORDERS,
                        ],
                    ],
                    'include_values' => [
                        'type' => 'boolean',
                        'description' => 'Перечислить реальные значения категорий, складов и статусов (по умолчанию да).',
                    ],
                    'list_values_of' => [
                        'type' => 'string',
                        'description' => 'Вернуть ТОЛЬКО перечень значений одного разреза, без описания структуры. '
                            .'Бери этот режим на вопросы «какие есть отделы/категории/склады»: ответ выходит '
                            .'коротким, и перечень в нём виден целиком. Отдел магазина — это category.',
                        'enum' => ['category', 'warehouse'],
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
            // Справочник структуры: числа в ответе — это счётчики строк
            // и границы дат. Требовать их дословного воспроизведения нельзя,
            // иначе любой осмысленный ответ будет отвергнут.
            returnsAuthoritativeNumbers: false,
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $table = $arguments['table'] ?? null;
            $includeValues = ($arguments['include_values'] ?? true) !== false;

            // Перечень одного разреза — отдельным, плоским и коротким ответом.
            //
            // Полное описание витрины занимает 2,4 КБ, а значения категорий
            // лежат в нём на пятом уровне вложенности. Сжатие результата для
            // модели режет глубину до третьего — и на вопрос «какие отделы
            // есть» модель получала структуру без единого названия отдела.
            // Отвечала она соответственно: перечисляла имена колонок.
            $listOf = $this->stringOrNull($arguments['list_values_of'] ?? null);

            if ($listOf !== null) {
                return $this->listValues($listOf);
            }

            $tables = is_string($table) && $table !== ''
                ? [$table]
                : $this->schema->tables();

            // Значения перечисляются только при описании одной таблицы:
            // иначе ответ раздувается и вытесняет из контекста сами данные.
            $withValues = $includeValues && count($tables) === 1;

            $described = [];

            foreach ($tables as $name) {
                $described[$name] = $this->describeTable($name, $withValues);
            }

            $freshness = $this->freshness->probe();

            // Структуру витрины можно описать и без обращения к ней — она
            // задана в коде. Но глубина данных без витрины неизвестна, а
            // ответ с пустым покрытием агент прочитает как «данных нет»
            // и сообщит об отсутствии продаж вместо недоступности источника.
            // Разница здесь принципиальна, поэтому отказ явный.
            if (! $freshness['available']) {
                return $this->error(
                    'Витрина данных временно недоступна: структуру показать можно, '
                        .'но глубину и состав данных проверить нельзя. Повторите попытку позже.',
                    'data_source_unavailable',
                );
            }

            return $this->success([
                'tables' => $described,
                'available_periods' => $this->periods->availablePeriods(),
                'time_grains' => $this->schema->timeGrains(),
                'filter_operators' => AnalyticsFilter::OPERATORS,
                'data_coverage' => [
                    'sales_from' => $freshness['sales_first_date'],
                    'sales_to' => $freshness['sales_last_date'],
                    'sales_rows' => $freshness['sales_rows'],
                    'stock_snapshot_at' => $freshness['stock_updated_at'],
                    'stock_balance_date' => $freshness['stock_balance_date'] ?? null,
                    'lag_days' => $freshness['lag_days'],
                ],
                'usage_note' => 'Фильтруй только по значениям из этого ответа. '
                    .'Если нужного значения здесь нет — сообщи пользователю, что такого значения в данных нет, '
                    .'и не подбирай похожее самостоятельно.',
            ], 'Структура витрины данных');
        });
    }

    /**
     * Плоский перечень значений одного разреза.
     *
     * @return array<string, mixed>
     */
    private function listValues(string $dimension): array
    {
        if (! in_array($dimension, ['category', 'warehouse'], true)) {
            throw InvalidAnalyticsQueryException::unknownDimension(
                $dimension,
                AnalyticsSchema::TABLE_SALES,
                ['category', 'warehouse'],
            );
        }

        $values = $this->enumerateValues(AnalyticsSchema::TABLE_SALES)[$dimension] ?? [];
        // Категория — не отдел, и подпись не должна их отождествлять.
        //
        // Приписка «они же отделы магазина» осталась с тех пор, когда
        // справочник отделов 1С ещё не был подключён. Теперь она прямо
        // неверна: отделов четыре, категорий восемнадцать, каждый отдел
        // объединяет несколько категорий. Живой прогон поймал это на
        // вопросе «сколько категорий» — ответ пришёл «18 товарных
        // категорий (отделов магазина)», то есть с числом категорий,
        // выданным за число отделов.
        $label = $dimension === 'category' ? 'товарные категории' : 'склады и магазины';

        // Перечень обрезан по числу строк: настоящее число значений считается отдельно, иначе «сколько категорий» отвечалось
        // числом обрезки («100»), а перечень выдавался за полный.
        $total = $this->distinctValues(AnalyticsSchema::TABLE_SALES, $dimension);
        $truncated = $total !== null && $total > count($values);

        return $this->success([
            'dimension' => $dimension,
            'label' => $label,
            'count' => $truncated ? $total : count($values),
            'shown' => count($values),
            'truncated' => $truncated,
            'values' => $values,
            'conclusion' => $truncated
                ? sprintf(
                    'В данных %d %s. Показаны %d самых ходовых (по числу строк продаж): %s. Это НЕ полный перечень: назвать отсутствующей категорию, '
                        .'которой нет в этом списке, нельзя — её нужно искать в витрине по названию.',
                    $total,
                    $label,
                    count($values),
                    implode(', ', $values),
                )
                : sprintf(
                    'В данных %d %s: %s. Это полный перечень — значений, которых здесь нет, '
                        .'в системе не существует, и подбирать похожее нельзя.',
                    count($values),
                    $label,
                    implode(', ', $values),
                ),
        ], 'Перечень значений разреза');
    }

    /**
     * Сколько всего разных значений у колонки (не обрезанное числом строк перечня).
     */
    private function distinctValues(string $table, string $column): ?int
    {
        $rows = $this->fetch(sprintf(
            'SELECT uniqExact(%s) AS total FROM %s WHERE %s != %s',
            $column,
            $this->schema->qualifiedName($table),
            $column,
            SqlEscaper::literal(''),
        ));

        return isset($rows[0]['total']) && is_numeric($rows[0]['total']) ? (int) $rows[0]['total'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeTable(string $name, bool $withValues): array
    {
        $definition = $this->schema->table($name);

        $columns = [];

        foreach ($definition['columns'] as $column => $meta) {
            $columns[$column] = "{$meta['label']} ({$meta['type']})";
        }

        $measures = [];

        foreach ($definition['measures'] as $measure => $meta) {
            // Без валюты единицы нет — и запятой с пустотой после названия тоже.
            $measures[$measure] = $meta['unit'] === '' ? $meta['label'] : "{$meta['label']}, {$meta['unit']}";
        }

        $described = [
            'label' => $definition['label'],
            'description' => $definition['description'],
            'columns' => $columns,
            'measures' => $measures,
            'dimensions' => array_keys($this->schema->dimensions($name)),
            'has_dates' => $definition['date_column'] !== null,
        ];

        if ($withValues) {
            $described['values'] = $this->enumerateValues($name);
        }

        return $described;
    }

    /**
     * Собрать реальные значения колонок с низкой кардинальностью.
     *
     * @return array<string, array<int, string>>
     */
    private function enumerateValues(string $table): array
    {
        $values = [];

        foreach ($this->schema->enumerableColumns($table) as $column) {
            $sql = sprintf(
                'SELECT %s AS value, count() AS rows FROM %s WHERE %s != %s '
                    .'GROUP BY value ORDER BY rows DESC LIMIT %d',
                $column,
                $this->schema->qualifiedName($table),
                $column,
                SqlEscaper::literal(''),
                self::MAX_VALUES_PER_COLUMN,
            );

            $rows = $this->fetch($sql);

            $values[$column] = array_values(array_filter(array_map(
                static fn (array $row): string => (string) ($row['value'] ?? ''),
                $rows,
            ), static fn (string $value): bool => $value !== ''));
        }

        return $values;
    }
}
