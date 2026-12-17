<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;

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
                            .'Категории по умолчанию из номенклатуры, склады из продаж. Укажи table для другого источника. Для отделов нужен справочник отделов.',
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

    public function enforcesCategoryScope(): bool
    {
        return true;
    }

    public function enforcesStoreScope(): bool
    {
        return true;
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return AccessScope::runFor($user, fn (): array => $this->describe($arguments));
    }

    /** @param array<string,mixed> $arguments */
    private function describe(array $arguments): array
    {
        return $this->guarded(function () use ($arguments): array {
            $scope = AccessScope::active();
            $listOf = $this->stringOrNull($arguments['list_values_of'] ?? null);

            if ($scope->categories === [] || $scope->stores === [] || ($scope->isRestricted() && $listOf === null)) {
                return $this->error('Нет доступа к этому справочнику в текущей области данных.', 'category_scope');
            }
            if ($listOf !== null) {
                return $this->listValues($listOf, $arguments);
            }
            $table = $arguments['table'] ?? null;
            $includeValues = ($arguments['include_values'] ?? true) !== false;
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
                    .'Примеры ограничены. Для проверки названия запроси справочник или выполни поиск.',
            ], 'Структура витрины данных');
        });
    }

    /**
     * Плоский перечень значений одного разреза.
     *
     * @return array<string, mixed>
     */
    private function listValues(string $dimension, array $arguments): array
    {
        if (! in_array($dimension, ['category', 'warehouse'], true)) {
            throw InvalidAnalyticsQueryException::unknownDimension(
                $dimension,
                AnalyticsSchema::TABLE_SALES,
                ['category', 'warehouse'],
            );
        }

        $table = $arguments['table'] ?? ($dimension === 'category' ? AnalyticsSchema::TABLE_NOMENCLATURE : AnalyticsSchema::TABLE_SALES);
        if (! in_array($table, [AnalyticsSchema::TABLE_NOMENCLATURE, AnalyticsSchema::TABLE_SALES, AnalyticsSchema::TABLE_STOCK], true)
            || ! $this->schema->hasColumn($table, $dimension)) {
            return $this->error('Такого разреза нет в выбранном справочнике.', 'invalid_arguments');
        }
        $period = null;
        if (isset($arguments['period']) || isset($arguments['period_start']) || isset($arguments['period_end'])) {
            if ($table !== AnalyticsSchema::TABLE_SALES) {
                return $this->error('Укажите период для списка по продажам.', 'invalid_arguments');
            }
            $period = $this->periods->resolve($arguments['period'] ?? null, $arguments['period_start'] ?? null, $arguments['period_end'] ?? null);
        }
        $scopeLabel = match ($table) {
            AnalyticsSchema::TABLE_NOMENCLATURE => 'в справочнике номенклатуры',
            AnalyticsSchema::TABLE_STOCK => 'в данных об остатках',
            default => $period === null ? 'с продажами за всё доступное время' : 'с продажами с '.$period['start'].' по '.$period['end'],
        };
        $label = $dimension === 'category' ? 'Товарные категории' : 'Склады и магазины';
        $source = $this->schema->qualifiedName($table);
        $where = "$dimension != '' AND (".$this->compiler->compileWhere($table, $period, []).')';
        if ($table === AnalyticsSchema::TABLE_NOMENCLATURE) {
            $where .= ' AND is_folder = 0';
        }
        $sql = "SELECT $dimension AS value, uniqExact(sku) AS product_count FROM $source WHERE $where GROUP BY value ORDER BY lowerUTF8(value), value";
        $total = $this->distinctValues($table, $dimension, $where);
        if ($total === null) {
            return $this->error('Не удалось проверить количество названий в справочнике.', 'tool_failed');
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $records = $this->fetch($sql);
            $values = array_values(array_unique(array_filter(array_map(
                static fn (array $row): string => (string) ($row['value'] ?? ''), $records,
            ), static fn (string $value): bool => $value !== '')));
            if (count($values) === $total) {
                break;
            }
        }
        $truncated = count($values) !== $total;
        $forms = $dimension === 'category'
            ? ['товарная категория', 'товарные категории', 'товарных категорий']
            : ['место продаж', 'места продаж', 'мест продаж'];
        $form = match (true) {
            $total % 100 >= 11 && $total % 100 <= 14 => 2,
            $total % 10 === 1 => 0,
            in_array($total % 10, [2, 3, 4], true) => 1,
            default => 2,
        };
        $message = sprintf('В данных %d %s %s.', $total, $forms[$form], $scopeLabel);
        if ($truncated) {
            $message .= sprintf(' Удалось получить %d названий. Это НЕ полный перечень.', count($values));
        } elseif ($total > 0) {
            $message .= ' Это полный перечень в пределах вашего доступа.';
            if ($total <= 10) {
                $message .= ' '.implode(', ', $values).'.';
            } elseif ($total > 50) {
                $message .= ' В таблице можно искать по названию и переходить между страницами.';
            }
        }

        return $this->success([
            'dimension' => $dimension,
            'table' => $table,
            'period' => $period,
            'scope_label' => mb_convert_case(mb_substr($scopeLabel, 0, 1), MB_CASE_UPPER).mb_substr($scopeLabel, 1),
            'label' => $label,
            'count' => $total,
            'shown' => count($values),
            'truncated' => $truncated,
            'values' => $values,
            'product_counts' => array_column($records, 'product_count', 'value'),
            'catalog_answer' => true,
            'status' => $truncated ? 'partial' : 'ok',
            'conclusion' => $message,
        ], 'Перечень значений разреза');
    }

    /**
     * Сколько всего разных значений у колонки (не обрезанное числом строк перечня).
     */
    private function distinctValues(string $table, string $column, string $where): ?int
    {
        $rows = $this->fetch(sprintf(
            'SELECT uniqExact(%s) AS total FROM %s WHERE %s',
            $column,
            $this->schema->qualifiedName($table),
            $where,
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
