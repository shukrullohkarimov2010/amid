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

    /**
     * «Сливочный» — не слива, а киви и алоэ — вкусы.
     */
    public function test_cream_is_not_plum_and_juice_flavours_are_known(): void
    {
        $this->assertNull($this->extractor->extract('Йогурт Милава сливочный 200 г')['flavour']);
        $this->assertSame('слива', $this->extractor->extract('Сок Заря сливовый 1 л')['flavour']);
        $this->assertSame('киви', $this->extractor->extract('Сок Тропик 1л Киви')['flavour']);
        $this->assertSame('алоэ', $this->extractor->extract('Напиток Амид 500мл Алоэ Вера')['flavour']);
    }

    /**
     * Кавычки в наименовании есть далеко не у всех: марка без них стоит между видом товара и размером.
     */
    public function test_a_brand_without_quotes_is_read_from_between_the_kind_and_the_size(): void
    {
        $this->assertSame('Добрый', $this->extractor->extract('Сок Добрый 1л Мультифрукт т/п .')['brand']);
        $this->assertSame('Нури Зулол', $this->extractor->extract('Сок Нури Зулол 1л Вишневый т/п .')['brand']);
        $this->assertSame('Коррект', $this->extractor->extract('Молоко Коррект 930мл 3,2%')['brand']);
        $this->assertSame('Бон Аква', $this->extractor->extract('Вода питьевая Бон Аква 1,5л')['brand']);
        // Кавычки по-прежнему главнее порядка слов.
        $this->assertSame('Криница', $this->extractor->extract('Лимонад «Криница» 1л')['brand']);
    }

    /**
     * Без размера или без слов перед ним границы марки нет — это null, а не первое попавшееся слово.
     */
    public function test_no_brand_is_invented_when_the_name_gives_no_boundary(): void
    {
        $this->assertNull($this->extractor->extract('Сок яблочный 1л')['brand']);
        $this->assertNull($this->extractor->extract('Молоко пастеризованное 1л')['brand']);
        $this->assertNull($this->extractor->extract('Хлеб белый')['brand']);
        // Слово после размера — вариант, а не марка.
        $this->assertNull($this->extractor->extract('Вода 0,5 л Родник')['brand']);
    }

    /**
     * «Сок Добрый» — это вид «сок» с маркой «Добрый», а не особый «вид» товара.
     */
    public function test_a_capitalised_word_before_the_size_is_a_brand_not_part_of_the_kind(): void
    {
        $this->assertSame('Сок', $this->extractor->extract('Сок Добрый 1л Мультифрукт т/п')['kind']);
        $this->assertSame('Сок яблочный', $this->extractor->extract('Сок яблочный Добрый 1л')['kind']);
    }
}
