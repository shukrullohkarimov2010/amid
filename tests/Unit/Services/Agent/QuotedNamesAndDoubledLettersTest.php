<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Две ошибки разбора, найденные свежей выборкой вопросов (ни одной из них не было в старых прогонах):
 * число в названии категории принималось за порог, а удвоенная буква в названии показателя делала слово незнакомым.
 */
class QuotedNamesAndDoubledLettersTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    public function test_a_number_inside_a_quoted_category_name_is_not_a_threshold(): void
    {
        $plans = $this->plannerOn(['Магазин Амид- 7 (Ф1 Исфара1)'], ['Творог жирность до 5,4%'])->planAll('количество проданных товаров по категории «Творог жирность до 5,4%» в магазине Амид-7 за ноябрь');

        $this->assertCount(1, $plans);
        $this->assertArrayNotHasKey('materiality', $plans[0]->arguments, '«до 5,4%» — часть названия, а не порог «меньше 5,4».');
        $this->assertContains('quantity', $plans[0]->arguments['measures']);
        $this->assertSame('Творог жирность до 5,4%', collect($plans[0]->arguments['filters'])->firstWhere('column', 'category')['value'] ?? null);
    }

    public function test_a_real_threshold_outside_quotes_still_works(): void
    {
        $plans = $this->plannerOn()->planAll('товары дешевле 5,4 за ноябрь');

        $this->assertSame(5.4, $plans[0]->arguments['materiality'][0]['max_value'] ?? null);
    }

    public function test_a_doubled_letter_in_a_measure_word_is_understood(): void
    {
        foreach (['торговая нацценка в октябре', 'нацценка по категориям за ноябрь'] as $question) {
            $plans = $this->plannerOn()->planAll($question);

            $this->assertNotSame([], $plans, $question);
            $this->assertContains('markup_percent', $plans[0]->arguments['measures'], $question);
        }
    }

    public function test_ordinary_words_with_double_letters_do_not_become_measures(): void
    {
        foreach (['классический лимонад за ноябрь', 'ассортимент по категориям'] as $question) {
            foreach ($this->plannerOn()->planAll($question) as $plan) {
                $this->assertNotContains('markup_percent', (array) ($plan->arguments['measures'] ?? []), $question);
            }
        }
    }

    /**
     * @param  list<string>  $terms
     */
    private function productPlan(array $terms): QueryPlan
    {
        return new QueryPlan('run_pivot_query', ['measures' => ['revenue'], 'filters' => [['column' => 'product_name', 'operator' => 'words_start', 'value' => $terms]]], 'Считаю', 'тест');
    }

    /**
     * «Майнез кальве»: «кальве» нашло товары, а «майнез» (опечатка) тихо выпало из отбора — ответ шёл по всей марке.
     * Слово вплотную к найденному названию, которого нет в данных, называется в ответе.
     */
    public function test_a_word_next_to_the_found_name_that_is_not_in_the_data_is_reported(): void
    {
        $planner = $this->plannerOn();

        $this->assertSame(['лмонад'], $planner->unexplainedProductWords('выручка лмонад бодрость за ноябрь', [$this->productPlan(['бодрость'])]));
    }

    public function test_known_words_service_words_and_far_away_words_are_not_reported(): void
    {
        $planner = $this->plannerOn();

        $this->assertSame([], $planner->unexplainedProductWords('выручка лимонад бодрость за ноябрь', [$this->productPlan(['бодрость'])]), 'лимонад есть в данных');
        $this->assertSame([], $planner->unexplainedProductWords('покажи выручку бодрость', [$this->productPlan(['бодрость'])]), 'служебное слово');
        $this->assertSame([], $planner->unexplainedProductWords('скажи пожалуйста бодрость за ноябрь', [$this->productPlan(['бодрость'])]));
        $this->assertSame([], $planner->unexplainedProductWords('выручка за ноябрь бодрость', [$this->productPlan(['бодрость'])]), 'месяц и показатель рядом с названием — не слова названия');
        $this->assertSame([], $planner->unexplainedProductWords('лмонад бодрость', []), 'без отбора по названию проверять нечего');
        $this->assertSame([], $planner->unexplainedProductWords('выручка за «лмонад» бодрость', [$this->productPlan(['бодрость'])]), 'название в кавычках — как написано');
    }
}
