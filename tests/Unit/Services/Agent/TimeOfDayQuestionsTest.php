<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DataGapAdvisor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Время суток в вопросе: у продажи в витрине только дата, и об этом нужно сказать, а не искать товар «утра».
 *
 * Живой вопрос «покажи на время от 06:00 до 00:00» отвечался расчётом по несуществующему складу, а «продажи с 8 утра до 5 вечера»
 * уходили в отбор по названию товара. Признак — смысл («часы на циферблате», «8 утра», «по часам»), а не список фраз.
 */
class TimeOfDayQuestionsTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function timeQuestions(): array
    {
        return [
            'от и до на циферблате' => ['покажи на время от 06:00 до 00:00'],
            'восемь утра — пять вечера' => ['покажи продажи с 8 утра до 5 вечера'],
            'с часами' => ['выручка с 8 часов утра до 17 часов за ноябрь'],
            'два часа дня' => ['сколько продали после 2 часов дня'],
            'после времени' => ['продажи после 18:30 по магазину 5'],
            'по часам' => ['выручка по часам за ноябрь'],
            'почасовая' => ['почасовая выручка магазина 8'],
            'утром' => ['сколько продали утром'],
            'вечером' => ['что покупают вечером'],
            'ночью' => ['продажи ночью'],
            'до обеда' => ['выручка до обеда за вчера'],
            'час пик' => ['в час пик сколько чеков'],
        ];
    }

    #[DataProvider('timeQuestions')]
    public function test_a_time_of_day_request_gets_an_honest_answer_instead_of_a_calculation(string $question): void
    {
        $advisor = new DataGapAdvisor;
        $gap = $advisor->find($question);

        $this->assertNotNull($gap, $question);
        $answer = $advisor->answer($gap);
        $this->assertStringContainsString('есть дата и нет времени', $answer);
        $this->assertStringContainsString('по дням и дням недели', $answer);
        $this->assertStringContainsString('времени чека', $answer);
        $this->assertStringContainsString('нужно завести', $answer);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notTimeQuestions(): array
    {
        return [
            'дата с точкой' => ['выручка за 10.12.2026'],
            'месяц' => ['выручка за ноябрь по магазинам'],
            'по дням' => ['динамика выручки по дням за октябрь'],
            'по дням недели' => ['продажи по дням недели'],
            'товар часы' => ['сколько продали часов Casio в ноябре'],
            'число с процентом' => ['доля категории 8 процентов'],
            'заказы по часам' => ['сколько заказов по часам оформления заказа'],
            'период' => ['выручка за последние 30 дней'],
            'последним днём' => ['продажи за последний день месяца'],
        ];
    }

    #[DataProvider('notTimeQuestions')]
    public function test_ordinary_questions_are_not_taken_for_a_time_of_day_request(string $question): void
    {
        $gap = (new DataGapAdvisor)->find($question);

        $this->assertTrue($gap === null || ! str_contains((string) ($gap['answer'] ?? $gap['missing']), 'есть дата и нет времени'), $question);
    }
}
