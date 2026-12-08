<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DroppedProductWordsGuard;
use App\Services\Agent\SubjectResolver;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Слова названия, потерянные в фильтре, не должны превращаться в ответ о другом товаре.
 */
class DroppedProductWordsGuardTest extends TestCase
{
    private function guard(): DroppedProductWordsGuard
    {
        return new DroppedProductWordsGuard(new SubjectResolver(new FakeAssortment));
    }

    /**
     * @param  string|list<string>  $value
     * @return array<string, mixed>
     */
    private function arguments(string|array $value, string $operator = 'words_start'): array
    {
        return ['filters' => [['column' => 'product_name', 'operator' => $operator, 'value' => $value]]];
    }

    public function test_the_live_case_reports_the_size_and_the_purpose_as_lost(): void
    {
        $dropped = $this->guard()->dropped('Ramis 3л гель для стирки', $this->arguments(['ramis', 'гель']));

        $this->assertSame(['3л', 'стирки'], $dropped);
    }

    public function test_a_complete_filter_loses_nothing(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'Ramis 3л гель для стирки',
            $this->arguments(['ramis', '3л', 'гель', 'стирк']),
        ));
    }

    public function test_a_brand_written_in_the_other_alphabet_counts_as_kept(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'Ramis 3л гель для стирки',
            $this->arguments(['рамис', '3 л', 'гель', 'стирк']),
        ));
    }

    public function test_a_size_next_to_a_single_word_filter_is_lost(): void
    {
        $this->assertSame(['0.5л'], $this->guard()->dropped(
            'выручка по виски 0,5 л за месяц',
            $this->arguments('виски', 'word_starts'),
        ));
    }

    public function test_words_about_the_period_and_the_measure_are_not_part_of_the_name(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'какая выручка по товару Ramis гель за последние 3 месяца',
            $this->arguments(['ramis', 'гель']),
        ));
    }

    public function test_a_threshold_in_pieces_is_not_a_size(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'где остаток гель Ramis меньше 5 шт',
            $this->arguments(['ramis', 'гель']),
        ));
    }

    public function test_a_filter_by_another_column_is_not_checked(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'Ramis 3л гель для стирки',
            ['filters' => [['column' => 'category', 'operator' => 'eq', 'value' => 'Бытовая химия']]],
        ));
    }

    public function test_a_call_without_filters_is_not_checked(): void
    {
        $this->assertSame([], $this->guard()->dropped('Ramis 3л гель для стирки', ['period' => 'last_30_days']));
    }

    public function test_a_filter_whose_words_are_not_in_the_question_is_left_to_the_other_guards(): void
    {
        $this->assertSame([], $this->guard()->dropped('выручка за месяц', $this->arguments(['ramis', 'гель'])));
    }

    public function test_a_latin_brand_next_to_the_name_that_is_missing_from_the_filter_is_lost(): void
    {
        $this->assertSame(['zzzqqq'], $this->guard()->dropped(
            'выручка по товару Zzzqqq гель за месяц',
            $this->arguments(['гель']),
        ));
    }

    public function test_a_word_after_the_product_cue_that_is_missing_from_the_filter_is_lost(): void
    {
        $this->assertSame(['зиккурат'], $this->guard()->dropped(
            'выручка по товару Зиккурат гель за месяц',
            $this->arguments(['гель']),
        ));
    }

    public function test_service_words_next_to_the_name_are_not_lost(): void
    {
        $this->assertSame([], $this->guard()->dropped(
            'выручка по товару гель за месяц',
            $this->arguments(['гель']),
        ));
        $this->assertSame([], $this->guard()->dropped(
            'выручка геля за месяц',
            $this->arguments(['гель']),
        ));
    }

    public function test_a_size_after_the_word_na_is_part_of_the_name(): void
    {
        $this->assertSame(['5л'], $this->guard()->dropped('а есть гель на 5 л', $this->arguments('гель', 'word_starts')));
    }

    public function test_a_lost_size_is_put_back_into_the_same_filter(): void
    {
        $repaired = $this->guard()->withDroppedSizes('а есть гель на 5 л', $this->arguments('гель', 'word_starts'));

        $this->assertSame([['column' => 'product_name', 'operator' => 'words_start', 'value' => ['гель', '5л']]], $repaired['filters']);
    }

    public function test_lost_words_are_not_repaired_and_a_complete_call_is_unchanged(): void
    {
        $words = $this->arguments(['ramis', 'гель']);
        $this->assertSame($words, $this->guard()->withDroppedSizes('Ramis гель для стирки', $words));

        $complete = $this->arguments(['ramis', '3л', 'гель', 'стирк']);
        $this->assertSame($complete, $this->guard()->withDroppedSizes('Ramis 3л гель для стирки', $complete));
    }

    public function test_a_size_far_from_the_name_is_still_put_into_the_filter(): void
    {
        $repaired = $this->guard()->withDroppedSizes('а на 10 л есть гель', $this->arguments('гель', 'word_starts'));

        $this->assertSame(['гель', '10л'], $repaired['filters'][0]['value']);
    }

    public function test_a_threshold_is_not_a_size_and_an_existing_size_is_not_duplicated(): void
    {
        $plain = $this->arguments('гель', 'word_starts');
        $this->assertSame($plain, $this->guard()->withDroppedSizes('гель с остатком меньше 5 л', $plain));

        $sized = $this->arguments(['гель', '3л']);
        $this->assertSame($sized, $this->guard()->withDroppedSizes('гель 3 л и ещё на 10 л', $sized));
    }

    public function test_each_of_two_compared_products_is_checked_against_its_own_words(): void
    {
        $question = 'сравни выручку тухм акция и тухм саховат за ноябрь';

        $this->assertSame([], $this->guard()->dropped($question, $this->arguments(['акция', 'тухм'])));
        $this->assertSame([], $this->guard()->dropped($question, $this->arguments(['саховат', 'тухм'])));
    }
}
