<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WarehouseResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Склад из вопроса находится по названию из витрины, в любом падеже.
 */
class WarehouseResolverTest extends TestCase
{
    private WarehouseResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new WarehouseResolver(new FakeAssortment);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function questions(): array
    {
        return [
            'полное название' => ['выручка Гипермаркет Север за июль', ['Гипермаркет Север']],
            'на складе' => ['остаток на складе Гипермаркет Юг', ['Гипермаркет Юг']],
            'одно слово после «склад»' => ['выручка по складу Север за июль', ['Гипермаркет Север']],
            'падеж' => ['как продаётся молоко в гипермаркете Казани', ['Гипермаркет Казань']],
            'Химки в предложном' => ['выручка магазина в Химках', ['Гипермаркет Химки']],
            'распределительный центр' => ['сколько лежит на складе РЦ Центральный', ['РЦ Центральный']],
            'центральный со словом склад' => ['остатки склада Центральный', ['РЦ Центральный']],
            'два склада по порядку' => ['сравни выручку складов Юг и Север', ['Гипермаркет Юг', 'Гипермаркет Север']],
            'длинное слово без слова склад' => ['сколько продал Краснодар в июле', ['Гипермаркет Краснодар']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('questions')]
    public function test_a_named_warehouse_is_found(string $question, array $expected): void
    {
        $this->assertSame($expected, $this->resolver->namedIn($question));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noWarehouse(): array
    {
        return [
            'без склада' => ['какая выручка за июль'],
            'юг сам по себе' => ['погода на юге россии'],
            'центральный сам по себе' => ['центральный офис компании'],
            'по всем складам' => ['выручка по складам за июль'],
            'категория с похожим словом' => ['продажи бытовой химии'],
        ];
    }

    #[DataProvider('noWarehouse')]
    public function test_an_ordinary_question_names_no_warehouse(string $question): void
    {
        $this->assertSame([], $this->resolver->namedIn($question));
    }

    public function test_a_store_number_is_not_a_prefix_of_another_store_number(): void
    {
        foreach ([['Магазин 12', 'Магазин 1'], ['Магазин 1', 'Магазин 12']] as $names) {
            $resolver = new WarehouseResolver(new FakeAssortment(warehouses: $names));
            $this->assertSame(['Магазин 12'], $resolver->namedIn('Маржа в «Магазин 12»'));
        }
    }
}
