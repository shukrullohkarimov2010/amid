<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PackagingSize;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Разбор фасовки из вопроса.
 *
 * Фасовка стоит в конце наименования, и отобрать её вхождением нельзя:
 * «содержит 5 л» захватывает и «1,5 л», и «0,5 л». Живой вопрос «сколько
 * остаток у родник плюс 5л» из-за этого складывал 68 наименований всей
 * марки и выдавал 8 637 шт за остаток одного товара при настоящих 1 934.
 */
final class PackagingSizeTest extends TestCase
{
    #[DataProvider('sizesInQuestions')]
    public function test_it_reads_the_size_the_way_the_catalogue_writes_it(
        string $question,
        string $expected,
    ): void {
        $size = PackagingSize::fromQuestion($question);

        $this->assertNotNull($size, "фасовка не распознана в «{$question}»");
        $this->assertContains($expected, $size->suffixes);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function sizesInQuestions(): array
    {
        return [
            // Ведущий пробел обязателен: без него «5 л» совпало бы
            // с «1,5 л», где перед пятёркой стоит запятая.
            'без пробела' => ['остаток родник плюс 5л', ' 5 л'],
            'с пробелом' => ['остаток родник плюс 5 л', ' 5 л'],
            'словом' => ['остаток родник плюс 5 литров', ' 5 л'],
            'единственное число' => ['остаток родник плюс 1 литр', ' 1 л'],
            // В справочнике дробная часть пишется запятой, в вопросе
            // приходит и точка.
            'точка вместо запятой' => ['остаток аква лайн 0.33 л', ' 0,33 л'],
            'запятая' => ['остаток аква лайн 0,33 л', ' 0,33 л'],
            'миллилитры' => ['остаток свежий день 75 мл', ' 75 мл'],
            'граммы' => ['остаток сладкий мир 90 г', ' 90 г'],
            'килограммы' => ['остаток славица 5 кг', ' 5 кг'],
        ];
    }

    /**
     * Одна и та же фасовка в справочнике записана по-разному у разных марок:
     * «0,33 л» у одной, «75 мл» у другой. Обе формы предлагаются, а какая
     * существует — решает справочник, а не разбор фразы.
     */
    #[DataProvider('convertibleSizes')]
    public function test_it_offers_the_neighbouring_unit_too(string $question, string $alsoExpected): void
    {
        $size = PackagingSize::fromQuestion($question);

        $this->assertNotNull($size);
        $this->assertContains($alsoExpected, $size->suffixes);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function convertibleSizes(): array
    {
        return [
            'миллилитры в литрах' => ['остаток 330 мл', ' 0,33 л'],
            'доли литра в миллилитрах' => ['остаток 0,075 л', ' 75 мл'],
            'граммы в килограммах' => ['остаток 1000 г', ' 1 кг'],
            'доли килограмма в граммах' => ['остаток 0,8 кг', ' 800 г'],
        ];
    }

    #[DataProvider('notASize')]
    public function test_what_is_not_a_packaging_is_left_alone(string $question): void
    {
        $this->assertNull(
            PackagingSize::fromQuestion($question),
            "«{$question}» ошибочно принято за фасовку",
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notASize(): array
    {
        return [
            // Порог, а не фасовка: отбор по пятилитровым подменил бы вопрос
            // целиком — ответ пришёл бы уверенный и не о том.
            'порог меньше' => ['где остатки меньше 5 л'],
            'порог больше' => ['товары больше 2 кг'],
            'порог свыше' => ['позиции свыше 10 л'],
            // Число относится к рейтингу, а не ко времени и не к объёму.
            'рейтинг' => ['топ 5 товаров по выручке'],
            'срок' => ['выручка за 5 дней'],
            'без числа' => ['сколько молока на складе'],
            // Единица обязана кончаться на границе слова, иначе «5 лет»
            // стало бы пятью литрами.
            'годы' => ['продажи за 5 лет'],
        ];
    }

    /**
     * Названная человеком форма нужна для оговорки: сказать «фасовки 7 л
     * нет» можно только теми словами, которыми спросили.
     */
    public function test_it_remembers_how_the_size_was_spoken(): void
    {
        $size = PackagingSize::fromQuestion('остаток родник плюс 7 литров');

        $this->assertNotNull($size);
        $this->assertSame('7 л', $size->spoken);
    }
}
