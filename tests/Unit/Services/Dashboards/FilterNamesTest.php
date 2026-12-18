<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Dashboards;

use App\Exceptions\UnknownFilterNameException;
use App\Services\Dashboards\FilterNames;
use App\Services\Dashboards\WidgetSpec;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Название магазина или категории из формы разрешается по данным сразу, а не при первом расчёте.
 *
 * Найдено на живом правиле: в поле «магазин» ввели «магазин 5», в данных он называется «Магазин Амид- 5 (19 мкр.)», и
 * правило оказалось «не проверено» через сутки. Теперь однозначное название берётся из данных, а несуществующее и
 * неоднозначное отклоняется при создании.
 */
class FilterNamesTest extends TestCase
{
    private const STORES = ['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид-15 (Центр)', 'Магазин Амид- 4 (Шелкокомбинат)', 'Магазин Амид-14 (Бустон)'];

    private function names(array $categories = []): FilterNames
    {
        return new FilterNames(new FakeAssortment(categories: $categories, warehouses: self::STORES));
    }

    public function test_a_short_name_with_a_number_becomes_the_record_of_the_data(): void
    {
        $this->assertSame('Магазин Амид- 5 (19 мкр.)', $this->names()->store('магазин 5'));
        $this->assertSame('Магазин Амид- 5 (19 мкр.)', $this->names()->store('Амид-5'));
    }

    public function test_the_number_is_a_whole_word_five_is_not_fifteen(): void
    {
        $this->assertSame('Магазин Амид-15 (Центр)', $this->names()->store('амид 15'));
        $this->assertSame('Магазин Амид-14 (Бустон)', $this->names()->store('Бустон'));
    }

    /**
     * Найдено живой сборкой дашборда: модель вернула магазин «магазина 8» и категорию «горошка», а в данных «Магазин Амид- 8»
     * и «Горошек консервированный». Слово, отличающееся окончанием, — то же слово; число по-прежнему целое слово.
     */
    public function test_a_word_in_another_case_is_the_same_word_but_a_number_is_never_guessed(): void
    {
        $this->assertSame('Магазин Амид- 5 (19 мкр.)', $this->names()->store('магазина 5'));
        $this->assertSame('Магазин Амид-15 (Центр)', $this->names()->store('в магазине амид 15'));
        $this->assertSame('Горошек консервированный', $this->names(['Горошек консервированный', 'Горох'])->category('горошка'));

        // «8» — номер магазина, а не часть адреса другого: «Амид-13 (8 мкр.)».
        $stores = new FilterNames(new FakeAssortment(warehouses: ['Магазин Амид- 8 (Спутник)', 'Магазин Амид-13 (8 мкр.)', 'Магазин Амид-18 (Ф4)']));
        $this->assertSame('Магазин Амид- 8 (Спутник)', $stores->store('магазин 8'));
        $this->assertSame('Горошек консервированный', $this->names(['Горошек консервированный', 'Горох'])->category('горошка'), 'Горох — другое слово.');

        $this->expectException(UnknownFilterNameException::class);
        $this->names()->store('магазина 6');
    }

    /**
     * Найдено живым чатом: модель передала магазин «34мкр», в данных «Магазин Амид-12 (34 мкр.)», и расчёт не выполнился с
     * отказом «такого значения нет». Слитное написание числа и слова читается как раздельное; двусмысленное остаётся двусмысленным.
     */
    public function test_a_glued_number_and_word_reads_as_two_words(): void
    {
        $stores = ['Магазин Амид-12 (34 мкр.)', 'Магазин Амид-13 (8 мкр.)', 'Магазин Амид-17 (8мкр-Миёна)', 'Магазин Амид- 8 (Спутник)'];

        $this->assertSame(['Магазин Амид-12 (34 мкр.)'], FilterNames::fitting('34мкр', $stores));
        $this->assertSame(['Магазин Амид-17 (8мкр-Миёна)'], FilterNames::fitting('8 мкр Миёна', $stores));
        $this->assertSame(['Магазин Амид- 8 (Спутник)'], FilterNames::fitting('магазин 8', $stores), '«8» — номер магазина, а не адрес');
        $this->assertCount(2, FilterNames::fitting('8мкр', $stores), 'два магазина на 8 мкр. — название неоднозначно, и угадывать нельзя');
        $this->assertSame([], FilterNames::fitting('77мкр', $stores));
    }

    public function test_the_exact_record_is_kept_whatever_the_case_spaces_and_signs(): void
    {
        $this->assertSame('Магазин Амид- 4 (Шелкокомбинат)', $this->names()->store('магазин амид-4 (шёлкокомбинат)'));
        $this->assertSame('Магазин Амид-14 (Бустон)', $this->names()->store('МАГАЗИН АМИД 14 БУСТОН'));
    }

    public function test_several_matches_are_refused_with_the_list_and_never_guessed(): void
    {
        $many = new FilterNames(new FakeAssortment(warehouses: [...self::STORES, 'Магазин Амид- 1 (Театр)', 'Магазин Амид- 2 (31 мкр.)']));

        try {
            $many->store('магазин амид');
            $this->fail('нужен отказ: названию подходят все магазины');
        } catch (UnknownFilterNameException $e) {
            $this->assertSame('store', $e->field);
            $this->assertStringContainsString('подходит нескольким записям', $e->getMessage());
            $this->assertStringContainsString('Магазин Амид- 5 (19 мкр.)', $e->getMessage());
            $this->assertStringContainsString('и ещё', $e->getMessage());
        }
    }

    public function test_an_unknown_name_is_refused_with_similar_ones(): void
    {
        try {
            $this->names()->store('Шелкокомбинат-2');
            $this->fail('нужен отказ');
        } catch (UnknownFilterNameException $e) {
            $this->assertSame('store', $e->field);
            $this->assertStringContainsString('не найден в данных', $e->getMessage());
        }

        $this->expectException(UnknownFilterNameException::class);
        $this->names()->store('Луна-парк');
    }

    public function test_categories_are_resolved_the_same_way(): void
    {
        $names = $this->names(['Мясо говядина СП', 'Мясо баранина СП', 'Колы']);

        $this->assertSame('Колы', $names->category('колы'));
        $this->assertSame('Мясо говядина СП', $names->category('говядина'));

        try {
            $names->category('мясо');
            $this->fail('нужен отказ');
        } catch (UnknownFilterNameException $e) {
            $this->assertSame('category', $e->field);
        }
    }

    public function test_the_period_after_for_has_the_right_case(): void
    {
        $this->assertSame('прошлую неделю', WidgetSpec::afterFor('прошлая неделя'));
        $this->assertSame('эту неделю', WidgetSpec::afterFor('эта неделя'));
        $this->assertSame('прошлый месяц', WidgetSpec::afterFor('прошлый месяц'));
        $this->assertSame('последние 7 дней', WidgetSpec::afterFor('последние 7 дней'));
    }
}
