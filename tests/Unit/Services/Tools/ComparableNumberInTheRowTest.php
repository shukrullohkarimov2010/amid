<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\DTO\Analytics\PivotSpec;
use App\Services\Tools\PivotQueryTool;
use ReflectionClass;
use Tests\TestCase;

/**
 * Сравнимое число обязано стоять в строке.
 *
 * Строки разреза по дням недели сложены из разного числа дней: за 1–13
 * августа суббот две, а пятница одна. Их итоги между собой несопоставимы,
 * и вывод инструмента об этом предупреждает, называя оба края в пересчёте
 * на день.
 *
 * Живой прогон показал, что предупреждения мало. Модель взяла МАКСИМУМ
 * из строки (суббота, 9 726 544,80 ₽ за два дня), а МИНИМУМ — из вывода
 * (вторник, 2 648 588,92 ₽ в день) и поставила их рядом как сравнение.
 * Оба числа настоящие, происхождение у обоих честное, рубеж проверки
 * такую пару пропускает — а сопоставлять их нельзя: у них разная база.
 *
 * Пока сравнимое число живёт только в тексте вывода, а несравнимое — в
 * строках, подмена будет повторяться. Здесь проверяется, что пересчёт
 * на день стоит отдельным полем каждой строки.
 */
final class ComparableNumberInTheRowTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $measures
     * @return list<array<string, mixed>>
     */
    private function withPerDay(array $rows, array $measures): array
    {
        // Инструмент берётся из контейнера: у него пять зависимостей,
        // и собирать их здесь значило бы повторять сборку приложения.
        $tool = app(PivotQueryTool::class);

        $spec = new PivotSpec(
            table: 'sales',
            measures: $measures,
            dimensions: ['weekday'],
            filters: [],
            period: null,
            orderBy: $measures[0],
            orderDirection: 'desc',
            limit: 20,
        );

        $method = (new ReflectionClass($tool))->getMethod('withPerDay');
        $method->setAccessible(true);

        /** @var list<array<string, mixed>> */
        return $method->invoke($tool, $rows, $spec);
    }

    public function test_unequal_days_add_a_per_day_value_to_every_row(): void
    {
        $rows = $this->withPerDay([
            ['weekday' => 'Суббота', 'revenue' => 9726544.80, 'days_count' => 2],
            ['weekday' => 'Пятница', 'revenue' => 4555554.06, 'days_count' => 1],
            ['weekday' => 'Вторник', 'revenue' => 5297177.84, 'days_count' => 2],
        ], ['revenue']);

        $this->assertSame(4863272.4, $rows[0]['revenue_per_day']);
        $this->assertSame(4555554.06, $rows[1]['revenue_per_day']);
        $this->assertSame(2648588.92, $rows[2]['revenue_per_day']);

        // Итог строки никуда не делся: он верен сам по себе и нужен,
        // когда спрашивают именно сумму за период.
        $this->assertSame(9726544.80, $rows[0]['revenue']);
    }

    /**
     * Пятница с одним днём — не худший день недели.
     *
     * Ровно этот вывод делал ответ до правки: наименьший итог принадлежал
     * строке, в которой дней вдвое меньше. В пересчёте на день пятница
     * оказывается второй сверху, а не последней.
     */
    public function test_the_smallest_total_is_not_the_smallest_per_day(): void
    {
        $rows = $this->withPerDay([
            ['weekday' => 'Суббота', 'revenue' => 9726544.80, 'days_count' => 2],
            ['weekday' => 'Вторник', 'revenue' => 5297177.84, 'days_count' => 2],
            ['weekday' => 'Пятница', 'revenue' => 4555554.06, 'days_count' => 1],
        ], ['revenue']);

        $totals = array_column($rows, 'revenue', 'weekday');
        $perDay = array_column($rows, 'revenue_per_day', 'weekday');

        asort($totals);
        asort($perDay);

        $this->assertSame('Пятница', array_key_first($totals));
        $this->assertSame('Вторник', array_key_first($perDay));
    }

    /** Равное число дней пересчёта не требует: строки и так сопоставимы. */
    public function test_equal_days_leave_the_rows_alone(): void
    {
        $rows = $this->withPerDay([
            ['weekday' => 'Суббота', 'revenue' => 9726544.80, 'days_count' => 2],
            ['weekday' => 'Вторник', 'revenue' => 5297177.84, 'days_count' => 2],
        ], ['revenue']);

        $this->assertArrayNotHasKey('revenue_per_day', $rows[0]);
        $this->assertArrayNotHasKey('revenue_per_day', $rows[1]);
    }

    /**
     * Делится только то, что складывается.
     *
     * Средний чек за два дня — не удвоенный средний чек за день, и деление
     * его на число дней дало бы величину, которой не существует.
     */
    public function test_a_non_additive_measure_is_not_divided(): void
    {
        $rows = $this->withPerDay([
            ['weekday' => 'Суббота', 'average_check' => 3725.14, 'days_count' => 2],
            ['weekday' => 'Пятница', 'average_check' => 3268.15, 'days_count' => 1],
        ], ['average_check']);

        $this->assertArrayNotHasKey('average_check_per_day', $rows[0]);
        $this->assertArrayNotHasKey('average_check_per_day', $rows[1]);
    }
}
