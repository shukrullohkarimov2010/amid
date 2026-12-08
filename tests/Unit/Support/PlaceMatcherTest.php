<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PlaceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Название города или магазина узнаётся в любом падеже, но не в чужом слове.
 */
final class PlaceMatcherTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function cases(): array
    {
        return [
            'именительный' => ['Москва', 'сколько магазинов москва', true],
            'предложный' => ['Москва', 'выручка в москве', true],
            'винительный' => ['Москва', 'доставка в москву', true],
            'множественное' => ['Химки', 'магазины в химках', true],
            'мягкий знак' => ['Казань', 'продажи в казани', true],
            'мягкий знак, родительный' => ['Пермь', 'продажи в перми', true],
            'три буквы' => ['Уфа', 'магазин в уфе', true],
            'составное название' => ['Нижний Новгород', 'продажи в нижнем новгороде', true],
            'через дефисы' => ['Ростов-на-Дону', 'магазины в ростове-на-дону', true],
            'только половина названия' => ['Нижний Новгород', 'продажи в нижнем', false],
            'чужое слово' => ['Москва', 'продажи москвича', false],
            'слишком длинное окончание' => ['Уфа', 'продажи уфимских', false],
            'другой город' => ['Омск', 'продажи в томске', false],
            'формат множественного' => ['Гипермаркет', 'выручка гипермаркетов', true],
            'магазин целиком' => ['Гипермаркет Омск Северный', 'какая площадь у гипермаркета омск северный', true],
            'магазин без района не назван' => ['Гипермаркет Омск Северный', 'гипермаркеты в омске', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_a_name_is_found_in_any_case_but_not_inside_another_word(string $name, string $question, bool $expected): void
    {
        $this->assertSame($expected, PlaceMatcher::mentions(PlaceMatcher::tokens($question), $name));
    }

    public function test_find_returns_the_position_of_the_first_word(): void
    {
        $tokens = PlaceMatcher::tokens('выручка в нижнем новгороде за месяц');

        $this->assertSame(2, PlaceMatcher::find($tokens, 'Нижний Новгород'));
    }
}
