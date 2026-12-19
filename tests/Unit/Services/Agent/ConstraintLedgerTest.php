<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\ConstraintLedger;
use App\Services\Agent\ProductGroups;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Реестр условий вопроса: как условие выписывается из текста, не зная ни одного конкретного вопроса.
 *
 * Проверяются приёмы, а не ответы: любой маркер исключения, любая форма номера магазина, группа слов вместо названия
 * категории, слово, которое лишь похоже на часть названия, и разбивка «по каждому».
 */
class ConstraintLedgerTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function exclusionPhrases(): array
    {
        return [
            'кроме' => ['выручка по магазинам кроме 5 за ноябрь', 'кроме', '5'],
            'без' => ['выручка за ноябрь без молочки', 'без', 'молочки'],
            'исключая' => ['выручка исключая магазин 5', 'исключая', 'магазин 5'],
            'за исключением' => ['маржа за исключением бакалеи', 'за исключением', 'бакалеи'],
            'не считая' => ['чеки не считая магазина 3', 'не считая', 'магазина 3'],
            'не включая' => ['выручка не включая овощи', 'не включая', 'овощи'],
            'не учитывая' => ['выручка не учитывая 7-й магазин', 'не учитывая', '7-й магазин'],
            'помимо' => ['выручка помимо магазина 5', 'помимо', 'магазина 5'],
            'исключи' => ['выручка по сети, исключи магазин 5', 'исключи', 'магазин 5'],
            'исключите' => ['выручка исключите мясо', 'исключите', 'мясо'],
            'исключив' => ['выручка исключив молочку', 'исключив', 'молочку'],
        ];
    }

    #[DataProvider('exclusionPhrases')]
    public function test_every_exclusion_marker_is_found_with_its_tail(string $question, string $marker, string $tail): void
    {
        preg_match(ConstraintLedger::exclusionPattern('(?:\d|январ|феврал|март|апрел|ма[йя]|июн|июл|август|сентябр|октябр|ноябр|декабр)'), $question, $match);

        $this->assertSame($marker, mb_strtolower((string) ($match[1] ?? '')), $question);
        $this->assertSame($tail, trim((string) ($match[2] ?? '')), $question);
    }

    public function test_besides_that_is_not_an_exclusion(): void
    {
        $this->assertSame(0, preg_match(ConstraintLedger::exclusionPattern('(?:\d|ноябр)'), 'кроме того, покажи маржу за ноябрь'));
        $this->assertSame(0, preg_match(ConstraintLedger::exclusionPattern('(?:\d|ноябр)'), 'посчитай 900 минус 150'));
    }

    public function test_only_the_ambiguous_markers_are_weak(): void
    {
        foreach (['без', 'не учитывая', 'Помимо'] as $marker) {
            $this->assertTrue(ConstraintLedger::isWeakMarker($marker), $marker);
        }

        foreach (['кроме', 'исключая', 'за исключением', 'не считая', 'исключи'] as $marker) {
            $this->assertFalse(ConstraintLedger::isWeakMarker($marker), $marker);
        }
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function storeNumberForms(): array
    {
        return [
            'голое число' => ['5', ['5']],
            'со знаком номера' => ['№5', ['5']],
            'с решёткой' => ['#5', ['5']],
            'порядковое с дефисом' => ['5-го', ['5']],
            'порядковое «й»' => ['7-й', ['7']],
            'со словом магазин' => ['магазин 5', ['5']],
            'магазин со знаком' => ['магазин №5', ['5']],
            'во множественном числе' => ['магазинов 5 и 7', ['5', '7']],
            'перечень через запятую' => ['5, 7 и 12', ['5', '7', '12']],
            'точка' => ['точку 9', ['9']],
            'с ведущим нулём' => ['05', ['5']],
            'число с единицей' => ['5 штук', []],
            'процент' => ['10%', []],
            'год' => ['2025', []],
            'дата' => ['5 января', []],
            'слово' => ['молочки', []],
            'название магазина' => ['амид 5', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('storeNumberForms')]
    public function test_a_bare_number_in_an_exclusion_is_a_store_number_only_when_it_is_just_a_number(string $tail, array $expected): void
    {
        $this->assertSame($expected, ConstraintLedger::storeNumbersIn($tail), $tail);
    }

    public function test_numbers_are_read_as_stores_only_where_stores_are_in_play(): void
    {
        foreach (['по всем магазинам', 'в сети магазинов', 'по складам', 'для точек', 'по Амид'] as $text) {
            $this->assertTrue(ConstraintLedger::mentionsStores($text), $text);
        }

        foreach (['за ноябрь', 'по категориям', 'по товарам'] as $text) {
            $this->assertFalse(ConstraintLedger::mentionsStores($text), $text);
        }
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function categoryNamings(): array
    {
        return [
            'категория целиком' => ['Молочные продукты', 'молочных продуктов', true],
            'одно слово названия из одного слова' => ['Бакалея', 'бакалеи', true],
            'слово из разговорной речи против названия из нескольких слов' => ['Молочко для купания Для Малышей', 'молочки', false],
            'первое слово длинного названия' => ['Лапша быстрого приготовления', 'лапши', false],
            'названа вся значимая часть' => ['Лапша быстрого приготовления', 'лапши быстрого приготовления', true],
            'порядок слов другой' => ['Хлеб белый', 'белого хлеба', true],
            'предлог в названии не требуется' => ['Масло для волос', 'масла волос', true],
        ];
    }

    #[DataProvider('categoryNamings')]
    public function test_a_word_alone_does_not_name_a_long_category(string $category, string $tail, bool $whole): void
    {
        $this->assertSame($whole, ConstraintLedger::namesWholeCategory($category, $tail), $category.' / '.$tail);
    }

    public function test_words_nothing_explains_are_left_over_and_words_the_data_explains_are_not(): void
    {
        $known = static fn (string $word): bool => in_array($word, ['душанбе', 'исфара'], true);

        $this->assertSame(['лунатика'], ConstraintLedger::unexplainedWords('Магазин Амид- 5 (19 мкр.) и Лунатика', ['Магазин Амид- 5 (19 мкр.)'], $known));
        $this->assertSame([], ConstraintLedger::unexplainedWords('магазинов Душанбе и Исфара', [], $known));
        $this->assertSame([], ConstraintLedger::unexplainedWords('всех магазинов', [], $known));
        // Слова групп из хвоста убирает тот, кто группы разобрал (`ProductGroups::withoutGroupWords`).
        $this->assertSame(['молочки', 'бакалеи'], ConstraintLedger::unexplainedWords('молочки и бакалеи', [], $known));
        $this->assertSame(['бакалеи'], ConstraintLedger::unexplainedWords(ProductGroups::withoutGroupWords('молочки и бакалеи'), [], $known));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function eachPhrases(): array
    {
        return [
            'у каждого поставщика' => ['сколько мы закупили у каждого поставщика', ['supplier']],
            'по каждому магазину' => ['выручка по каждому магазину', ['warehouse']],
            'в каждой категории' => ['сколько товаров в каждой категории', ['category']],
            'для каждого товара' => ['остаток для каждого товара', ['product_name', 'sku', 'name']],
            'каждый месяц' => ['выручка за каждый месяц', ['month']],
            'каждую неделю' => ['маржа за каждую неделю', ['week']],
            'каждый день' => ['выручка за каждый день', ['day', 'date']],
            'каждый день недели' => ['выручка за каждый день недели', ['weekday']],
            'на каждом складе' => ['остатки на каждом складе', ['warehouse']],
            'ничего не названо' => ['выручка за ноябрь', []],
        ];
    }

    /**
     * @param  list<string>  $dimensions
     */
    #[DataProvider('eachPhrases')]
    public function test_a_unit_named_with_each_is_a_breakdown_the_question_asks_for(string $question, array $dimensions): void
    {
        $found = ConstraintLedger::eachBreakdownsIn($question);

        $this->assertSame($dimensions === [] ? [] : [$dimensions], array_column($found, 'dimensions'), $question);
    }

    public function test_the_dairy_group_is_a_set_of_categories_and_not_a_word_in_a_name(): void
    {
        foreach (['молочка', 'молочки', 'молочку', 'молочной продукции', 'молочных продуктов', 'молочная продукция'] as $words) {
            $groups = ProductGroups::namedIn('выручка без '.$words);

            $this->assertSame(['dairy'], array_column($groups, 'key'), $words);
            $this->assertContains('Кефир', $groups[0]['categories'], $words);
            $this->assertNotContains('Молочко для купания Для Малышей', $groups[0]['categories'], $words);
            $this->assertNotContains('Шоколад молочный', $groups[0]['categories'], $words);
        }

        $this->assertSame([], ProductGroups::namedIn('молочко для купания'), 'косметика не молочная продукция');
        $this->assertSame('выручка и', ProductGroups::withoutGroupWords('выручка молочки и'));
    }
}
