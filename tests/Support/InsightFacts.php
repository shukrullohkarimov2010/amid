<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Выдуманная витрина продаж для проверки движка причин: строки «день × магазин × категория × товар» с шумом.
 *
 * Шум устроен так, как в настоящих продажах: у магазина свой размер, у дня недели свой вес (понедельник слабее субботы),
 * у каждого дня общий «погодный» сдвиг, у магазина в день свой сдвиг, у ячейки — свой. Цена позиции постоянна, поэтому
 * выручка = количество × цена, и без вмешательства «эффект цены» равен нулю. Названия выдуманы; семя делает набор
 * воспроизводимым: двадцать семян — двадцать разных шумов с одним и тем же устройством.
 *
 * Причины внедряются отдельными методами и затрагивают только названный отрезок дней: тест называет, что внёс, и
 * проверяет, что движок это нашёл и назвал так же.
 */
final class InsightFacts
{
    private const WEEKDAY_WEIGHT = [1 => 0.85, 2 => 0.9, 3 => 0.95, 4 => 1.0, 5 => 1.15, 6 => 1.35, 7 => 1.2];

    /** @var list<array{date: string, store: string, category: string, item: string, revenue: float, quantity: float}> */
    public array $rows = [];

    /**
     * @return list<string>
     */
    public static function storeNames(int $count): array
    {
        $names = [];

        for ($number = 1; $number <= $count; $number++) {
            $names[] = sprintf('Точка %02d', $number);
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function categoryNames(int $count): array
    {
        $names = [];

        for ($number = 1; $number <= $count; $number++) {
            $names[] = 'Группа '.chr(64 + $number);
        }

        return $names;
    }

    /**
     * @param  float  $storeNoise  разброс сдвига «магазин в день»
     * @param  float  $cellNoise  разброс сдвига ячейки «магазин × товар в день»
     * @param  float  $dayNoise  разброс общего сдвига дня
     */
    public static function generate(
        int $seed,
        string $from,
        string $to,
        int $stores = 12,
        int $categories = 6,
        int $itemsPerCategory = 4,
        float $storeNoise = 0.05,
        float $cellNoise = 0.10,
        float $dayNoise = 0.03,
    ): self {
        mt_srand($seed);

        $facts = new self;
        $storeNames = self::storeNames($stores);
        $categoryNames = self::categoryNames($categories);

        $size = [];
        $quantityBase = [];
        $price = [];

        foreach ($storeNames as $store) {
            $size[$store] = 0.6 + mt_rand(0, 1000) / 1000;
        }

        foreach ($categoryNames as $categoryIndex => $category) {
            for ($item = 1; $item <= $itemsPerCategory; $item++) {
                $name = sprintf('Позиция %s%d', chr(65 + $categoryIndex), $item);
                $quantityBase[$category][$name] = 20 + mt_rand(0, 60);
                $price[$category][$name] = (float) (40 + mt_rand(0, 260));
            }
        }

        $day = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);

        while ($day <= $end) {
            $weekday = self::WEEKDAY_WEIGHT[(int) $day->format('N')];
            $dayShock = 1 + self::normal() * $dayNoise;

            foreach ($storeNames as $store) {
                $storeShock = 1 + self::normal() * $storeNoise;

                foreach ($quantityBase as $category => $items) {
                    foreach ($items as $item => $base) {
                        $quantity = max(0.0, $base * $size[$store] * $weekday * $dayShock * $storeShock * (1 + self::normal() * $cellNoise));

                        $facts->rows[] = [
                            'date' => $day->format('Y-m-d'),
                            'store' => $store,
                            'category' => $category,
                            'item' => $item,
                            'revenue' => round($quantity * $price[$category][$item], 2),
                            'quantity' => round($quantity, 3),
                        ];
                    }
                }
            }

            $day = $day->modify('+1 day');
        }

        return $facts;
    }

    /**
     * Внести падение (или рост): строки, подходящие под условие, за отрезок дней умножаются на коэффициент.
     *
     * @param  callable(array<string, mixed>): bool  $matches
     * @param  string  $field  `revenue`, `quantity` или `both`; только выручка — это изменение цены при том же объёме
     */
    public function scale(callable $matches, float $factor, string $from, string $to, string $field = 'both'): self
    {
        foreach ($this->rows as $index => $row) {
            if ($row['date'] < $from || $row['date'] > $to || ! $matches($row)) {
                continue;
            }

            if ($field === 'revenue' || $field === 'both') {
                $this->rows[$index]['revenue'] = round($row['revenue'] * $factor, 2);
            }

            if ($field === 'quantity' || $field === 'both') {
                $this->rows[$index]['quantity'] = round($row['quantity'] * $factor, 3);
            }
        }

        return $this;
    }

    public function scaleStore(string $store, float $factor, string $from, string $to, string $field = 'both'): self
    {
        return $this->scale(static fn (array $row): bool => $row['store'] === $store, $factor, $from, $to, $field);
    }

    public function scaleCategory(string $category, float $factor, string $from, string $to, string $field = 'both'): self
    {
        return $this->scale(static fn (array $row): bool => $row['category'] === $category, $factor, $from, $to, $field);
    }

    public function scaleAll(float $factor, string $from, string $to, string $field = 'both'): self
    {
        return $this->scale(static fn (): bool => true, $factor, $from, $to, $field);
    }

    /**
     * Магазин открылся в этот день: до него продаж не было.
     */
    public function openStore(string $store, string $firstDate): self
    {
        $this->rows = array_values(array_filter($this->rows, static fn (array $row): bool => $row['store'] !== $store || $row['date'] >= $firstDate));

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function firstDate(): string
    {
        return min(array_column($this->rows, 'date'));
    }

    public function lastDate(): string
    {
        return max(array_column($this->rows, 'date'));
    }

    /**
     * Нормальная величина (Бокс — Мюллер) из того же генератора, что и остальной шум: семя определяет всё.
     */
    private static function normal(): float
    {
        $first = max(1e-9, mt_rand(1, 1_000_000) / 1_000_001);
        $second = mt_rand(0, 1_000_000) / 1_000_001;

        return sqrt(-2 * log($first)) * cos(2 * M_PI * $second);
    }
}
