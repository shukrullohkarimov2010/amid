<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\Services\Analytics\ProductAttributeExtractor;
use PHPUnit\Framework\TestCase;

/**
 * Разбор наименования на признаки.
 *
 * Проверяется не только «что распознали», но и «чего не распознали»:
 * ненайденный признак обязан оставаться null. Подстановка правдоподобного
 * значения вместо null — это ровно та выдумка, которую инструмент
 * призван исключить, только спрятанная на уровень ниже.
 */
class ProductAttributeExtractorTest extends TestCase
{
    private ProductAttributeExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extractor = new ProductAttributeExtractor;
    }

    public function test_it_normalises_volume_to_one_unit(): void
    {
        $this->assertSame('1.5 л', $this->extractor->extract('Лимонад Освежай 1,5 л')['volume']);
        $this->assertSame('0.5 л', $this->extractor->extract('Лимонад Освежай 0.5 л')['volume']);
        // 500 мл и 0,5 л — один объём: иначе выборка разбилась бы надвое
        // по форме записи, а не по свойству товара.
        $this->assertSame('0.5 л', $this->extractor->extract('Вода Аква Лайн 500 мл')['volume']);
    }

    public function test_it_normalises_weight(): void
    {
        $this->assertSame('400 г', $this->extractor->extract('Печенье Сладко 400 г')['weight']);
        $this->assertSame('1000 г', $this->extractor->extract('Сахар Бакалея 1 кг')['weight']);
    }

    public function test_it_recognises_packaging(): void
    {
        $this->assertSame('ж/б (жестяная банка)', $this->extractor->extract('Кола Газировка №1 ж/б')['pack']);
        $this->assertSame('стекло', $this->extractor->extract('Лимонад Криница стекло')['pack']);
    }

    /**
     * Ключевой случай: слово «Лимонад» начинается с «лимон», и поиск вкуса
     * по всему наименованию объявил бы весь ассортимент лимонадов
     * лимонным — то есть уничтожил бы именно то различие, ради которого
     * признак и разбирается.
     */
    public function test_the_kind_word_is_not_mistaken_for_a_flavour(): void
    {
        $this->assertNull($this->extractor->extract('Лимонад Освежай 1,5 л')['flavour']);
        $this->assertSame('вишня', $this->extractor->extract('Лимонад вишнёвый Освежай 1,5 л')['flavour']);
        $this->assertSame('яблоко', $this->extractor->extract('Сок яблочный Витасок 1 л')['flavour']);
    }

    public function test_it_takes_the_kind_from_the_leading_words(): void
    {
        $this->assertSame('Лимонад', $this->extractor->extract('Лимонад Освежай 1,5 л')['kind']);
        // Прилагательное сразу за предметом относится к виду товара:
        // «Сок яблочный» и «Сок томатный» — разные товары, и склеивать
        // их в один «Сок» значит потерять различие.
        $this->assertSame('Сок яблочный', $this->extractor->extract('Сок яблочный Витасок 1 л')['kind']);
    }

    public function test_an_unrecognised_attribute_stays_null(): void
    {
        $attributes = $this->extractor->extract('Набор посуды Хозяин');

        $this->assertNull($attributes['volume']);
        $this->assertNull($attributes['weight']);
        $this->assertNull($attributes['pack']);
        $this->assertNull($attributes['flavour']);
    }

    /**
     * Числа, единицы и короткие слова не являются сырьём для гипотез:
     * в списке частых слов они вытеснили бы содержательные.
     */
    public function test_tokens_skip_numbers_and_units(): void
    {
        $tokens = $this->extractor->tokens('Лимонад вишнёвый Освежай 1,5 л');

        $this->assertContains('лимонад', $tokens);
        $this->assertContains('вишнёвый', $tokens);
        $this->assertNotContains('л', $tokens);
        $this->assertNotContains('1.5', $tokens);
    }

    /**
     * Величина, не похожая на объём напитка, объёмом не считается:
     * иначе номер модели или год превратились бы в характеристику.
     */
    public function test_an_implausible_volume_is_refused(): void
    {
        $this->assertNull($this->extractor->extract('Стеллаж 2024 л')['volume']);
    }
}
