<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\GrowthReserveSummary;
use PHPUnit\Framework\TestCase;

/**
 * Сводка резервов роста.
 *
 * Существует потому, что модель на девять миллиардов параметров называет
 * из трёх посчитанных резервов один — тот, чей результат пришёл последним.
 * Проверять здесь нужно две вещи: что числа берутся из результата
 * инструмента без пересчёта и что сводка не появляется там, где считать
 * нечего.
 */
class GrowthReserveSummaryTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function call(string $name, array $data): ToolCall
    {
        return new ToolCall('c', $name, [], ['success' => true, 'data' => $data]);
    }

    /**
     * @return array<int, ToolCall>
     */
    private function threeReserves(): array
    {
        return [
            $this->call('run_pivot_query', ['rows' => [
                ['warehouse' => 'Гипермаркет Север', 'revenue' => 39505556.15],
                ['warehouse' => 'Гипермаркет Юг', 'revenue' => 25000000.0],
                ['warehouse' => 'Гипермаркет Краснодар', 'revenue' => 19050628.30],
            ]]),
            $this->call('inventory_analytics', ['totals' => [
                'dead_stock_value' => 8630089.75,
                'dead_stock_positions' => 598,
                'dead_stock_share_percent' => 1.3,
            ]]),
            $this->call('abc_xyz_analysis', ['group_summary' => [
                'AY' => ['count' => 32, 'share_percent' => 4.2],
                'AZ' => ['count' => 1460, 'share_percent' => 75.79],
                'CZ' => ['count' => 5234, 'share_percent' => 5.0],
            ]]),
        ];
    }

    public function test_it_names_all_three_directions_with_numbers_from_the_tools(): void
    {
        $summary = (new GrowthReserveSummary)->build($this->threeReserves());

        $this->assertNotNull($summary);

        // Направления упорядочены по деньгам: первым идёт разрыв точек
        // (20 млн), последним — замороженный запас (8,6 млн).
        $this->assertMatchesRegularExpression('/1\.\s\*\*Отставание слабой точки/u', $summary);
        $this->assertStringContainsString('Первый шаг:', $summary);

        // Разрыв — единственная посчитанная здесь величина, и считается он
        // по двум значениям одной таблицы.
        $this->assertStringContainsString('20', $summary);
        $this->assertStringContainsString('Гипермаркет Север', $summary);
        $this->assertStringContainsString('Гипермаркет Краснодар', $summary);

        // Неликвид приходит готовым: 598 позиций на 8 630 089,75 ₽.
        $this->assertStringContainsString('598', $summary);
        $this->assertStringContainsString('630', $summary);

        // Группы складываются по первой букве: A = 32 + 1460.
        $this->assertStringContainsString('1', $summary);
        $this->assertStringContainsString('492', $summary);
        $this->assertStringContainsString('5', $summary);
        $this->assertStringContainsString('234', $summary);
    }

    /**
     * У каждого направления обязан быть объект: сумма без названия —
     * наблюдение, с названием — задача.
     */
    public function test_dead_stock_names_the_costliest_items(): void
    {
        $calls = $this->threeReserves();
        $calls[1] = $this->call('inventory_analytics', [
            'totals' => [
                'dead_stock_value' => 8630089.75,
                'dead_stock_positions' => 598,
                'dead_stock_share_percent' => 1.3,
            ],
            'items' => [
                ['product_name' => 'Бренди «Рислинг Хаус» 1 л', 'stock_value' => 328500.8, 'is_dead_stock' => true],
                ['product_name' => 'Набор ножей «Тепло Дома»', 'stock_value' => 282388.54, 'is_dead_stock' => true],
            ],
        ]);

        $summary = (new GrowthReserveSummary)->build($calls);

        $this->assertStringContainsString('Бренди «Рислинг Хаус» 1 л', (string) $summary);
        $this->assertStringContainsString('Набор ножей «Тепло Дома»', (string) $summary);
    }

    /**
     * Одно направление — это строка ответа, а не план: повторять её
     * отдельным блоком незачем.
     */
    public function test_a_single_reserve_produces_no_block(): void
    {
        $only = [$this->threeReserves()[1]];

        $this->assertNull((new GrowthReserveSummary)->build($only));
    }

    /**
     * Отказ инструмента не превращается в ноль: блок просто не строится
     * по этому резерву.
     */
    public function test_a_failed_tool_contributes_nothing(): void
    {
        $calls = $this->threeReserves();
        $calls[1] = new ToolCall('c', 'inventory_analytics', [], [
            'success' => false,
            'code' => 'data_source_unavailable',
        ]);

        $summary = (new GrowthReserveSummary)->build($calls);

        $this->assertNotNull($summary);
        $this->assertStringNotContainsString('неликвид', $summary);
    }
}
