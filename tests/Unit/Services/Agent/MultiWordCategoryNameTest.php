<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Категория из нескольких слов называется целиком.
 *
 * Живой случай: «маржа по категории Гель для стирки жидкие за 30 дней» отвергалась как «в данных нет ни товара,
 * ни категории с названием „Гель“» — после слова «категории» разбор брал одно слово, а категория существует.
 */
class MultiWordCategoryNameTest extends TestCase
{
    private function resolver(): SubjectResolver
    {
        return new SubjectResolver(new FakeAssortment(categories: ['Гель для стирки жидкие', 'Бакалея']));
    }

    public function test_full_category_name_at_the_start_of_the_text_is_known(): void
    {
        $this->assertTrue($this->resolver()->startsWithCategoryName('Гель для стирки жидкие за 30 дней'));
        $this->assertTrue($this->resolver()->startsWithCategoryName('гель для стирки жидкие'));
        $this->assertTrue($this->resolver()->startsWithCategoryName('Бакалея'));
    }

    public function test_a_part_of_the_name_is_not_the_category(): void
    {
        $this->assertFalse($this->resolver()->startsWithCategoryName('Гель за 30 дней'));
        $this->assertFalse($this->resolver()->startsWithCategoryName('Гель для стирки'));
    }

    public function test_the_name_must_end_on_a_word_boundary(): void
    {
        $this->assertFalse($this->resolver()->startsWithCategoryName('Бакалеяхх'));
        $this->assertFalse($this->resolver()->startsWithCategoryName(''));
    }

    public function test_unavailable_assortment_does_not_claim_the_category_exists(): void
    {
        $resolver = new SubjectResolver(FakeAssortment::unavailable());

        $this->assertFalse($resolver->startsWithCategoryName('Бакалея'));
    }
}
