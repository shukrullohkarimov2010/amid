<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Agent\ProductGroups;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;

/**
 * Сопоставление того, как пользователь назвал объект, с тем, как он
 * записан в 1С.
 *
 * Пользователь пишет «хедэндшолдерс», в справочнике — «Шампунь Head &
 * Shoulders Основной уход 400 мл», артикул НМ-004512. Без этого шага
 * модель подставит в фильтр собственную выдумку, получит пустой ответ
 * и объявит, что товар не продавался.
 *
 * Инструмент возвращает варианты с оценкой близости и никогда не выбирает
 * за пользователя: решение при неоднозначности принимает человек.
 */
final class EntityResolutionTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /**
     * Уточнять можно только то, что назвал пользователь: уточнение
     * выдуманного названия даёт выдуманный артикул, с которым дальше
     * работает вся цепочка вызовов.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['query'];
    }

    private const MAX_CANDIDATES = 10;

    /**
     * Порог близости n-грамм: 0 — совпадение, 1 — ничего общего.
     * Значения выше отсекаются как случайные совпадения.
     */
    private const MAX_NGRAM_DISTANCE = 0.65;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'resolve_entity',
            description: 'Найти точное название объекта в данных по неточному запросу пользователя: '
                .'товар, категорию, склад, статус заказа или клиента. Возвращает канонические значения '
                .'с оценкой близости. ВЫЗЫВАЙ ПЕРЕД любым фильтром по названию: подставлять в фильтр '
                .'формулировку пользователя напрямую нельзя, она почти никогда не совпадает со справочником.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Как объект назвал пользователь.',
                    ],
                    'entity_type' => [
                        'type' => 'string',
                        'description' => 'Тип искомого объекта.',
                        'enum' => ['product', 'category', 'warehouse', 'order_status', 'customer'],
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько вариантов вернуть (по умолчанию 10, максимум 10).',
                        'minimum' => 1,
                        'maximum' => 10,
                    ],
                ],
                'required' => ['query', 'entity_type'],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
            // Возвращает названия и оценки близости, а не показатели бизнеса —
            // воспроизводить эти числа в ответе не требуется.
            returnsAuthoritativeNumbers: false,
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $query = trim((string) ($arguments['query'] ?? ''));
            $entityType = (string) ($arguments['entity_type'] ?? '');
            $limit = max(1, min((int) ($arguments['limit'] ?? self::MAX_CANDIDATES), self::MAX_CANDIDATES));

            if ($query === '') {
                return $this->error('Не указано, что искать (query).', 'invalid_query');
            }

            $lookup = $query;
            $categoryCandidates = [];
            if ($entityType === 'category') {
                $groups = ProductGroups::categoriesForLookup($query);
                if ($groups !== [] && count(array_merge(...array_values($groups))) > 1) {
                    return $this->resolveGroups($query, $groups);
                }
            }
            if ($entityType === 'category' || ($entityType === 'product' && ($arguments['prefer_category'] ?? false) === true)) {
                $check = (new FilterValueResolver($this->clickHouse, $this->schema))->checkNamed('sales', ['category' => $query], ['category' => 'category']);
                $canonical = $check['arguments']['category'] ?? $query;
                $categoryCandidates = $this->resolveColumn('sales', 'category', $canonical, $limit);
                if ($entityType === 'product' && ! $check['blocked'] && isset($categoryCandidates[0]['label'])
                    && mb_strtolower($categoryCandidates[0]['label']) === mb_strtolower($canonical)) {
                    $entityType = 'category';
                }
            }
            if ($entityType === 'warehouse') {
                $warehouses = app(WarehouseResolver::class)->namedIn($query);
                if (count($warehouses) === 1) {
                    $lookup = $warehouses[0];
                }
            }
            $candidates = match ($entityType) {
                'product' => $this->resolveProduct($query, $limit),
                'category' => $categoryCandidates,
                'warehouse' => $this->resolveColumn(AnalyticsSchema::TABLE_SALES, 'warehouse', $lookup, $limit),
                'order_status' => $this->resolveColumn(AnalyticsSchema::TABLE_ORDERS, 'status', $query, $limit),
                'customer' => $this->resolveColumn(AnalyticsSchema::TABLE_ORDERS, 'customer_name', $query, $limit),
                default => throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                    'неизвестный тип объекта «%s». Доступны: product, category, warehouse, order_status, customer',
                    $entityType,
                )),
            };

            if ($candidates === []) {
                return $this->success([
                    'query' => $query,
                    'entity_type' => $entityType,
                    'candidates' => [],
                    'resolved' => null,
                    'instruction' => 'Совпадений нет. Сообщи пользователю, что такой объект в данных не найден, '
                        .'и предложи уточнить название. Не подбирай замену самостоятельно.',
                ] + $this->sourceMeta(), 'Совпадений не найдено');
            }

            // Число товаров категории берётся из справочника: строки продаж
            // им не являются, а модель называла их количеством товаров.
            $withSkuCount = $entityType === 'category';

            if ($withSkuCount) {
                $candidates = $this->withSkuCount($candidates);
            }

            // Однозначным считается только явный отрыв лидера: при близких
            // оценках выбор должен оставаться за пользователем, иначе агент
            // молча подменит один товар другим.
            $resolved = $this->unambiguousMatch($candidates);

            return $this->success([
                'query' => $query,
                'entity_type' => $entityType,
                'candidates' => $candidates,
                'resolved' => $resolved,
                'instruction' => $resolved !== null
                    ? 'Используй в фильтрах значение из поля resolved ровно как оно записано.'
                    : 'Совпадение неоднозначно. Покажи пользователю варианты и попроси уточнить, '
                        .'прежде чем считать показатели.',
            ] + ($withSkuCount ? [
                'sku_count_note' => 'sku_count — число товаров (позиций номенклатуры) категории по справочнику. '
                    .'sales_rows_in_data — число строк продаж, а не число товаров.',
            ] : []) + $this->sourceMeta(), sprintf('Найдено вариантов: %d', count($candidates)));
        });
    }

    /**
     * @param  array<string, list<string>>  $groups
     * @return array<string, mixed>
     */
    private function resolveGroups(string $query, array $groups): array
    {
        $categories = array_unique(array_merge(...array_values($groups)));
        $rows = $this->fetch(sprintf(
            'SELECT DISTINCT category FROM %s WHERE category IN (%s)%s',
            $this->schema->qualifiedName('sales'),
            implode(', ', array_map(SqlEscaper::literal(...), $categories)),
            AccessScope::andCondition('sales'),
        ));
        $available = array_column($rows, 'category');
        $groups = array_map(static fn (array $members): array => array_values(array_intersect($members, $available)), $groups);

        return $this->success([
            'query' => $query,
            'entity_type' => 'category',
            'category_groups' => $groups,
            'instruction' => 'Названия групп распознаны. Для общего рейтинга объедини их категории в один фильтр category с operator=in. Для сравнения групп считай каждую отдельно. Пустой список означает, что по этой группе в доступных продажах нет категорий. Пустой фильтр не отправляй.',
        ] + $this->sourceMeta(), 'Проверены категории товарных групп');
    }

    /**
     * Поиск товара по справочнику номенклатуры.
     *
     * @return list<array<string, mixed>>
     */
    private function resolveProduct(string $query, int $limit): array
    {
        $literal = SqlEscaper::literal($query);
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE);

        $sql = sprintf(
            'SELECT sku AS value, name AS label, category AS context, price AS price, '
                .'positionCaseInsensitiveUTF8(name, %1$s) AS position, '
                .'ngramDistanceCaseInsensitiveUTF8(name, %1$s) AS distance '
                .'FROM %2$s '
                .'WHERE is_active = 1 AND ('
                .'positionCaseInsensitiveUTF8(name, %1$s) > 0 '
                .'OR positionCaseInsensitiveUTF8(sku, %1$s) > 0 '
                .'OR ngramDistanceCaseInsensitiveUTF8(name, %1$s) < %3$s) '
                .'ORDER BY position > 0 DESC, distance ASC '
                .'LIMIT %4$d',
            $literal,
            $table,
            SqlEscaper::number(self::MAX_NGRAM_DISTANCE),
            $limit,
        );

        return $this->toCandidates($this->fetch($sql), $query, withSku: true);
    }

    /**
     * Дописать кандидатам-категориям число товаров из справочника.
     *
     * Запрос один на всех кандидатов. Нет ответа справочника — поле sku_count
     * остаётся null: число товаров неизвестно, а не равно нулю.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return list<array<string, mixed>>
     */
    private function withSkuCount(array $candidates): array
    {
        $labels = array_values(array_unique(array_map(
            static fn (array $candidate): string => (string) $candidate['value'],
            $candidates,
        )));

        $counts = [];

        try {
            $rows = $this->fetch(sprintf(
                'SELECT category, count() AS sku_count FROM %s WHERE is_active = 1 AND category IN (%s) GROUP BY category',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                implode(', ', array_map(static fn (string $label): string => SqlEscaper::literal($label), $labels)),
            ));

            foreach ($rows as $row) {
                $counts[(string) ($row['category'] ?? '')] = (int) ($row['sku_count'] ?? 0);
            }
        } catch (\Throwable) {
            $counts = [];
        }

        return array_map(static function (array $candidate) use ($counts): array {
            $candidate['sku_count'] = $counts[(string) $candidate['value']] ?? null;

            return $candidate;
        }, $candidates);
    }

    /**
     * Поиск значения в колонке справочного характера.
     *
     * @return list<array<string, mixed>>
     */
    private function resolveColumn(string $table, string $column, string $query, int $limit): array
    {
        $literal = SqlEscaper::literal($query);

        $sql = sprintf(
            'SELECT %1$s AS value, %1$s AS label, count() AS rows, '
                .'positionCaseInsensitiveUTF8(%1$s, %2$s) AS position, '
                .'ngramDistanceCaseInsensitiveUTF8(%1$s, %2$s) AS distance '
                .'FROM %3$s '
                .'WHERE %1$s != %4$s AND ('
                .'positionCaseInsensitiveUTF8(%1$s, %2$s) > 0 '
                .'OR ngramDistanceCaseInsensitiveUTF8(%1$s, %2$s) < %5$s) '
                .'GROUP BY value, position, distance '
                .'ORDER BY position > 0 DESC, distance ASC '
                .'LIMIT %6$d',
            $column,
            $literal,
            $this->schema->qualifiedName($table),
            SqlEscaper::literal(''),
            SqlEscaper::number(self::MAX_NGRAM_DISTANCE),
            $limit,
        );

        return $this->toCandidates($this->fetch($sql), $query, withSku: false, rowsOf: $table === AnalyticsSchema::TABLE_ORDERS ? 'orders' : 'sales');
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  string  $rowsOf  чьи строки посчитаны в поле rows: sales — продаж, orders — заказов
     * @return list<array<string, mixed>>
     */
    private function toCandidates(array $rows, string $query, bool $withSku, string $rowsOf = 'sales'): array
    {
        $candidates = [];

        foreach ($rows as $row) {
            $label = (string) ($row['label'] ?? '');

            if ($label === '') {
                continue;
            }

            $candidate = [
                'value' => (string) ($row['value'] ?? $label),
                'label' => $label,
                'confidence' => $this->confidence($label, $query, $this->floatOrZero($row['distance'] ?? 1)),
            ];

            if ($withSku) {
                $candidate['sku'] = (string) ($row['value'] ?? '');
                $candidate['category'] = (string) ($row['context'] ?? '');
                $candidate['price'] = $this->nullableFloat($row['price'] ?? null);
            }

            // Прежде поле называлось rows_in_data, и число строк продаж (31 458
            // у категории) читалось как число товаров. Имя и пояснение теперь
            // говорят, что именно посчитано.
            if (isset($row['rows'])) {
                $candidate[$rowsOf === 'orders' ? 'orders_rows_in_data' : 'sales_rows_in_data'] = (int) $row['rows'];
                $candidate[$rowsOf === 'orders' ? 'orders_rows_description' : 'sales_rows_description'] = $rowsOf === 'orders'
                    ? 'число строк таблицы заказов, а не число товаров'
                    : 'число строк продаж, а не число товаров';
            }

            $candidates[] = $candidate;
        }

        usort(
            $candidates,
            static fn (array $a, array $b): int => $b['confidence'] <=> $a['confidence'],
        );

        return $candidates;
    }

    /**
     * Оценка близости от 0 до 1.
     *
     * Точное совпадение и вхождение оцениваются отдельно от n-грамм:
     * n-граммная мера плохо различает короткие строки, и «Юг» с «Юго-Запад»
     * получили бы почти одинаковые оценки.
     */
    private function confidence(string $label, string $query, float $ngramDistance): float
    {
        $normalizedLabel = mb_strtolower(trim($label));
        $normalizedQuery = mb_strtolower(trim($query));

        if ($normalizedLabel === $normalizedQuery) {
            return 1.0;
        }

        if (str_starts_with($normalizedLabel, $normalizedQuery)) {
            return 0.95;
        }

        if (str_contains($normalizedLabel, $normalizedQuery)) {
            return 0.85;
        }

        return Metrics::round(max(0.0, 1.0 - $ngramDistance) * 0.8, 2);
    }

    /**
     * Вернуть значение, только если лидер уверенно отрывается от остальных.
     *
     * @param  list<array<string, mixed>>  $candidates
     */
    private function unambiguousMatch(array $candidates): ?string
    {
        $best = $candidates[0];

        if ($best['confidence'] < 0.85) {
            return null;
        }

        $runnerUp = $candidates[1] ?? null;

        if ($runnerUp !== null && $best['confidence'] - $runnerUp['confidence'] < 0.1) {
            return null;
        }

        return (string) $best['value'];
    }
}
