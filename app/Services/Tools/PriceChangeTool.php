<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Contracts\RequiresGroundedText;
use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\SqlEscaper;

/**
 * Что подорожало и что подешевело.
 *
 * Отдельной истории цен в витрине нет: номенклатура хранит цену текущую,
 * одним значением. Но продажи хранят выручку и количество по каждой
 * позиции за каждый день, и частное от их деления — это фактическая
 * цена продажи. Сравнение этой величины между двумя соседними периодами
 * и есть ответ на вопрос «что подорожало».
 *
 * Разницу считает инструмент, а не модель. Это не придирка к разделению
 * обязанностей: проверка происхождения чисел блокирует любое значение,
 * которого нет в выдаче инструментов, и вычтенная моделью разность
 * ответ бы обрушила. Здесь обе цены и разность приходят посчитанными.
 *
 * Что инструмент НЕ утверждает: он не говорит, что продавец поднял
 * ценник. Средняя цена продажи растёт и от смены структуры продаж внутри
 * позиции — скидка кончилась, крупная фасовка стала уходить чаще. Это
 * измерение, а не объяснение, и ответ обязан так и говорить.
 */
final class PriceChangeTool extends AnalyticsBaseTool implements RequiresGroundedText
{
    /**
     * Сколько позиций показать с каждой стороны.
     */
    private const DEFAULT_TOP = 10;

    private const MAX_TOP = 50;

    /**
     * Порог значимости: позиция, проданная считаными штуками, даёт среднюю
     * цену, которая скачет от одной покупки. Такие строки в ответ не идут —
     * иначе перечень подорожавшего заполняется случайностями.
     */
    private const MIN_QUANTITY = 20;

    /**
     * @return list<string>
     */
    public function groundedTextArguments(): array
    {
        return ['category', 'warehouse'];
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'analyze_price_change',
            description: 'Что подорожало и что подешевело: сравнивает фактическую цену продажи '
                .'(выручка ÷ количество) за период с ценой за предыдущий период такой же длины '
                .'и возвращает позиции с наибольшим ростом и наибольшим падением. Отвечает на '
                .'вопросы «что подорожало», «что подешевело», «как изменились цены», «где выросли '
                .'цены». Обе цены и разность приходят посчитанными — не вычисляй их сам. ВАЖНО: '
                .'это измерение, а не объяснение: средняя цена продажи растёт и от смены структуры '
                .'продаж внутри позиции, не только от нового ценника.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'category' => [
                        'type' => 'string',
                        'description' => 'Ограничить одной категорией. Точное название — через describe_data.',
                    ],
                    'warehouse' => [
                        'type' => 'string',
                        'description' => 'Ограничить одним магазином. Точное название — через describe_data.',
                    ],
                    'period' => ['type' => 'string', 'description' => 'Период. По умолчанию last_30_days.'],
                    'period_start' => ['type' => 'string', 'description' => 'Начало периода, ГГГГ-ММ-ДД.'],
                    'period_end' => ['type' => 'string', 'description' => 'Конец периода, ГГГГ-ММ-ДД.'],
                    'direction' => [
                        'type' => 'string',
                        'description' => 'Что показать: up — подорожавшее, down — подешевевшее, both — и то и другое.',
                        'enum' => ['up', 'down', 'both'],
                    ],
                    'min_change_percent' => [
                        'type' => 'number',
                        'description' => 'Порог изменения цены в процентах: «подорожало больше чем на 20%». '
                            .'Число позиций, изменившихся сильнее порога, приходит готовым в threshold.',
                        'minimum' => 0,
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько позиций с каждой стороны (по умолчанию '.self::DEFAULT_TOP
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

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments): array {
            $period = $this->periodOf($arguments);
            $previous = $this->previousPeriod($period);

            $limit = max(1, min((int) ($arguments['limit'] ?? self::DEFAULT_TOP), self::MAX_TOP));
            $direction = in_array($arguments['direction'] ?? 'both', ['up', 'down', 'both'], true)
                ? (string) ($arguments['direction'] ?? 'both')
                : 'both';

            $where = $this->conditions($arguments);

            $now = $this->pricesFor($period, $where);
            $before = $this->pricesFor($previous, $where);

            // Позиция обязана продаваться в обоих периодах: иначе «подорожало»
            // означало бы «появилось», а это другой ответ на другой вопрос.
            $changes = [];

            foreach ($now as $sku => $current) {
                if (! isset($before[$sku])) {
                    continue;
                }

                $was = $before[$sku]['price'];

                if ($was <= 0.0) {
                    continue;
                }

                $changes[] = [
                    'sku' => $sku,
                    'product_name' => $current['name'],
                    'price_before' => Metrics::round($was, 2),
                    'price_now' => Metrics::round($current['price'], 2),
                    'price_change' => Metrics::round($current['price'] - $was, 2),
                    'price_change_percent' => Metrics::round(100 * ($current['price'] - $was) / $was, 2),
                    'quantity_now' => Metrics::round($current['quantity'], 2),
                ];
            }

            usort($changes, static fn (array $a, array $b): int => $b['price_change_percent'] <=> $a['price_change_percent']);

            $risen = array_slice($changes, 0, $limit);
            $fallen = array_slice(array_reverse($changes), 0, $limit);

            // «Сколько товаров подорожало» — это число, а не самый подорожавший: оба счёта готовы заранее.
            $rose = count(array_filter($changes, static fn (array $change): bool => $change['price_change_percent'] > 0));
            $dropped = count(array_filter($changes, static fn (array $change): bool => $change['price_change_percent'] < 0));

            $data = [
                'compared' => count($changes),
                'risen_count' => $rose,
                'fallen_count' => $dropped,
                'unchanged_count' => count($changes) - $rose - $dropped,
                'period' => ['start' => $period['start'], 'end' => $period['end'], 'label' => $period['label']],
                'previous_period' => [
                    'start' => $previous['start'],
                    'end' => $previous['end'],
                    'label' => $previous['label'],
                ],
                'min_quantity' => self::MIN_QUANTITY,
                'caveat' => 'Это фактическая цена продажи (выручка ÷ количество), а не ценник. '
                    .'Она меняется и от структуры продаж внутри позиции — например, когда '
                    .'кончилась скидка или чаще стала уходить крупная фасовка.',
            ];

            $minChange = is_numeric($arguments['min_change_percent'] ?? null) ? max(0.0, (float) $arguments['min_change_percent']) : null;
            $thresholdSentence = '';

            if ($minChange !== null) {
                $overRisen = count(array_filter($changes, static fn (array $change): bool => $change['price_change_percent'] > $minChange));
                $overFallen = count(array_filter($changes, static fn (array $change): bool => $change['price_change_percent'] < -$minChange));
                $data['threshold'] = ['min_change_percent' => $minChange, 'risen_count' => $overRisen, 'fallen_count' => $overFallen];

                $label = rtrim(rtrim(number_format($minChange, 2, ',', ' '), '0'), ',');
                $thresholdSentence = sprintf(
                    'Подорожало больше чем на %s%%: %d позиций, подешевело больше чем на %s%%: %d (из %d сравнённых). ',
                    $label,
                    $overRisen,
                    $label,
                    $overFallen,
                    count($changes),
                );
            }

            if ($direction !== 'down') {
                $data['risen'] = $risen;
            }

            if ($direction !== 'up') {
                $data['fallen'] = $fallen;
            }

            if ($changes === []) {
                $data['conclusion'] = sprintf(
                    'Ни одной позиции, продававшейся не менее %d раз в обоих периодах, не нашлось — '
                        .'сравнивать нечего.',
                    self::MIN_QUANTITY,
                );

                return $this->success($data + $this->sourceMeta($period), $data['conclusion']);
            }

            $data['conclusion'] = $thresholdSentence.sprintf(
                'Сравнено %d позиций: подорожало %d, подешевело %d, без изменения %d. Сильнее всего подорожала «%s»: %s → %s ₽ (%+.2f%%). '
                    .'Сильнее всего подешевела «%s»: %s → %s ₽ (%+.2f%%).',
                count($changes),
                $rose,
                $dropped,
                count($changes) - $rose - $dropped,
                $risen[0]['product_name'],
                $risen[0]['price_before'],
                $risen[0]['price_now'],
                $risen[0]['price_change_percent'],
                $fallen[0]['product_name'],
                $fallen[0]['price_before'],
                $fallen[0]['price_now'],
                $fallen[0]['price_change_percent'],
            );

            return $this->success($data + $this->sourceMeta($period), $data['conclusion']);
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function periodOf(array $arguments): array
    {
        $explicit = ($arguments['period'] ?? null) !== null
            || ($arguments['period_start'] ?? null) !== null
            || ($arguments['period_end'] ?? null) !== null;

        return $explicit ? $this->resolvePeriod($arguments) : $this->periods->resolve('last_30_days');
    }

    /**
     * Предыдущий отрезок такой же длины, вплотную к началу текущего.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function previousPeriod(array $period): array
    {
        $previous = PeriodResolver::previousRange($period['start'], $period['end']);

        return [
            'start' => $previous['start'],
            'end' => $previous['end'],
            'label' => 'предыдущий период',
            'days' => (int) (new \DateTimeImmutable($previous['start']))->diff(new \DateTimeImmutable($previous['end']))->days + 1,
        ];
    }

    /**
     * Дополнительные условия отбора — категория и магазин.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function conditions(array $arguments): string
    {
        $where = '';

        $category = $this->stringOrNull($arguments['category'] ?? null);

        if ($category !== null) {
            $where .= ' AND category = '.SqlEscaper::literal($category);
        }

        if (($warehouseCondition = $this->warehouseCondition($arguments)) !== null) {
            $where .= ' AND '.$warehouseCondition;
        }

        return $where;
    }

    /**
     * Фактическая цена продажи по каждой позиции за период.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $period
     * @return array<string, array{name: string, price: float, quantity: float}>
     */
    private function pricesFor(array $period, string $where): array
    {
        $sql = sprintf(
            'SELECT sku, any(product_name) AS title, sum(revenue) AS sold_revenue, '
                .'sum(quantity) AS sold_quantity '
                .'FROM %s WHERE date >= %s AND date <= %s%s '
                .'GROUP BY sku HAVING sum(quantity) >= %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            SqlEscaper::literal($period['start']),
            SqlEscaper::literal($period['end']),
            $where,
            self::MIN_QUANTITY,
        );

        $prices = [];

        foreach ($this->fetch($sql) as $row) {
            // Цена — частное двух сумм: округлять их до копеек нельзя, весовой товар (килограммы с тремя знаками) сдвигает цену.
            $quantity = is_numeric($row['sold_quantity'] ?? null) ? (float) $row['sold_quantity'] : 0.0;

            if ($quantity <= 0.0) {
                continue;
            }

            $revenue = is_numeric($row['sold_revenue'] ?? null) ? (float) $row['sold_revenue'] : 0.0;

            $prices[(string) $row['sku']] = [
                'name' => (string) ($row['title'] ?? ''),
                'price' => $revenue / $quantity,
                'quantity' => $quantity,
            ];
        }

        return $prices;
    }
}
