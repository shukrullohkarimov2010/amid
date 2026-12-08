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
