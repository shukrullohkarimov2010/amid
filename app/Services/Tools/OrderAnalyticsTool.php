<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;

/**
 * Аналитика заказов клиентов: структура по статусам, скорость обработки,
 * концентрация выручки на клиентах.
 *
 * Таблица заказов до сих пор наполнялась выгрузкой, но ни один инструмент
 * её не читал — этот закрывает пробел.
 *
 * Срок обработки считается как разница между созданием и последним
 * изменением заказа. Это не то же самое, что срок доставки: витрина
 * хранит только две отметки времени, и инструмент говорит об этом прямо,
 * чтобы агент не выдал одно за другое.
 */
final class OrderAnalyticsTool extends AnalyticsBaseTool
{
    private const MAX_ROWS = 200;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'order_analytics',
            description: 'Аналитика заказов клиентов: распределение по статусам, динамика, '
                .'сроки обработки, топ клиентов. Отвечает на вопросы «сколько заказов в работе», '
                .'«какая доля отказов», «кто крупнейшие клиенты», «как быстро обрабатываются заказы».',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'Что посчитать. По умолчанию status_breakdown.',
                        'enum' => ['status_breakdown', 'processing_time', 'top_customers', 'summary'],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Именованный период. По умолчанию last_30_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним складом. Точное название узнай через describe_data.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним статусом. Точное название узнай через describe_data.',
                    ],
                    'status_asked' => [
                        'type' => 'string',
                        'description' => 'Начало названия статуса, о котором спросил пользователь («отмен»). '
                            .'Отбор не сужает: перечень остаётся полным, а строка этого статуса '
                            .'называется в выводе отдельно.',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько строк вернуть (по умолчанию 20, максимум '.self::MAX_ROWS.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_ROWS,
                    ],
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
            $action = (string) ($arguments['action'] ?? 'status_breakdown');

            if (! in_array($action, ['status_breakdown', 'processing_time', 'top_customers', 'summary'], true)) {
                throw InvalidAnalyticsQueryException::invalidFilter(sprintf(
                    'неизвестное действие «%s». Доступны: status_breakdown, processing_time, top_customers, summary',
                    $action,
                ));
            }

            $arguments['period'] = $this->stringOrNull($arguments['period'] ?? null)
                ?? ($this->stringOrNull($arguments['period_start'] ?? null) === null ? 'last_30_days' : null);

            $period = $this->resolvePeriod($arguments, 'orders');

            $beforeStart = $this->noDataBeforeStart($period, 'orders', ['action' => $action]);

            if ($beforeStart !== null) {
                return $beforeStart;
            }

            $where = $this->buildWhere($arguments, $period);
            $limit = max(1, min((int) ($arguments['limit'] ?? 20), self::MAX_ROWS));

            $payload = match ($action) {
                'processing_time' => $this->processingTime($where),
                'top_customers' => $this->topCustomers($where, $limit),
                'summary' => $this->summary($where),
                default => $this->statusBreakdown($where, $this->stringOrNull($arguments['status_asked'] ?? null)),
            };

            return $this->success(
                ['action' => $action] + $payload + $this->sourceMeta($period, 'orders'),
                'Аналитика заказов рассчитана',
            );
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function buildWhere(array $arguments, array $period): string
    {
        $filters = [];

        foreach (['warehouse', 'status'] as $column) {
            $value = $this->stringOrNull($arguments[$column] ?? null);

            if ($value !== null) {
                $filters[] = ['column' => $column, 'operator' => 'eq', 'value' => $value];
            }
        }

        return $this->compiler->compileWhere(
            AnalyticsSchema::TABLE_ORDERS,
            $period,
            $this->buildFilters($filters, AnalyticsSchema::TABLE_ORDERS),
        );
    }

    /**
     * Распределение заказов по статусам с долями.
     *
     * @return array<string, mixed>
     */
    private function statusBreakdown(string $where, ?string $asked = null): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT status AS status, uniqExact(order_id) AS orders, sum(total_amount) AS amount '
                .'FROM %s WHERE %s GROUP BY status ORDER BY orders DESC LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
            $where,
            self::MAX_ROWS,
        ));

        $totalOrders = array_sum(array_map(fn (array $r): float => $this->floatOrZero($r['orders'] ?? null), $rows));
        $totalAmount = array_sum(array_map(fn (array $r): float => $this->floatOrZero($r['amount'] ?? null), $rows));

        $statuses = [];

        foreach ($rows as $row) {
            $orders = $this->floatOrZero($row['orders'] ?? null);
            $amount = $this->floatOrZero($row['amount'] ?? null);

            $statuses[] = [
                'status' => (string) ($row['status'] ?? ''),
                'orders' => (int) $orders,
                'orders_share_percent' => Metrics::share($orders, $totalOrders),
                'amount' => Metrics::round($amount, 2),
                'amount_share_percent' => Metrics::share($amount, $totalAmount),
            ];
        }

        // Спрошенный статус выбирается здесь, а не моделью.
        //
        // Живой вопрос «сколько заказов отменили» получал в ответ
        // «крупнейший статус — Доставлен»: строка с отменёнными лежала
        // в том же результате четвёртой сверху, и модель её просто
        // не выбрала. Выбор нужной строки — работа приложения; указание
        // «назови нужную» на маленькой модели не держится.
        $askedRow = $this->statusAsked($statuses, $asked);

        return [
            'statuses' => $statuses,
            'asked_status' => $askedRow,
            'totals' => [
                'orders' => (int) $totalOrders,
                'amount' => Metrics::round($totalAmount, 2),
            ],
            'conclusion' => match (true) {
                $statuses === [] => $this->noOrdersConclusion().' Сообщи об отсутствии данных.',
                $askedRow !== null => sprintf(
                    'Спрошен статус «%s»: заказов %d на сумму %s ₽ — это %s%% всех заказов периода '
                        .'(%d на %s ₽). Отвечай про этот статус, а не про самый крупный.',
                    $askedRow['status'],
                    $askedRow['orders'],
                    number_format((float) $askedRow['amount'], 2, ',', ' '),
                    $askedRow['orders_share_percent'] ?? 'н/д',
                    (int) $totalOrders,
                    number_format($totalAmount, 2, ',', ' '),
                ),
                default => sprintf(
                    'Всего заказов: %d на сумму %s ₽. Крупнейший статус — «%s» (%s%% заказов).',
                    (int) $totalOrders,
                    number_format($totalAmount, 2, ',', ' '),
                    $statuses[0]['status'],
                    $statuses[0]['orders_share_percent'] ?? 'н/д',
                ),
            },
        ];
    }

    /**
     * Строка статуса, о котором спросили.
     *
     * Сверяется начало слова, а не вхождение: «отмен» обязано находить
     * «Отменён» и не находить ничего внутри других слов. Ни одного, ни двух
     * совпадений сразу не принимается — при неоднозначности выбор строки
     * возвращается ответу целиком, и модель увидит весь перечень.
     *
     * @param  list<array<string, mixed>>  $statuses
     * @return array<string, mixed>|null
     */
    private function statusAsked(array $statuses, ?string $asked): ?array
    {
        $asked = $asked === null ? '' : mb_strtolower(trim($asked));

        if ($asked === '') {
            return null;
        }

        $found = array_values(array_filter(
            $statuses,
            static fn (array $row): bool => str_starts_with(
                mb_strtolower((string) ($row['status'] ?? '')),
                $asked,
            ),
        ));

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Сроки обработки заказов по статусам.
     *
     * @return array<string, mixed>
     */
    private function processingTime(string $where): array
    {
        // Квантили устойчивее среднего: одна забытая в системе заявка
        // сдвигает среднее на недели, а медиану — почти нет.
        $rows = $this->fetch(sprintf(
            'SELECT status AS status, uniqExact(order_id) AS orders, '
                .'avg(dateDiff(\'hour\', created_at, updated_at)) AS avg_hours, '
                .'quantileExact(0.5)(dateDiff(\'hour\', created_at, updated_at)) AS median_hours, '
                .'quantileExact(0.9)(dateDiff(\'hour\', created_at, updated_at)) AS p90_hours '
                .'FROM %s WHERE %s AND updated_at >= created_at '
                .'GROUP BY status ORDER BY orders DESC LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
            $where,
            self::MAX_ROWS,
        ));

        $statuses = array_map(fn (array $row): array => [
            'status' => (string) ($row['status'] ?? ''),
            'orders' => (int) $this->floatOrZero($row['orders'] ?? null),
            'average_hours' => $this->nullableFloat($row['avg_hours'] ?? null),
            'median_hours' => $this->nullableFloat($row['median_hours'] ?? null),
            'p90_hours' => $this->nullableFloat($row['p90_hours'] ?? null),
        ], $rows);

        return [
            'statuses' => $statuses,
            'method_note' => 'Срок считается как разница между созданием заказа и его последним изменением '
                .'в 1С. Это не срок доставки: других отметок времени в витрине нет. '
                .'Укажи это ограничение в ответе.',
            'conclusion' => $statuses === []
                ? 'Данных о сроках обработки за период нет.'
                : sprintf(
                    'Медианный срок обработки по крупнейшему статусу «%s» — %s ч, 90%% заказов укладываются в %s ч.',
                    $statuses[0]['status'],
                    $statuses[0]['median_hours'] ?? 'н/д',
                    $statuses[0]['p90_hours'] ?? 'н/д',
                ),
        ];
    }

    /**
     * Крупнейшие клиенты и концентрация выручки.
     *
     * @return array<string, mixed>
     */
    private function topCustomers(string $where, int $limit): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT customer_name AS customer, uniqExact(order_id) AS orders, '
                .'sum(total_amount) AS amount FROM %s WHERE %s AND customer_name != %s '
                .'GROUP BY customer ORDER BY amount DESC LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
            $where,
            SqlEscaper::literal(''),
            $limit,
        ));

        // Общая сумма берётся отдельным запросом: сумма по видимой верхушке
        // не равна обороту, и доли, посчитанные от неё, были бы завышены.
        $totalRow = $this->fetch(sprintf(
            'SELECT sum(total_amount) AS amount, uniqExact(customer_name) AS customers FROM %s WHERE %s',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
            $where,
        ));

        $totalAmount = $this->floatOrZero($totalRow[0]['amount'] ?? null);
        $totalCustomers = (int) $this->floatOrZero($totalRow[0]['customers'] ?? null);

        $customers = [];
        $topAmount = 0.0;

        foreach ($rows as $row) {
            $amount = $this->floatOrZero($row['amount'] ?? null);
            $orders = (int) $this->floatOrZero($row['orders'] ?? null);
            $topAmount += $amount;

            $customers[] = [
                'customer' => (string) ($row['customer'] ?? ''),
                'orders' => $orders,
                'amount' => Metrics::round($amount, 2),
                'share_percent' => Metrics::share($amount, $totalAmount),
                'average_order' => $orders > 0 ? Metrics::round($amount / $orders, 2) : null,
            ];
        }

        return [
            'customers' => $customers,
            'totals' => [
                'amount' => Metrics::round($totalAmount, 2),
                'customers' => $totalCustomers,
                'top_share_percent' => Metrics::share($topAmount, $totalAmount),
            ],
            'conclusion' => $customers === []
                ? 'Заказов за период нет.'
                : sprintf(
                    'Показано %d клиентов из %d, на них приходится %s%% суммы заказов.',
                    count($customers),
                    $totalCustomers,
                    Metrics::share($topAmount, $totalAmount) ?? 'н/д',
                ),
        ];
    }

    /**
     * Фраза о пустом результате: «достоверный» он только при заполненной таблице.
     *
     * При пустой таблице заказов «заказов нет» — это отсутствие данных, а не факт.
     */
    private function noOrdersConclusion(): string
    {
        return $this->freshness->ordersRange()['last'] === null
            ? 'Таблица заказов пуста или не загружена — заказов за период нет из-за отсутствия данных, а не потому, что их не было.'
            : 'Заказов за период нет — это достоверный результат.';
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $where): array
    {
        $rows = $this->fetch(sprintf(
            'SELECT uniqExact(order_id) AS orders, sum(total_amount) AS amount, '
                .'sum(items_count) AS items, uniqExact(customer_name) AS customers, '
                .'uniqExact(status) AS statuses FROM %s WHERE %s',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS),
            $where,
        ));

        $row = $rows[0] ?? [];
        $orders = (int) $this->floatOrZero($row['orders'] ?? null);
        $amount = $this->floatOrZero($row['amount'] ?? null);

        return [
            'totals' => [
                'orders' => $orders,
                'amount' => Metrics::round($amount, 2),
                'items' => (int) $this->floatOrZero($row['items'] ?? null),
                'customers' => (int) $this->floatOrZero($row['customers'] ?? null),
                'statuses' => (int) $this->floatOrZero($row['statuses'] ?? null),
                'average_order' => $orders > 0 ? Metrics::round($amount / $orders, 2) : null,
            ],
            'conclusion' => $orders === 0
                ? $this->noOrdersConclusion()
                : sprintf(
                    'Заказов: %d на сумму %s ₽, средний заказ %s ₽.',
                    $orders,
                    number_format($amount, 2, ',', ' '),
                    number_format($amount / $orders, 2, ',', ' '),
                ),
        ];
    }
}
