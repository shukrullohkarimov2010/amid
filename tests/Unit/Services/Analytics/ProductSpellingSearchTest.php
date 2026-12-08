<?php

namespace Tests\Unit\Services\Analytics;

use App\Support\Transliteration;
use App\Support\WordStart;
use Tests\TestCase;

/**
 * Поиск по названию находит товар в любом алфавите и точно различает фасовку.
 *
 * Живой случай: «Ramis 3л гель для стирки». В справочнике бренд записан и
 * латиницей («Чистящее средство для кухни Ramis 500мл»), и кириллицей
 * («Гель для стирки Рамис 3л Универсальный»). Поиск шёл по латинице, находил
 * единственный латинский «Казан гель», и ответ был про него.
 */
class ProductSpellingSearchTest extends TestCase
{
    private function nameMatches(string $word, string $name): bool
    {
        $pattern = '/'.str_replace('/', '\/', WordStart::pattern($word)).'/u';

        return preg_match($pattern, mb_strtolower($name)) === 1;
    }

    public function test_a_latin_brand_finds_its_cyrillic_spelling(): void
    {
        $this->assertTrue($this->nameMatches('ramis', 'Гель для стирки Рамис 3л Универсальный'));
        $this->assertTrue($this->nameMatches('ramis', 'Чистящее средство для кухни Ramis 500мл Казан гель'));
    }

    public function test_a_cyrillic_brand_finds_its_latin_spelling(): void
    {
        $this->assertTrue($this->nameMatches('рамис', 'Чистящее средство для кухни Ramis 500мл Казан гель'));
        $this->assertTrue($this->nameMatches('персил', 'Гель для стирки Persil 1,04л роза'));
    }

    public function test_a_transliterated_word_does_not_match_an_unrelated_name(): void
    {
        $this->assertFalse($this->nameMatches('ramis', 'Гель для стирки Ариэль 3л'));
        $this->assertFalse($this->nameMatches('persil', 'Мыло Персона 90г'));
    }

    public function test_short_words_are_not_transliterated(): void
    {
        $this->assertSame([], Transliteration::variants('сок'));
        $this->assertSame([], Transliteration::variants('tea'));
    }

    public function test_words_with_digits_or_mixed_alphabets_are_not_transliterated(): void
    {
        $this->assertSame([], Transliteration::variants('chem001'));
        $this->assertSame([], Transliteration::variants('рамиs'));
    }

    public function test_transliteration_gives_the_common_spelling_first(): void
    {
        $this->assertSame('рамис', Transliteration::variants('ramis')[0]);
        $this->assertSame('ramis', Transliteration::variants('рамис')[0]);
    }

    public function test_a_size_matches_the_whole_number_only(): void
    {
        $this->assertTrue($this->nameMatches('3л', 'Гель для стирки Рамис 3л Универсальный'));
        $this->assertFalse($this->nameMatches('3л', 'Вода Ширин 13л'));
        $this->assertFalse($this->nameMatches('5л', 'Молоко Заря 0,5л'));
        $this->assertFalse($this->nameMatches('5л', 'Сок Добрый 2,5 л'));
    }

    public function test_a_size_is_written_with_or_without_a_space_and_a_decimal_sign(): void
    {
        $this->assertTrue($this->nameMatches('3 л', 'Масло Анко 3л Хлопковое'));
        $this->assertTrue($this->nameMatches('0,5л', 'Виски «Виноградник» 0,5 л'));
        $this->assertTrue($this->nameMatches('0.5л', 'Молоко Заря 0,5л'));
        $this->assertTrue($this->nameMatches('500мл', 'Средство Ramis 500 мл Казан'));
        $this->assertFalse($this->nameMatches('500мл', 'Средство Ramis 1500мл'));
    }

    public function test_a_size_in_latin_units_matches_too(): void
    {
        $this->assertTrue($this->nameMatches('3l', 'Gel Ramis 3л'));
        $this->assertTrue($this->nameMatches('3л', 'Gel Ramis 3L'));
    }

    public function test_a_unit_prefix_is_not_taken_for_the_unit(): void
    {
        $this->assertFalse($this->nameMatches('3л', 'Контейнер 3литра'));
    }
}
