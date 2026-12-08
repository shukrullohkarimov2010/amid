<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Глагол просьбы и служебное слово не становятся названием товара.
 *
 * Живой случай: «составь на месяц ноябрь…» — «составь» дало основу «соста», та нашла несколько наименований,
 * и вопрос о выручке магазина отвечался «за выбранный период данных нет».
 */
class RequestWordsAreNotProductsTest extends TestCase
{
    private function resolver(): SubjectResolver
    {
        $names = [];

        foreach (['составь', 'построй', 'найди', 'после', 'самый', 'тренд', 'сеть', 'таблица'] as $word) {
            foreach (['1 л', '2 л', '3 л', '5 л'] as $size) {
                $names[] = mb_convert_case($word, MB_CASE_TITLE).' товар '.$size;
            }
        }

        return new SubjectResolver(new FakeAssortment(names: $names));
    }

    public function test_request_verbs_and_service_words_name_no_product(): void
    {
        foreach (['составь', 'построй', 'найди', 'после', 'самый', 'тренд', 'сеть', 'таблица', 'таблицу'] as $word) {
            $this->assertNull($this->resolver()->resolve($word), $word);
        }
    }

    public function test_the_whole_question_names_no_product_either(): void
    {
        $this->assertNull($this->resolver()->resolve('составь на месяц ноябрь каждый день сколько принесла выручка'));
    }
}
