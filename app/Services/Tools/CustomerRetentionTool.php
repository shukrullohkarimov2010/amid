<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\SqlEscaper;

/**
 * Удержание клиентов: кто возвращается, кто перестал, сколько приносит.
 *
 * Отвечает на вопрос «как превратить случайного покупателя в постоянного» —
 * ровно в той части, в какой на него вообще можно ответить учётными данными:
 * кто уже вернулся, как часто, и кто перестал приходить.
 *
 * Граница метода названа в каждом ответе и она жёсткая: клиент известен
 * ТОЛЬКО в заказах. В розничном чеке покупателя нет вовсе — там дата, товар
 * и деньги, — поэтому ни удержание, ни LTV по магазину не считаются. Всё,
 * что здесь посчитано, относится к клиентам заказов и на посетителей
 * магазина не переносится.
 *
 * Это ограничение важнее самих чисел. Соблазн распространить «клиенты
 * возвращаются в 80% случаев» на розницу велик, а основания нет никакого:
 * розничного покупателя в данных не существует как объекта.
 *
 * Отток определяется относительно собственного ритма клиента, а не общим
 * порогом в днях: тот, кто заказывал раз в неделю и молчит месяц, ушёл,
 * а тот, кто заказывал раз в квартал, — нет. Общий порог назвал бы вторых
 * ушедшими и отправил бы возвращать тех, кто никуда не девался.
 */
final class CustomerRetentionTool extends AnalyticsBaseTool
{
    /**
     * Сколько заказов должно быть у клиента, чтобы у него был свой ритм.
     *
     * По одному заказу промежутка не существует, по двум он равен
     * единственному наблюдению. С трёх появляется хоть какая-то средняя.
     */
    private const MIN_ORDERS_FOR_RHYTHM = 3;

    /**
     * Во сколько раз молчание должно превысить обычный промежуток клиента,
     * чтобы считать его ушедшим.
     *
     * Двойка выбрана грубо и намеренно не называется вероятностью оттока:
     * обещать статистическую оценку там, где считается отношение двух
     * средних, было бы неправдой.
     */
    private const CHURN_RHYTHM_FACTOR = 2.0;

    private const DEFAULT_TOP = 10;

    private const MAX_TOP = 50;

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'customer_retention',
            description: 'Удержание клиентов по заказам: сколько клиентов, кто заказывает повторно, '
                .'как часто, сколько приносит, и кто перестал заказывать (отток относительно '
                .'собственного ритма клиента). Отвечает на вопросы «возвращаются ли клиенты», '
                .'«кто перестал у нас покупать», «сколько приносит клиент», «как удержать покупателя». '
                .'ВАЖНО: клиент известен только в заказах. В розничном чеке покупателя нет, '
                .'поэтому на посетителей магазина эти числа НЕ переносятся — так и говори в ответе.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'overview — сколько клиентов и как часто возвращаются (по умолчанию); '
                            .'churn — кто перестал заказывать; top — кто приносит больше всех.',
                        'enum' => ['overview', 'churn', 'top', 'new'],
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период. По умолчанию last_12_months.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько клиентов показать (по умолчанию '.self::DEFAULT_TOP
                            .', максимум '.self::MAX_TOP.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_TOP,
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
        return $this->guarded(function () use ($arguments, $user): array {
            $action = (string) ($arguments['action'] ?? 'overview');

            if (! in_array($action, ['overview', 'churn', 'top', 'new'], true)) {
                return $this->error(
                    'Неизвестное действие. Допустимы: overview, churn, top, new.',
                    'invalid_query',
                );
            }

            $period = $this->periodFor($arguments);

            if ($action === 'new') {
                return $this->newCustomers($period);
            }

            $customers = $this->customers($period);

            if ($customers === []) {
                return $this->success(
                    [
                        'found' => false,
                        'conclusion' => 'За период заказов нет. Это достоверный результат: сообщи об '
                            .'отсутствии данных и не описывай клиентов по памяти.',
                    ] + $this->sourceMeta($period, 'orders'),
                    'Заказов за период нет',
                );
            }

            $top = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_TOP, self::MAX_TOP);
            $summary = $this->summary($customers);

            return $this->success(
                [
                    'found' => true,
                    'action' => $action,
                    'customers' => $action === 'churn'
                        ? array_diff_key($summary, ['revenue_per_customer' => null])
                        : $summary,
                    'list' => array_slice($this->listFor($action, $customers), 0, $top),
                    'churn_rule' => sprintf(
                        'Ушедшим считается клиент, молчащий дольше, чем %s его собственных обычных '
                            .'промежутков между заказами. Общего порога в днях нет намеренно.',
                        self::CHURN_RHYTHM_FACTOR,
                    ),
                    'conclusion' => $this->conclusion($action, $summary),
                    'caveats' => [
                        'Клиент известен ТОЛЬКО в заказах. В розничном чеке покупателя нет вовсе, '
                            .'поэтому эти числа не относятся к посетителям магазина и переносить их '
                            .'на розницу нельзя.',
                        'Отток здесь — молчание дольше собственного ритма клиента, а не подтверждённый '
                            .'уход. Человек мог заказать в другом месте, уехать или просто ещё не успеть.',
                        'Клиенты с числом заказов меньше '.self::MIN_ORDERS_FOR_RHYTHM.' в расчёт ритма '
                            .'не входят: по одному-двум заказам обычного промежутка не существует.',
                    ],
                ] + $this->sourceMeta($period, 'orders'),
                'Удержание клиентов рассчитано',
            );
        });
    }

    /**
     * Новые клиенты периода: те, чей ПЕРВЫЙ заказ за всю историю попал
     * в период.
     *
     * Считать первый заказ внутри периода нельзя — так посчитается любой,
     * кто в этом периоде заказывал: min(created_at) по отфильтрованным
     * строкам вернёт дату внутри окна и для клиента, покупающего третий
     * год. Разница между «новый» и «активный» в этом и состоит, а число
     * при обеих ошибках выглядит одинаково правдоподобно.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, mixed>
     */
    private function newCustomers(array $period): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS);

        $row = $this->fetch(sprintf(
            'SELECT count() AS new_customers, round(sum(first_amount), 2) AS first_orders_amount '
                .'FROM (SELECT customer_name, min(created_at) AS first_order, '
                .'sumIf(total_amount, toDate(created_at) BETWEEN %s AND %s) AS first_amount '
                .'FROM %s GROUP BY customer_name) '
                .'WHERE toDate(first_order) BETWEEN %s AND %s',
            SqlEscaper::literal($period['start']),
            SqlEscaper::literal($period['end']),
            $table,
            SqlEscaper::literal($period['start']),
            SqlEscaper::literal($period['end']),
        ))[0] ?? [];

        $total = $this->fetch(sprintf(
            'SELECT uniqExact(customer_name) AS active FROM %s WHERE toDate(created_at) BETWEEN %s AND %s',
            $table,
            SqlEscaper::literal($period['start']),
            SqlEscaper::literal($period['end']),
        ))[0] ?? [];

        $new = (int) $this->floatOrZero($row['new_customers'] ?? null);
        $active = (int) $this->floatOrZero($total['active'] ?? null);

        return $this->success(
            [
                'found' => true,
                'action' => 'new',
                'new_customers' => $new,
                'active_customers' => $active,
                'new_share_percent' => Metrics::share((float) $new, (float) $active),
                'revenue_of_new' => $this->floatOrZero($row['first_orders_amount'] ?? null),
                'rule' => 'Новым считается клиент, чей первый заказ за всю историю попал в период. '
                    .'Клиент, заказывавший раньше, новым не считается, даже если в периоде '
                    .'он активен.',
                'conclusion' => sprintf(
                    'Новых клиентов за период: %d из %d активных.',
                    $new,
                    $active,
                ),
                'caveats' => [
                    'Клиент известен ТОЛЬКО в заказах. В розничном чеке покупателя нет вовсе, '
                        .'поэтому переносить это число на посетителей магазина нельзя.',
                ],
            ] + $this->sourceMeta($period, 'orders'),
            'Новые клиенты посчитаны',
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodFor(array $arguments): array
    {
        $explicit = $this->stringOrNull($arguments['period'] ?? null) !== null
            || $this->stringOrNull($arguments['period_start'] ?? null) !== null;

        return $explicit ? $this->resolvePeriod($arguments, 'orders') : $this->periods->forDataset('orders')->resolve('last_12_months');
    }

    /**
     * Клиенты с их ритмом и молчанием.
     *
     * Всё считает витрина: число заказов, суммы, даты первого и последнего,
     * средний промежуток и дни молчания. Модели остаётся изложить.
     *
     * Молчание считается до последнего дня, который ЕСТЬ в данных, а не до
     * сегодня. Выгрузка отстаёт на несколько дней, и отсчёт от сегодняшней
     * даты записывал в ушедшие всех, кто заказывает чаще, чем раз в это
     * отставание: на живых данных выходило 872 ушедших из 900 при среднем
     * промежутке в четыре дня.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return list<array<string, mixed>>
     */
    private function customers(array $period): array
    {
        $table = $this->schema->qualifiedName(AnalyticsSchema::TABLE_ORDERS);

        $rows = $this->fetch(sprintf(
            'SELECT client_name, orders_count, order_amount, first_order, last_order, '
                .'dateDiff(\'day\', last_order, (SELECT toDate(max(created_at)) FROM %1$s WHERE %2$s)) '
                .'AS silent_days, '
                .'if(orders_count > 1, dateDiff(\'day\', first_order, last_order) / (orders_count - 1), null) '
                .'AS average_gap_days '
                .'FROM (SELECT customer_name AS client_name, count() AS orders_count, '
                .'round(sum(total_amount), 2) AS order_amount, '
                .'toDate(min(created_at)) AS first_order, toDate(max(created_at)) AS last_order '
                .'FROM %1$s WHERE %2$s GROUP BY client_name) '
                .'ORDER BY order_amount DESC',
            $table,
            $this->ordersScope($period),
        ));

        $customers = [];

        foreach ($rows as $row) {
            $name = (string) ($row['client_name'] ?? '');

            if ($name === '') {
                continue;
            }

            $orders = (int) $this->floatOrZero($row['orders_count'] ?? null);
            $gap = $this->nullableFloat($row['average_gap_days'] ?? null);
            $silent = (int) $this->floatOrZero($row['silent_days'] ?? null);

            $customers[] = [
                'customer' => $name,
                'orders' => $orders,
                'amount' => Metrics::round($this->floatOrZero($row['order_amount'] ?? null), 2),
                'average_order' => $orders > 0
                    ? Metrics::round($this->floatOrZero($row['order_amount'] ?? null) / $orders, 2)
                    : null,
                'first_order' => (string) ($row['first_order'] ?? ''),
                'last_order' => (string) ($row['last_order'] ?? ''),
                'average_gap_days' => $gap === null ? null : Metrics::round($gap, 1),
                'silent_days' => $silent,
                'returned' => $orders > 1,
                'churned' => $this->hasChurned($orders, $gap, $silent),
            ];
        }

        return $customers;
    }

    /**
     * Молчит ли клиент дольше собственного ритма.
     */
    private function hasChurned(int $orders, ?float $gap, int $silentDays): bool
    {
        if ($orders < self::MIN_ORDERS_FOR_RHYTHM || $gap === null || $gap <= 0.0) {
            return false;
        }

        return $silentDays > $gap * self::CHURN_RHYTHM_FACTOR;
    }

    /**
     * @param  array{start: string, end: string, label: string, days: int}  $period
     */
    private function ordersScope(array $period): string
    {
        return sprintf(
            "created_at >= toDateTime('%s 00:00:00') AND created_at <= toDateTime('%s 23:59:59')",
            SqlEscaper::date($period['start']),
            SqlEscaper::date($period['end']),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $customers
     * @return array<string, float|int|null>
     */
    private function summary(array $customers): array
    {
        $total = count($customers);
        $returned = count(array_filter($customers, static fn (array $c): bool => $c['returned'] === true));
        $churned = count(array_filter($customers, static fn (array $c): bool => $c['churned'] === true));
        $amount = array_sum(array_map(static fn (array $c): float => (float) $c['amount'], $customers));
        $orders = array_sum(array_map(static fn (array $c): int => (int) $c['orders'], $customers));

        $gaps = array_values(array_filter(array_map(
            static fn (array $c): ?float => $c['average_gap_days'] === null ? null : (float) $c['average_gap_days'],
            $customers,
        )));

        return [
            'total' => $total,
            'returned' => $returned,
            'returned_share_percent' => Metrics::share((float) $returned, (float) $total),
            'churned' => $churned,
            'churned_share_percent' => Metrics::share((float) $churned, (float) $total),
            'orders' => $orders,
            'amount' => Metrics::round($amount, 2),
            'revenue_per_customer' => $total > 0 ? Metrics::round($amount / $total, 2) : null,
            'orders_per_customer' => $total > 0 ? Metrics::round($orders / $total, 2) : null,
            'median_gap_days' => $gaps === [] ? null : Metrics::round($this->median($gaps), 1),
        ];
    }

    /**
     * Медиана промежутков.
     *
     * Не среднее: один клиент с трёхлетним перерывом сдвинул бы среднее так,
     * что «обычный промежуток» перестал бы описывать хоть кого-нибудь.
     *
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /**
     * @param  list<array<string, mixed>>  $customers
     * @return list<array<string, mixed>>
     */
    private function listFor(string $action, array $customers): array
    {
        if ($action === 'churn') {
            $churned = array_values(array_filter($customers, static fn (array $c): bool => $c['churned'] === true));

            // Ушедшие сортируются по деньгам: возвращать начинают с тех,
            // чей уход дороже стоит.
            usort($churned, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

            return $churned;
        }

        return $customers;
    }

    /**
     * @param  array<string, float|int|null>  $summary
     */
    private function conclusion(string $action, array $summary): string
    {
        $parts = ['Речь о клиентах ЗАКАЗОВ: в розничном чеке покупателя нет вовсе.'];

        $parts[] = sprintf(
            'Клиентов за период: %d, заказов %d. На клиента в среднем %s заказов и %s ₽ выручки '
                .'ЗА ВЕСЬ ПЕРИОД — это не средний чек.',
            $summary['total'],
            $summary['orders'],
            $summary['orders_per_customer'] ?? 'н/д',
            number_format((float) ($summary['revenue_per_customer'] ?? 0), 2, ',', ' '),
        );

        $parts[] = sprintf(
            'Заказывали повторно %d из %d (%s%%).',
            $summary['returned'],
            $summary['total'],
            $summary['returned_share_percent'] ?? 'н/д',
        );

        if ((int) $summary['churned'] > 0) {
            // Оставшаяся доля названа готовым числом, а не оставлена
            // на вычитание. Модель это вычитание делала — и путала, что
            // именно вычла: живой ответ звучал «удержание составляет 87,33%
            // (осталось 114 из 900)», хотя 114 — это как раз ушедшие.
            // Число из головы модели и слово не о том — та же ошибка,
            // от которой числа берут из инструмента.
            $parts[] = sprintf(
                'Перестали заказывать %d (%s%%) — молчат дольше собственного обычного промежутка. '
                    .'Продолжают заказывать остальные %d (%s%%) — это и есть удержание. '
                    .'Начинать возвращать стоит с тех, чей уход дороже стоит.',
                $summary['churned'],
                $summary['churned_share_percent'] ?? 'н/д',
                (int) $summary['total'] - (int) $summary['churned'],
                Metrics::share(
                    (float) ((int) $summary['total'] - (int) $summary['churned']),
                    (float) $summary['total'],
                ),
            );
        } elseif ($action === 'churn') {
            $parts[] = 'Ушедших по этому правилу нет: все клиенты укладываются в свой обычный ритм.';
        }

        $parts[] = 'ВАЖНО: клиент известен только в заказах. На покупателей магазина эти числа '
            .'не переносятся — в розничном чеке покупателя нет вовсе.';

        return implode(' ', $parts);
    }
}
