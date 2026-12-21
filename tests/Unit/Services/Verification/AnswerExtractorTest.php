<?php

namespace Tests\Unit\Services\Verification;

use App\Services\Verification\AnswerExtractor;
use PHPUnit\Framework\TestCase;

class AnswerExtractorTest extends TestCase
{
    /**
     * Неразрывный пробел между разрядами — тот же разделитель.
     *
     * Очистка знала только ASCII-пробел, и «13 861 683,80» с неразрывным
     * превращалось в 13. Проверка происхождения сравнивала с витриной
     * число 13 вместо тринадцати миллионов: верный ответ выглядел
     * выдумкой, а выдуманное число — совпавшим с данными.
     */
    /**
     * Запятая с четырьмя знаками — дробная часть, а не разряды.
     *
     * Разряды группируются по три, поэтому «,0246» разделителем разрядов
     * быть не может. Прежнее правило считало десятичными только одну-две
     * цифры, и среднее «102 769 917,0246» из выдачи инструмента читалось
     * как 1 027 699 170 246 — числа, которого в данных нет. Живой ответ
     * про динамику выручки блокировался целиком.
     */
    public function test_a_comma_with_four_digits_is_a_decimal_point(): void
    {
        $extractor = new AnswerExtractor;

        $this->assertSame(102769917.0246, $extractor->normalizeNumber('102 769 917,0246'));
        $this->assertSame(3.1416, $extractor->normalizeNumber('3,1416'));
        $this->assertSame(0.062, $extractor->normalizeNumber('0,062'));

        // Ровно три цифры остаются разрядами: «1,234» читается как тысяча
        // двести тридцать четыре, и менять это прочтение здесь незачем.
        $this->assertSame(1234.0, $extractor->normalizeNumber('1,234'));
    }

    /**
     * Разряды, разделённые пробелом, снимают двусмысленность запятой.
     *
     * Одно число не может делить разряды и пробелом, и запятой сразу.
     * Пока этот признак не учитывался, «81 005,917» разбиралось как
     * 81 005 917 — ошибка в тысячу раз, — и верный ответ про остатки
     * складов объявлялся выдумкой: такого числа в данных нет.
     */
    public function test_a_space_between_digits_makes_the_comma_decimal(): void
    {
        $extractor = new AnswerExtractor;

        $this->assertSame(81005.917, $extractor->normalizeNumber('81 005,917'));
        $this->assertSame(80407.375, $extractor->normalizeNumber('80 407,375'));
        $this->assertSame(1041440.423, $extractor->normalizeNumber('1 041 440,423'));

        // Неразрывный пробел — тот же признак: его ставит форматирование
        // ответа, и именно он приходит в проверку.
        $this->assertSame(81005.917, $extractor->normalizeNumber('81 005,917'));

        // Без пробела двусмысленность остаётся, и прочтение прежнее.
        $this->assertSame(1234.0, $extractor->normalizeNumber('1,234'));
    }

    public function test_a_non_breaking_space_between_digits_is_a_separator(): void
    {
        $extractor = new AnswerExtractor;
        $nbsp = '13 861 683,80';

        $this->assertSame(13861683.8, $extractor->normalizeNumber($nbsp));
        $this->assertSame(13861683.8, $extractor->normalizeNumber('13 861 683,80'));
        $this->assertContains(13861683.8, array_values($extractor->extractNumbers("Выручка $nbsp ₽.")));
    }

    private AnswerExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new AnswerExtractor;
    }

    public function test_extracts_integer_numbers(): void
    {
        $text = 'We have 123 items in stock';
        $numbers = $this->extractor->extractNumbers($text);

        $this->assertContains(123.0, $numbers);
    }

    public function test_extracts_decimal_numbers_us_format(): void
    {
        $text = 'The revenue was $1,234.56';
        $numbers = $this->extractor->extractNumbers($text);

        $this->assertContains(1234.56, $numbers);
    }

    public function test_extracts_decimal_numbers_eu_format(): void
    {
        $text = 'Price is 1.234,56 euros';
        $numbers = $this->extractor->extractNumbers($text);

        $this->assertTrue(
            in_array(1234.56, $numbers) || in_array(1.23456, $numbers),
            'Should extract EU format numbers'
        );
    }

    public function test_extracts_percentage_values(): void
    {
        $text = 'Profit margin is 25.5%';
        $numbers = $this->extractor->extractNumbers($text);

        $this->assertContains(25.5, $numbers);
    }

    public function test_extracts_multiple_numbers(): void
    {
        $text = 'Product A: 100 units, Product B: 250 units, Revenue: $5,000.50';
        $numbers = $this->extractor->extractNumbers($text);

        $this->assertGreaterThanOrEqual(3, count($numbers));
        $this->assertContains(100.0, $numbers);
        $this->assertContains(250.0, $numbers);
        $this->assertContains(5000.50, $numbers);
    }

    public function test_normalizes_us_format(): void
    {
        $normalized = $this->extractor->normalizeNumber('1,234.56');
        $this->assertEquals(1234.56, $normalized);
    }

    public function test_normalizes_eu_format(): void
    {
        $normalized = $this->extractor->normalizeNumber('1.234,56');
        $this->assertEquals(1234.56, $normalized);
    }

    public function test_extracts_currency_amounts(): void
    {
        $text = 'Revenue: $1,000 and €500';
        $currencies = $this->extractor->extractCurrency($text);

        $this->assertNotEmpty($currencies);
    }

    /**
     * Число не должно разваливаться на куски.
     *
     * Шаблон разбирал 10368.57 как 103 и 57: альтернатива с разделителем
     * разрядов стояла первой и забирала префикс. Проверка происхождения
     * сравнивала обрубки с обрубками — блокировала верные ответы и при этом
     * не заметила бы настоящего расхождения.
     */
    public function test_a_decimal_number_is_never_split_into_pieces(): void
    {
        $numbers = $this->extractor->extractNumbers('цена 10368.57 за штуку');

        $this->assertSame([10368.57], array_values($numbers));
    }

    /**
     * Цифры внутри артикула — не величина.
     *
     * Модель верно назвала товар ALCO-00699, а проверка приняла 00699 за
     * выдуманное число и заблокировала весь ответ.
     */
    public function test_digits_inside_an_article_code_are_not_numbers(): void
    {
        $this->assertSame([], $this->extractor->extractNumbers('ALCO-00699'));

        $numbers = $this->extractor->extractNumbers('Артикул ALCO-00699, цена 10368.57');

        $this->assertSame([10368.57], array_values($numbers));
    }

    public function test_space_separated_thousands_stay_one_number(): void
    {
        $this->assertSame([1036081.0], array_values($this->extractor->extractNumbers('1 036 081')));
        $this->assertSame([2803584.36], array_values($this->extractor->extractNumbers('2 803 584.36')));
    }
}
