<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Фасовка из вопроса доходит до фильтра: «Рамис 3л» и «Рамис 1л» — разные товары.
 *
 * Разбор слов отбрасывал цифры, и вопрос про гель на 3 литра отвечался суммой по всем фасовкам,
 * а при отсутствии такой фасовки — суммой по другим, как будто спрошенный товар нашёлся.
 */
class SubjectSizeTest extends TestCase
{
    private function resolver(): SubjectResolver
    {
        return new SubjectResolver(new FakeAssortment(names: [
            'Гель для стирки Рамис 1л Универсальный',
            'Гель для стирки Рамис 3л Универсальный',
            'Гель для стирки Рамис 3л для белого белья',
            'Гель для стирки Persil 1,69л роза',
            'Виски «Виноградник» 0,5 л',
            'Виски «Виноградник» 0,7 л',
            'Виски «Виноградник» 1 л',
        ]));
    }

    /**
     * @return list<string>
     */
    private function terms(string $question): array
    {
        return $this->resolver()->resolve($question)?->terms() ?? [];
    }

    public function test_a_size_next_to_the_product_goes_into_the_filter(): void
    {
        $this->assertContains('3л', $this->terms('Ramis 3л гель для стирки'));
        $this->assertContains('3л', $this->terms('выручка Ramis 3 л гель'));
    }

    public function test_a_decimal_size_keeps_its_separator(): void
    {
        $this->assertContains('0,5л', $this->terms('выручка по виски виноградник 0,5 л'));
    }

    public function test_a_size_that_does_not_exist_still_goes_into_the_filter(): void
    {
        // Отбор станет пустым и честно скажет «такого товара нет», а не подставит другую фасовку.
        $this->assertContains('9л', $this->terms('Ramis 9л гель для стирки'));
    }

    public function test_a_threshold_in_kilograms_is_not_a_size(): void
    {
        $this->assertNotContains('100кг', $this->terms('остаток больше 100 кг по товару Ramis гель'));
    }

    public function test_a_question_without_a_size_is_unchanged(): void
    {
        $this->assertSame([], array_values(array_filter(
            $this->terms('Ramis гель'),
            static fn (string $term): bool => preg_match('/\d/', $term) === 1,
        )));
    }
}
