<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;
use App\Support\WordStart;

/**
 * Всё, что известно об одном товаре, одним вызовом.
 *
 * «Расскажи про этот товар», «что с ним происходит», «стоит ли его
 * закупать» — вопрос, который пользователь задаёт чаще всех остальных,
 * а собирался ответ на него из четырёх-пяти обращений к разным
 * инструментам. Модель на такой цепочке ошибается предсказуемо: теряет
 * артикул между вызовами, берёт остатки одного товара к продажам другого
 * и в довершение считает доли сама.
 *
 * Здесь карточка собирается целиком и по одному ключу: цена и справочные
 * поля, остатки в разрезе складов, продажи за период, помесячная динамика
 * и доля в своей категории. Все итоги считает витрина или PHP.
 */
final class ProductProfileTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /**
     * Карточка собирается по товару из вопроса, а не по товару, который
     * модели показался подходящим.
     *
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['sku', 'name'];
    }

    /** Сколько складов показать в разрезе остатков. */
    private const MAX_WAREHOUSES = 50;

    /** Сколько точек помесячной динамики вернуть. */
    private const MAX_POINTS = 36;

    /** Сколько кандидатов предложить, когда название неоднозначно. */
    private const MAX_CANDIDATES = 10;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'product_profile',
            description: 'Полная карточка одного товара: наименование, категория и цена, остатки '
                .'по каждому складу, продажи за период (выручка, количество, маржа, рентабельность, '
                .'средняя цена), помесячная динамика и доля товара в выручке своей категории. '
                .'Отвечает на вопросы «расскажи про товар X», «как продаётся X», «сколько X на складах», '
                .'«выгодно ли продавать X». Передавай sku, если он известен, иначе name — при '
                .'неоднозначном названии инструмент вернёт список подходящих товаров, и тогда нужно '
                .'уточнить у пользователя или повторить вызов с точным артикулом.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'sku' => [
                        'type' => 'string',
                        'description' => 'Точный артикул товара. Самый надёжный способ — сперва найти '
                            .'его через resolve_entity.',
                    ],
                    'name' => [
                        'type' => 'string',
                        'description' => 'Часть наименования, если артикул неизвестен: «шампунь детский». '
                            .'Поиск регистронезависимый по вхождению.',
                    ],
                    'period' => [
                        'type' => 'string',
                        'description' => 'Период для продаж и динамики. По умолчанию last_90_days.',
                    ],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $sku = $this->stringOrNull($arguments['sku'] ?? null);
            $name = $this->stringOrNull($arguments['name'] ?? null);

            if ($sku === null && $name === null) {
                throw InvalidAnalyticsQueryException::invalidFilter(
                    'нужно указать sku или name товара',
                );
            }

            $identity = $sku !== null ? $this->bySku($sku) : $this->byName((string) $name);

            // Неоднозначность — это не ошибка и не отсутствие данных:
            // возвращаем кандидатов, чтобы выбор сделал пользователь,
            // а не модель по созвучию.
            if (isset($identity['candidates'])) {
                return $this->success($identity + $this->sourceMeta(), 'Уточните товар');
            }

            if ($identity === []) {
                return $this->success(
                    [
                        'found' => false,
                        'searched_for' => $sku ?? $name,
                        'conclusion' => 'Товар не найден в справочнике. Это достоверный результат: '
                            .'сообщи, что такого товара нет, и не описывай его по памяти.',
                    ] + $this->sourceMeta(),
                    'Товар не найден',
                );
            }

            $period = $this->periodFor($arguments);
            $productSku = (string) $identity['sku'];
            $category = (string) ($identity['category'] ?? '');

            $sales = $this->sales($productSku, $period);

            return $this->success(
                [
                    'found' => true,
                    'product' => $identity,
                    'stock' => $this->stock($productSku),
                    'sales' => $sales,
                    'monthly_dynamics' => $this->dynamics($productSku, $period),
                    'category_share' => $this->categoryShare($category, $sales['revenue'], $period),
                ] + $this->sourceMeta($period),
                'Карточка товара собрана',
            );
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodFor(array $arguments): array
    {
        $hasPeriod = $this->stringOrNull($arguments['period'] ?? null) !== null
            || $this->stringOrNull($arguments['period_start'] ?? null) !== null;

        return $hasPeriod
            ? $this->resolvePeriod($arguments)
            : $this->periods->resolve('last_90_days');
    }

    /**
     * Справочные поля товара по точному артикулу.
     *
     * @return array<string, mixed>
     */
    private function bySku(string $sku): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT sku, any(name) AS item_name, any(category) AS item_category, any(unit) AS item_unit, '
            .'any(price) AS item_price, max(is_active) AS item_active FROM %s WHERE sku = %s GROUP BY sku LIMIT 1',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            SqlEscaper::literal($sku),
        ));

        return $rows === [] ? [] : $this->normalizeIdentity($rows[0]);
    }

    /**
     * Поиск по части наименования.
     *
     * @return array<string, mixed>
     */
    private function byName(string $name): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT sku, any(name) AS item_name, any(category) AS item_category, any(unit) AS item_unit, '
            .'any(price) AS item_price, max(is_active) AS item_active FROM %s '
            .'WHERE %s GROUP BY sku ORDER BY sku LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            $this->nameCondition($name),
            self::MAX_CANDIDATES + 1,
        ));

        if ($rows === []) {
            return [];
        }

        if (count($rows) === 1) {
            return $this->normalizeIdentity($rows[0]);
        }

        return [
            'found' => false,
            'searched_for' => $name,
            'candidates' => array_map(
                fn (array $row): array => $this->normalizeIdentity($row),
                array_slice($rows, 0, self::MAX_CANDIDATES),
            ),
            'conclusion' => 'Под описание подходит несколько товаров. Назови их пользователю '
                .'и попроси уточнить — не выбирай сам.',
        ];
    }

    /**
     * Условие поиска по названию: каждое слово запроса обязано начинать
     * слово в наименовании.
     *
     * Прежде здесь стояло вхождение всей фразы целиком, и товар, названный
     * двумя словами, не находился никогда: между словами в наименовании
     * стоят кавычки и объём — «Виски «Виноградник» 0,5 л», — и подстроки
     * «виски виноградник» в нём нет. Живой вопрос «покажи карточку виски
     * виноградник» отвечал, что такого товара в данных нет, при третьем
     * месте этого товара по выручке за всё время.
     *
     * Правило начала слова то же, что у справочника и у отбора: пока оно
     * записано в одном месте, счёт и отбор не разойдутся.
     */
    private function nameCondition(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $conditions = [];

        foreach ($words as $word) {
            $letters = (string) preg_replace('/[^\p{L}\d]/u', '', $word);

            // Слово без букв и цифр («0,5», кавычки) условием не становится:
            // оно сузило бы отбор до пустоты, ничего о товаре не сказав.
            if ($letters === '') {
                continue;
            }

            $conditions[] = sprintf(
                'match(lowerUTF8(name), %s)',
                SqlEscaper::literal(WordStart::pattern($letters)),
            );
        }

        if ($conditions === []) {
            return 'positionCaseInsensitiveUTF8(name, '.SqlEscaper::literal($name).') > 0';
        }

        return implode(' AND ', $conditions);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeIdentity(array $row): array
    {
        // Колонки справочника приходят под именами item_*: псевдоним
        // any(name) AS name перекрывал колонку name, и условие WHERE
        // positionCaseInsensitiveUTF8(name, ...) читалось как обращение
        // к агрегату — ClickHouse отвечал ILLEGAL_AGGREGATION. Карточка
        // товара по названию не строилась вовсе, работал только поиск
        // по артикулу.
        return [
            'sku' => (string) ($row['sku'] ?? ''),
            'name' => (string) ($row['item_name'] ?? $row['name'] ?? ''),
            'category' => (string) ($row['item_category'] ?? $row['category'] ?? ''),
            'unit' => (string) ($row['item_unit'] ?? $row['unit'] ?? ''),
            'price' => $this->nullableFloat($row['item_price'] ?? $row['price'] ?? null),
            'is_active' => (int) ($row['item_active'] ?? $row['is_active'] ?? 0) === 1,
        ];
    }

    /**
     * Остатки в разрезе складов.
     *
     * @return array<string, mixed>
     */
    private function stock(string $sku): array
    {
        $rows = $this->fetch(sprintf(
            // Псевдонимы с приставкой: голое «quantity» затеняет колонку, и
            // выражение sum(quantity - reserved) в том же SELECT превращается в
            // сумму от суммы — ClickHouse отвечает ILLEGAL_AGGREGATION.
            'SELECT warehouse, %s AS s_quantity, %s AS s_reserved, %s AS s_available, %s AS s_stock_value '
            .'FROM %s WHERE sku = %s GROUP BY warehouse ORDER BY s_quantity DESC LIMIT %d',
            $this->schema->measureExpression(AnalyticsSchema::TABLE_STOCK, 'quantity'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_STOCK, 'reserved'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_STOCK, 'available'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_STOCK, 'stock_value'),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            SqlEscaper::literal($sku),
            self::MAX_WAREHOUSES,
        ));

        $byWarehouse = array_map(fn (array $row): array => [
            'warehouse' => (string) ($row['warehouse'] ?? ''),
            'quantity' => $this->floatOrZero($row['s_quantity'] ?? null),
            'reserved' => $this->floatOrZero($row['s_reserved'] ?? null),
            'available' => $this->floatOrZero($row['s_available'] ?? null),
            'stock_value' => $this->floatOrZero($row['s_stock_value'] ?? null),
        ], $rows);

        return [
            'by_warehouse' => $byWarehouse,
            'warehouses_count' => count($byWarehouse),
            'total_quantity' => Metrics::round(array_sum(array_column($byWarehouse, 'quantity')), 2),
            'total_available' => Metrics::round(array_sum(array_column($byWarehouse, 'available')), 2),
            'total_value' => Metrics::round(array_sum(array_column($byWarehouse, 'stock_value')), 2),
        ];
    }

    /**
     * Итоги продаж за период.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function sales(string $sku, array $period): array
    {
        $rows = $this->fetch(sprintf(
            // Приставка p_ по той же причине, что и в stock(): рентабельность
            // считается как sum(margin) / sum(revenue), и голые псевдонимы
            // revenue и margin затеняли бы эти колонки.
            'SELECT %s AS p_revenue, %s AS p_quantity, %s AS p_margin, %s AS p_margin_percent, '
            .'%s AS p_orders_count, %s AS p_average_price FROM %s WHERE %s AND sku = %s',
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'revenue'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'quantity'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'margin'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'margin_percent'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'orders_count'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'average_price'),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, []),
            SqlEscaper::literal($sku),
        ));

        $row = $rows[0] ?? [];

        return [
            'period_label' => $period['label'],
            'revenue' => $this->floatOrZero($row['p_revenue'] ?? null),
            'quantity' => $this->floatOrZero($row['p_quantity'] ?? null),
            'margin' => $this->floatOrZero($row['p_margin'] ?? null),
            // Рентабельность при нулевой выручке остаётся неизвестной:
            // ноль здесь означал бы «продавали без прибыли», а продаж не было.
            'margin_percent' => $this->nullableFloat($row['p_margin_percent'] ?? null),
            'orders_count' => (int) ($row['p_orders_count'] ?? 0),
            'average_price' => $this->nullableFloat($row['p_average_price'] ?? null),
        ];
    }

    /**
     * Помесячная динамика выручки.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function dynamics(string $sku, array $period): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT %s AS bucket, %s AS revenue, %s AS quantity FROM %s WHERE %s AND sku = %s '
            .'GROUP BY bucket ORDER BY bucket ASC LIMIT %d',
            $this->schema->dimensionExpression(AnalyticsSchema::TABLE_SALES, 'month'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'revenue'),
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'quantity'),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, []),
            SqlEscaper::literal($sku),
            self::MAX_POINTS,
        ));

        return array_map(fn (array $row): array => [
            'month' => (string) ($row['bucket'] ?? ''),
            'revenue' => $this->floatOrZero($row['revenue'] ?? null),
            'quantity' => $this->floatOrZero($row['quantity'] ?? null),
        ], $rows);
    }

    /**
     * Доля товара в выручке своей категории.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function categoryShare(string $category, float $productRevenue, array $period): array
    {
        if ($category === '') {
            return [
                'category' => null,
                'category_revenue' => null,
                'share_percent' => null,
                'comment' => 'У товара не заполнена категория — долю посчитать не по чему.',
            ];
        }

        $rows = $this->fetch(sprintf(
            'SELECT %s AS revenue FROM %s WHERE %s AND category = %s',
            $this->schema->measureExpression(AnalyticsSchema::TABLE_SALES, 'revenue'),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $this->compiler->compileWhere(AnalyticsSchema::TABLE_SALES, $period, []),
            SqlEscaper::literal($category),
        ));

        $categoryRevenue = $this->floatOrZero($rows[0]['revenue'] ?? null);

        return [
            'category' => $category,
            'category_revenue' => $categoryRevenue,
            'share_percent' => Metrics::share($productRevenue, $categoryRevenue),
        ];
    }
}
