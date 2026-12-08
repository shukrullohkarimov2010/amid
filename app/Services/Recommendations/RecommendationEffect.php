<?php

declare(strict_types=1);

namespace App\Services\Recommendations;

use App\Models\Recommendation;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\ShortfallQuery;
use App\Services\Data\ClickHouseService;

/**
 * Что стало с рекомендацией: замер по витрине, а не по памяти.
 *
 * Замер устроен как сравнение двух ОДИНАКОВЫХ по длине окон вокруг границы
 * знания рекомендации: столько же дней до неё и столько же после. Иначе
 * сравнивать нечего — недобор за девяносто дней и за три недели отличаются
 * втрое просто потому, что дней разное количество, и любая рекомендация
 * выглядела бы блестяще сработавшей.
 *
 * Считается тем же ShortfallQuery, которым считалась сама рекомендация.
 * Вторая копия формулы показывала бы разницу метода вместо разницы продаж.
 *
 * И главное ограничение, которое обязано звучать в каждом выводе: это
 * ИЗМЕНЕНИЕ, а не доказанная причина. Недобор мог сократиться оттого, что
 * товар довезли, а мог — оттого, что рядом закрылся конкурент или начался
 * сезон. Витрина различить это не может, и утверждать причину здесь значило
 * бы приписывать агенту заслугу, которой в данных нет.
 */
final class RecommendationEffect
{
    /**
     * Раньше этого срока мерить нечего.
     *
     * Две недели — не круглое число, а минимум, на котором недельный ритм
     * торговли перестаёт определять результат: окно короче захватывает
     * разное количество выходных до и после границы.
     */
    public const MIN_ELAPSED_DAYS = 14;

    /**
     * Длиннее этого окна замер перестаёт относиться к рекомендации.
     *
     * За полгода в магазине меняется ассортимент, цены и сезон, и разница
     * недобора будет про что угодно, только не про совет «довезти».
     */
    private const MAX_WINDOW_DAYS = 90;

    /** Изменение меньше этого считается шумом, а не результатом. */
    private const MATERIAL_CHANGE_PERCENT = 20.0;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly DataFreshnessProbe $freshness,
    ) {}

    /**
     * Последняя дата, по которую есть продажи.
     *
     * Всё меряется относительно неё, а не относительно календаря: витрина
     * наполняется выгрузкой из 1С и отстаёт, и «прошло три недели» по
     * календарю может означать «в данных прошло четыре дня».
     */
    public function lastDataDate(): ?string
    {
        $date = $this->freshness->probe()['sales_last_date'] ?? null;

        return is_string($date) && $date !== '' ? substr($date, 0, 10) : null;
    }

    /**
     * Померить, что стало с каждой рекомендацией.
     *
     * @param  list<Recommendation>  $recommendations
     * @return list<array<string, mixed>>
     */
    public function measure(array $recommendations, ?string $lastDataDate = null): array
    {
        $lastDataDate ??= $this->lastDataDate();

        if ($recommendations === [] || $lastDataDate === null) {
            return [];
        }

        // Рекомендации одного ответа делят границу знания, а значит и оба
        // окна замера. Группировка по ней превращает десять пар в два
        // запроса вместо двадцати.
        $groups = [];

        foreach ($recommendations as $recommendation) {
            $groups[$this->dateOf($recommendation->period_end)][] = $recommendation;
        }

        $measured = [];

        foreach ($groups as $anchor => $group) {
            foreach ($this->measureGroup((string) $anchor, $group, $lastDataDate) as $row) {
                $measured[] = $row;
            }
        }

        // Сверху то, где изменение крупнее в деньгах — независимо от знака:
        // выросший недобор так же важен, как закрытый.
        usort(
            $measured,
            static fn (array $a, array $b): int => abs((float) ($b['change'] ?? 0)) <=> abs((float) ($a['change'] ?? 0)),
        );

        return $measured;
    }

    /**
     * @param  list<Recommendation>  $group
     * @return list<array<string, mixed>>
     */
    private function measureGroup(string $anchor, array $group, string $lastDataDate): array
    {
        $elapsed = $this->daysBetween($anchor, $lastDataDate);
        $window = min($elapsed, self::MAX_WINDOW_DAYS);

        if ($window < self::MIN_ELAPSED_DAYS) {
            return array_map(
                fn (Recommendation $recommendation): array => $this->tooEarly($recommendation, $elapsed),
                $group,
            );
        }

        $pairs = array_values(array_map(
            static fn (Recommendation $recommendation): array => [
                'product_name' => $recommendation->product_name,
                'warehouse' => $recommendation->warehouse,
            ],
            $group,
        ));

        $before = [
            'start' => $this->shift($anchor, -$window + 1),
            'end' => $anchor,
        ];

        // Окно «после» начинается со следующего дня: сам день границы уже
        // учтён в «до», и класть его в оба окна значило бы считать одни
        // и те же продажи дважды.
        $after = [
            'start' => $this->shift($anchor, 1),
            'end' => $this->shift($anchor, $window),
        ];

        $query = new ShortfallQuery($this->schema);

        $beforeRows = $this->fetchPairs($query->forPairs($before, $pairs));
        $afterRows = $this->fetchPairs($query->forPairs($after, $pairs));

        $rows = [];

        foreach ($group as $recommendation) {
            $key = $recommendation->pairKey();

            $rows[] = $this->compare(
                $recommendation,
                $beforeRows[$key] ?? null,
                $afterRows[$key] ?? null,
                $before,
                $after,
                $window,
                $elapsed,
            );
        }

        return $rows;
    }

    /**
     * @param  array{shortfall: float, fact: float}|null  $before
     * @param  array{shortfall: float, fact: float}|null  $after
     * @param  array{start: string, end: string}  $beforeWindow
     * @param  array{start: string, end: string}  $afterWindow
     * @return array<string, mixed>
     */
    private function compare(
        Recommendation $recommendation,
        ?array $before,
        ?array $after,
        array $beforeWindow,
        array $afterWindow,
        int $window,
        int $elapsed,
    ): array {
        $before = $this->readable($before);
        $after = $this->readable($after);

        $verdict = $this->verdict($before, $after);

        return $this->base($recommendation, $elapsed) + [
            'measured' => true,
            'window_days' => $window,
            'before' => $beforeWindow + ($before ?? ['shortfall' => null, 'above_expectation' => null, 'fact' => null]),
            'after' => $afterWindow + ($after ?? ['shortfall' => null, 'above_expectation' => null, 'fact' => null]),
            'change' => $verdict['change'],
            'change_percent' => $verdict['change_percent'],
            'verdict' => $verdict['verdict'],
        ];
    }

    /**
     * Недобор, пригодный для чтения: ниже нуля он не бывает.
     *
     * Разность «ожидание минус факт» уходит в минус, когда пара продала
     * больше ожидаемого, и в таком виде она попадала в ответ как «недобор
     * −77 196 ₽» — фраза, которую нельзя понять правильно. Ниже нуля
     * недобора просто нет, а превышение ожидания — отдельная величина
     * и называется отдельно.
     *
     * @param  array{shortfall: float, fact: float}|null  $window
     * @return array{shortfall: float, above_expectation: float, fact: float}|null
     */
    private function readable(?array $window): ?array
    {
        if ($window === null) {
            return null;
        }

        return [
            'shortfall' => max(0.0, Metrics::round($window['shortfall'], 2)),
            'above_expectation' => max(0.0, Metrics::round(-$window['shortfall'], 2)),
            'fact' => $window['fact'],
        ];
    }

    /**
     * Приговор по двум числам — и только по ним.
     *
     * @param  array{shortfall: float, above_expectation: float, fact: float}|null  $before
     * @param  array{shortfall: float, above_expectation: float, fact: float}|null  $after
     * @return array{change: float|null, change_percent: float|null, verdict: string}
     */
    private function verdict(?array $before, ?array $after): array
    {
        if ($before === null) {
            return [
                'change' => null,
                'change_percent' => null,
                'verdict' => 'сравнить не с чем: до рекомендации продаж по этой паре в витрине нет',
            ];
        }

        if ($after === null) {
            // Строки нет — значит, за всё окно после не было ни одной
            // продажи. Недобор при этом равен всему ожиданию, но само
            // ожидание без строки не посчитано, и подставлять сюда число
            // нельзя: «продаж не стало» — это факт, а размер недобора — нет.
            return [
                'change' => null,
                'change_percent' => null,
                'verdict' => 'продаж по этой паре после рекомендации не было',
            ];
        }

        $change = Metrics::delta($after['shortfall'], $before['shortfall']);
        $percent = Metrics::growth($after['shortfall'], $before['shortfall']);

        if ($before['shortfall'] <= 0.0 && $after['shortfall'] <= 0.0) {
            return [
                'change' => 0.0,
                'change_percent' => null,
                'verdict' => 'недобора не было ни до, ни после',
            ];
        }

        if ($after['shortfall'] <= 0.0) {
            return ['change' => $change, 'change_percent' => $percent, 'verdict' => 'недобор закрылся'];
        }

        // Роста «с нуля» в процентах не бывает, и подставлять сюда сотни
        // процентов нельзя: до рекомендации недобора не было вовсе.
        if ($before['shortfall'] <= 0.0) {
            return ['change' => $change, 'change_percent' => null, 'verdict' => 'недобор появился'];
        }

        if ($percent === null) {
            return ['change' => $change, 'change_percent' => null, 'verdict' => 'без заметных изменений'];
        }

        if ($percent <= -self::MATERIAL_CHANGE_PERCENT) {
            return ['change' => $change, 'change_percent' => $percent, 'verdict' => 'недобор сократился'];
        }

        if ($percent >= self::MATERIAL_CHANGE_PERCENT) {
            return ['change' => $change, 'change_percent' => $percent, 'verdict' => 'недобор вырос'];
        }

        return ['change' => $change, 'change_percent' => $percent, 'verdict' => 'без заметных изменений'];
    }

    /**
     * @return array<string, mixed>
     */
    private function tooEarly(Recommendation $recommendation, int $elapsed): array
    {
        return $this->base($recommendation, $elapsed) + [
            'measured' => false,
            'window_days' => 0,
            'before' => null,
            'after' => null,
            'change' => null,
            'change_percent' => null,
            'verdict' => sprintf(
                'рано мерить: в данных прошло %d дн. из %d необходимых',
                $elapsed,
                self::MIN_ELAPSED_DAYS,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function base(Recommendation $recommendation, int $elapsed): array
    {
        return [
            'product_name' => $recommendation->product_name,
            'sku' => $recommendation->sku,
            'category' => $recommendation->category,
            'warehouse' => $recommendation->warehouse,
            'cause' => $recommendation->cause,
            'action' => $recommendation->action,
            'recommended_on' => $recommendation->created_at?->toDateString(),
            'recommended_period' => [
                'start' => $this->dateOf($recommendation->period_start),
                'end' => $this->dateOf($recommendation->period_end),
            ],
            'shortfall_at_recommendation' => $recommendation->shortfall,
            'days_since' => $elapsed,
        ];
    }

    /**
     * Недобор названных пар за окно, разложенный по ключу пары.
     *
     * @return array<string, array{shortfall: float, fact: float}>
     */
    private function fetchPairs(string $sql): array
    {
        $byPair = [];

        foreach ($this->clickHouse->readQuery($sql) as $row) {
            $name = $row['product_name'] ?? null;
            $warehouse = $row['warehouse'] ?? null;

            if (! is_string($name) || ! is_string($warehouse)) {
                continue;
            }

            $byPair[$name.'|'.$warehouse] = [
                'shortfall' => (float) ($row['shortfall'] ?? 0),
                'fact' => (float) ($row['fact_total'] ?? 0),
            ];
        }

        return $byPair;
    }

    private function dateOf(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    private function shift(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))
            ->modify(sprintf('%+d days', $days))
            ->format('Y-m-d');
    }

    private function daysBetween(string $from, string $to): int
    {
        $difference = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to));

        return $difference->invert === 1 ? 0 : (int) $difference->days;
    }
}
