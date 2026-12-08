<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\UnappliedConditionGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Итог инструмента нельзя выдавать за ответ на вопрос с условием, которого в вызовах нет.
 *
 * Наблюдалось: «А сколько из них неактивных?» получало общее число артикулов (1 505), потому что
 * мера sku_count была вызвана без отбора по is_active. Здесь проверяется распознавание условий
 * и, не менее строго, обратная сторона: обычный вопрос и применённое условие отказом не становятся.
 */
class UnappliedConditionGuardTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function toolCall(array $arguments, ?array $result = null): ToolCall
    {
        return new ToolCall('c1', 'run_pivot_query', $arguments, $result ?? ['success' => true, 'data' => ['conclusion' => 'x']]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function skuCount(): array
    {
        return ['table' => 'products', 'measures' => ['sku_count']];
    }

    /**
     * @return array<string, mixed>
     */
    private static function withFilter(string $column, string $operator, mixed $value): array
    {
        return [...self::skuCount(), 'filters' => [['column' => $column, 'operator' => $operator, 'value' => $value]]];
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function matrix(): array
    {
        return [
            'неактивных без фильтра' => ['А сколько из них неактивных?', self::skuCount(), ['неактивные']],
            'неактивных с is_active' => ['А сколько из них неактивных?', self::withFilter('is_active', 'eq', 0), []],
            'не активные раздельно' => ['Сколько Не активные товары?', self::skuCount(), ['неактивные']],
            'заглавные' => ['СКОЛЬКО НЕАКТИВНЫХ ТОВАРОВ', self::skuCount(), ['неактивные']],
            'неактивные ключом' => ['сколько неактивных', [...self::skuCount(), 'is_active' => 0], []],
            'активных без фильтра' => ['Сколько активных товаров в номенклатуре?', self::skuCount(), ['активные']],
            'активных с фильтром' => ['Сколько активных товаров?', self::withFilter('is_active', 'eq', 1), []],
            'активных статусом' => ['Сколько активных товаров?', ['status' => 'active'], []],
            'выведено с фильтром' => ['сколько товаров выведено из ассортимента', self::withFilter('is_active', 'eq', 0), []],
            'выведенных без фильтра' => ['сколько выведенных из ассортимента позиций', self::skuCount(), ['неактивные']],
            'в архиве' => ['сколько товаров в архиве', self::skuCount(), ['неактивные']],
            'архивных' => ['покажи архивные позиции', self::skuCount(), ['неактивные']],
            'снятых с продаж' => ['сколько позиций снято с продаж', self::skuCount(), ['неактивные']],
            'снятых с продаж с фильтром' => ['сколько позиций снято с продаж', self::withFilter('is_active', 'eq', 0), []],
            'обычный вопрос' => ['Сколько товаров в номенклатуре?', self::skuCount(), []],
            'активность как слово' => ['какая активность покупателей по месяцам', self::skuCount(), []],
            'дороже без оператора' => ['Сколько товаров дороже 1000?', self::skuCount(), ['дороже 1000']],
            'дороже с gt' => ['Сколько товаров дороже 1000?', self::withFilter('price', 'gt', 1000), []],
            'больше штук без оператора' => ['на скольких складах больше 50 штук', self::skuCount(), ['больше 50 штук']],
            'меньше с lte' => ['Остаток меньше 10', self::withFilter('quantity', 'lte', 10), []],
            'между' => ['товары от 100 до 500', self::withFilter('price', 'between', [100, 500]), []],
            'от и до без оператора' => ['товары от 100 до 500', self::skuCount(), ['от 100 до 500']],
            'порог инструмента' => ['товары с остатком больше 50', ['query' => 'a', 'min_stock' => 50], []],
            'порог materiality' => ['магазины выше 25%', [...self::skuCount(), 'materiality' => [['measure' => 'margin', 'min_value' => 25]]], []],
            'eq не граница' => ['Сколько товаров дороже 1000?', self::withFilter('price', 'eq', 1000), ['дороже 1000']],
            'период не порог' => ['что продавалось больше 30 дней назад', self::skuCount(), []],
            'не больше слова' => ['что продаётся больше всего', self::skuCount(), []],
            'число с пробелом' => ['товары дешевле 1 500 рублей', self::skuCount(), ['дешевле 1 500 рублей']],
            'период в июле' => ['сколько продано за июль', self::skuCount(), []],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $expected
     */
    #[DataProvider('matrix')]
    public function test_conditions_missing_from_the_calls_are_named(string $query, array $arguments, array $expected): void
    {
        $this->assertSame($expected, (new UnappliedConditionGuard)->unapplied($query, [$this->toolCall($arguments)]));
    }

    public function test_inactive_is_not_also_counted_as_active(): void
    {
        $this->assertSame(
            ['неактивные'],
            (new UnappliedConditionGuard)->unapplied('сколько неактивных товаров', [$this->toolCall(self::skuCount())]),
        );
    }

    public function test_a_filter_in_any_call_counts_as_applied(): void
    {
        $calls = [
            $this->toolCall(self::skuCount()),
            $this->toolCall(self::withFilter('is_active', 'eq', 0)),
        ];

        $this->assertSame([], (new UnappliedConditionGuard)->unapplied('сколько неактивных', $calls));
    }

    public function test_a_failed_call_does_not_apply_a_condition(): void
    {
        $calls = [
            $this->toolCall(self::withFilter('is_active', 'eq', 0), ['success' => false, 'error' => 'нет такой колонки']),
            $this->toolCall(self::skuCount()),
        ];

        $this->assertSame(['неактивные'], (new UnappliedConditionGuard)->unapplied('сколько неактивных', $calls));
    }

    public function test_no_calls_at_all_leaves_the_condition_unapplied(): void
    {
        $this->assertSame(['неактивные'], (new UnappliedConditionGuard)->unapplied('сколько неактивных', []));
    }

    public function test_activity_and_threshold_are_reported_together(): void
    {
        $this->assertSame(
            ['неактивные', 'дороже 1000'],
            (new UnappliedConditionGuard)->unapplied('сколько неактивных товаров дороже 1000', [$this->toolCall(self::skuCount())]),
        );
    }

    public function test_the_refusal_names_the_condition_and_carries_no_total(): void
    {
        $guard = new UnappliedConditionGuard;
        $text = $guard->refusal(['неактивные']);

        $this->assertStringContainsString('«неактивные»', $text);
        $this->assertStringContainsString('Сколько неактивных товаров в номенклатуре?', $text);
        $this->assertDoesNotMatchRegularExpression('/\d/', $text);
        $this->assertTrue($guard->isRefusal($text));
    }

    public function test_the_threshold_refusal_names_the_threshold(): void
    {
        $text = (new UnappliedConditionGuard)->refusal(['дороже 1000']);

        $this->assertStringContainsString('«дороже 1000»', $text);
        $this->assertStringNotContainsString('отфильтровать', $text);
    }

    public function test_an_ordinary_answer_is_not_taken_for_the_refusal(): void
    {
        $guard = new UnappliedConditionGuard;

        $this->assertFalse($guard->isRefusal('В номенклатуре 1 505 товаров.'));
        $this->assertFalse($guard->isRefusal(''));
    }
}
