<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\ClarificationBuilder;
use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * «Категория Чайный напиток» — это категория, а не поиск по словам в наименованиях; на неизвестную категорию
 * показываются похожие, а не весь справочник.
 */
final class CategoryNamedInFullTest extends TestCase
{
    private const CATEGORIES = ['Чайный напиток', 'Чайный напиток СП', 'Негазированный напиток', 'Минеральная вода', 'Водяные фильтры', 'Сок т/п'];

    public function test_a_category_named_in_full_after_the_word_is_taken_exactly(): void
    {
        $resolver = new SubjectResolver(new FakeAssortment(categories: self::CATEGORIES));

        foreach ([
            'выручка категории Чайный напиток за ноябрь' => 'Чайный напиток',
            'топ товаров в категории «Чайный напиток СП»' => 'Чайный напиток СП',
            'выручка в категории Сок т/п' => 'Сок т/п',
        ] as $question => $category) {
            $subject = $resolver->resolve($question);

            $this->assertTrue($subject?->isCategory(), $question);
            $this->assertSame($category, $subject->term, $question);
        }
    }

    public function test_similar_categories_put_the_word_as_written_first(): void
    {
        $this->assertSame(['Минеральная вода', 'Водяные фильтры'], ClarificationBuilder::similarCategories('вода', self::CATEGORIES));
        $this->assertContains('Чайный напиток', ClarificationBuilder::similarCategories('напитки', self::CATEGORIES));
        $this->assertSame([], ClarificationBuilder::similarCategories('квазар', self::CATEGORIES));
    }
}
