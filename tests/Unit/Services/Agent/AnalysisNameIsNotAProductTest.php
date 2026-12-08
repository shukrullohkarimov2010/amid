<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * «ABC-анализ» — название разбора. Прежде «abc» уходило в отбор по наименованию, и разбор всего ассортимента
 * считался по нескольким товарам с таким началом названия.
 */
final class AnalysisNameIsNotAProductTest extends TestCase
{
    private function resolver(): SubjectResolver
    {
        // Основа считается товаром от трёх наименований: меньшее число — случайное совпадение.
        return new SubjectResolver(new FakeAssortment(names: [
            'ABC паста 100 г', 'ABC паста 200 г', 'ABC паста 300 г', 'Молоко 1 л', 'Молоко 2 л', 'Молоко 3 л',
        ]));
    }

    public function test_the_name_of_the_analysis_is_not_taken_for_a_product(): void
    {
        foreach (['ABC анализ за ноябрь', 'abc-анализ товаров', 'АВС анализ', 'сделай abc xyz анализ', 'какие товары в группе abc'] as $question) {
            $this->assertNull($this->resolver()->resolve($question), $question);
        }

        $this->assertSame('молок', $this->resolver()->resolve('ABC анализ молока')?->term);
    }

    public function test_the_same_letters_without_an_analysis_may_still_name_a_product(): void
    {
        $this->assertNotNull($this->resolver()->resolve('выручка паста ABC'));
    }
}
