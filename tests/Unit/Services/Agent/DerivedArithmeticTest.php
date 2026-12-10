<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Agent\DerivedArithmetic;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Разность и отношение показателей готовит приложение, а не модель.
 *
 * «На сколько рублей выручка больше маржи» — вопрос, на который у агента
 * есть оба числа и не было ответа: модель вычитала их в уме, рубеж
 * происхождения справедливо отвергал результат, и пользователь получал
 * «У меня нет данных» при полных данных. Указание в focus не помогло —
 * проверено живым прогоном, — поэтому вызов собирает код.
 */
final class DerivedArithmeticTest extends TestCase
{
    private DerivedArithmetic $arithmetic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->arithmetic = new DerivedArithmetic;
    }

    public function test_it_prepares_a_difference_of_two_measures(): void
    {
        $args = $this->arithmetic->forQuestion(
            'на сколько рублей выручка больше маржи за прошлый месяц',
            [$this->pivotCall()],
        );

        $this->assertNotNull($args);
        $this->assertSame('a - b', $args['expression']);
        $this->assertSame(['a' => 108552644.56, 'b' => 26295637.24], $args['values']);
        $this->assertStringContainsString('Выручка', $args['purpose']);
        $this->assertStringContainsString('Маржа', $args['purpose']);
    }

    /**
     * Порядок показателей берётся из вопроса, а не из результата.
     *
     * «На сколько маржа меньше выручки» и «на сколько выручка больше маржи»
     * дают числа разного знака: переставить их значит ответить неверно.
     */
    public function test_the_order_follows_the_question(): void
    {
        $args = $this->arithmetic->forQuestion(
            'на сколько маржа меньше выручки за прошлый месяц',
            [$this->pivotCall()],
        );

        $this->assertNotNull($args);
        $this->assertSame(['a' => 26295637.24, 'b' => 108552644.56], $args['values']);
    }

    public function test_it_prepares_a_ratio_when_asked_how_many_times(): void
    {
        $args = $this->arithmetic->forQuestion(
            'во сколько раз выручка больше маржи',
            [$this->pivotCall()],
        );

        $this->assertNotNull($args);
        $this->assertSame('a / b', $args['expression']);
    }

    #[DataProvider('questionsWithoutArithmetic')]
    public function test_it_stays_out_of_the_way(string $question): void
    {
        $this->assertNull(
            $this->arithmetic->forQuestion($question, [$this->pivotCall()]),
            "«{$question}» ошибочно принят за вопрос об арифметике",
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function questionsWithoutArithmetic(): array
    {
        return [
            'просто величина' => ['какая была выручка за прошлый месяц'],
            // Один показатель — не разность: вычитать не из чего, и гадать,
            // что было вторым слагаемым, нельзя.
            'один показатель' => ['на сколько выросла выручка'],
            'ни одного показателя' => ['на сколько хватит запаса'],
        ];
    }

    /**
     * Без итогов считать нечего: инструмент, не вернувший totals, не даёт
     * ни одного числа, которое можно было бы вычесть.
     */
    public function test_it_needs_totals_from_a_tool(): void
    {
        $call = new ToolCall(
            id: 'x',
            name: 'search_nomenclature',
            arguments: [],
            result: ['success' => true, 'data' => ['products' => []]],
        );

        $this->assertNull($this->arithmetic->forQuestion(
            'на сколько рублей выручка больше маржи',
            [$call],
        ));
    }

    /**
     * Деление на ноль SafeCalculator отвергнет, и это правильно, — но
     * доводить до отказа незачем: вопрос «во сколько раз» при нулевом
     * знаменателе смысла не имеет.
     */
    public function test_it_refuses_to_divide_by_zero(): void
    {
        $call = $this->pivotCall(['revenue' => 100.0, 'margin' => 0.0]);

        $this->assertNull($this->arithmetic->forQuestion(
            'во сколько раз выручка больше маржи',
            [$call],
        ));
    }

    /**
     * «Во сколько выручка по бухгалтерии отличается от выручки по чекам»: два итога из двух таблиц, большее делится на меньшее.
     */
    public function test_it_prepares_a_ratio_between_two_tables(): void
    {
        $args = $this->arithmetic->forQuestion(
            'какая выручка по бухгалтерии в ноябре и во сколько она отличается от выручки по чекам',
            [
                $this->sourceCall('ledger', 'ledger_revenue', 'Выручка по проводкам', 74025975.21),
                $this->sourceCall('sales', 'revenue', 'Выручка', 114137731.14),
            ],
        );

        $this->assertNotNull($args);
        $this->assertSame('a / b', $args['expression']);
        $this->assertSame(['a' => 114137731.14, 'b' => 74025975.21], $args['values']);
        $this->assertStringContainsString('больше', $args['purpose']);
    }

    /**
     * «Как она соотносится с выручкой по чекам»: доля первого итога (проводки) в втором (чеки), в процентах.
     */
    public function test_it_prepares_a_share_for_a_question_about_how_two_tables_relate(): void
    {
        $args = $this->arithmetic->forQuestion(
            'какая выручка по бухгалтерии за октябрь и как она соотносится с выручкой по чекам',
            [
                $this->sourceCall('ledger', 'ledger_revenue', 'Выручка по проводкам', 75959169.42),
                $this->sourceCall('sales', 'revenue', 'Выручка', 111891331.62),
            ],
        );

        $this->assertNotNull($args);
        $this->assertSame('a / b * 100', $args['expression']);
        $this->assertSame(['a' => 75959169.42, 'b' => 111891331.62], $args['values']);
    }

    public function test_it_prepares_a_difference_between_two_tables(): void
    {
        $args = $this->arithmetic->forQuestion(
            'на сколько выручка по бухгалтерии отличается от выручки по чекам',
            [
                $this->sourceCall('ledger', 'ledger_revenue', 'Выручка по проводкам', 74025975.21),
                $this->sourceCall('sales', 'revenue', 'Выручка', 114137731.14),
            ],
        );

        $this->assertNotNull($args);
        $this->assertSame('a - b', $args['expression']);
        $this->assertSame(['a' => 114137731.14, 'b' => 74025975.21], $args['values']);
    }

    /**
     * «Сколько это от закупок»: доля первого итога (оплаты) от второго (закупки), в процентах.
     */
    public function test_it_prepares_a_share_of_one_table_in_another(): void
    {
        $args = $this->arithmetic->forQuestion(
            'сколько мы заплатили контрагентам с расчётного счёта в ноябре и сколько это от закупок за ноябрь',
            [
                $this->sourceCall('supplier_payments', 'paid_amount', 'Сумма оплат', 7268041.11),
                $this->sourceCall('purchases', 'purchase_amount', 'Сумма закупок', 48000000.0),
            ],
        );

        $this->assertNotNull($args);
        $this->assertSame('a / b * 100', $args['expression']);
        $this->assertSame(['a' => 7268041.11, 'b' => 48000000.0], $args['values']);
    }

    /**
     * Два итога одной таблицы — не два источника: так считается «на сколько выручка больше маржи», и это другой путь.
     */
    public function test_two_totals_of_one_table_are_not_two_sources(): void
    {
        $args = $this->arithmetic->forQuestion(
            'на сколько выручка по бухгалтерии отличается от выручки по чекам',
            [
                $this->sourceCall('sales', 'revenue', 'Выручка', 114137731.14),
                $this->sourceCall('sales', 'revenue', 'Выручка', 100.0),
            ],
        );

        $this->assertNull($args);
    }

    private function sourceCall(string $table, string $measure, string $label, float $total): ToolCall
    {
        return new ToolCall(
            id: 'source-'.$table,
            name: 'run_pivot_query',
            arguments: ['table' => $table, 'measures' => [$measure]],
            result: [
                'success' => true,
                'data' => [
                    'measures' => [$measure => ['label' => $label, 'unit' => 'RUB']],
                    'dimensions' => [],
                    'totals' => [$measure => $total],
                ],
            ],
        );
    }

    /**
     * @param  array<string, float>  $totals
     */
    private function pivotCall(array $totals = ['revenue' => 108552644.56, 'margin' => 26295637.24]): ToolCall
    {
        return new ToolCall(
            id: 'pivot',
            name: 'run_pivot_query',
            arguments: [],
            result: [
                'success' => true,
                'data' => [
                    // Подписи берутся из результата инструмента, а не из
                    // своего словаря: свой разошёлся бы со схемой витрины
                    // при первой же правке.
                    'measures' => [
                        'revenue' => ['label' => 'Выручка', 'unit' => 'RUB'],
                        'margin' => ['label' => 'Маржа', 'unit' => 'RUB'],
                    ],
                    'totals' => $totals,
                ],
            ],
        );
    }
}
