<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Единицы времени и слова о графиках не называют товар.
 *
 * Живой случай: «дней», «график», «диаграмма» находили в справочнике наименования с тем же началом,
 * и вопрос о выручке за период отвечался выручкой этих товаров.
 */
class TimeAndChartWordsAreNotProductsTest extends TestCase
{
    private function resolver(): SubjectResolver
    {
        $names = [];

        foreach (['День', 'Дней', 'График', 'Диаграмма', 'Гистограмма', 'Недели', 'Месяц'] as $word) {
            foreach (['1 л', '2 л', '3 л', '5 л'] as $size) {
                $names[] = $word.' товар '.$size;
            }
        }

        return new SubjectResolver(new FakeAssortment(names: $names));
    }

    public function test_time_units_and_chart_words_name_no_product(): void
    {
        foreach (['дней', 'дня', 'недели', 'месяц', 'график', 'диаграмма', 'гистограмма'] as $word) {
            $this->assertNull($this->resolver()->resolve($word), $word);
        }
    }

    public function test_questions_with_such_words_name_no_product(): void
    {
        foreach ([
            'покажи график выручки за последние 30 дней',
            'построй диаграмму выручки за 7 дней',
            'гистограмма выручки по неделям за месяц',
        ] as $question) {
            $this->assertNull($this->resolver()->resolve($question), $question);
        }
    }
}
