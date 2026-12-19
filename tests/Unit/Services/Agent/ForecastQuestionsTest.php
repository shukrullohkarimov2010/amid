<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\DataGapAdvisor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Вопрос о будущем не отвечается числом из прошлого: прогнозов система не строит и говорит об этом.
 *
 * Признак — будущее время при показателе, а не список фраз: «примерно сколько будет выручка в январе» понималось как
 * выручка за январь прошлого года, где данных нет. Рядом проверяется, что вопросы о фактах и арифметика этот ответ не получают.
 */
class ForecastQuestionsTest extends TestCase
{
    private DataGapAdvisor $advisor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->advisor = new DataGapAdvisor;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function forecasts(): array
    {
        return [
            'примерно сколько будет выручка в январе' => ['Примерно сколько будет выручка в январе?'],
            'оборот в следующем месяце' => ['Какой будет оборот в следующем месяце'],
            'продажи будут расти' => ['будут ли продажи расти'],
            'маржа получится' => ['Какая маржа получится в марте'],
            'маржа за следующий месяц' => ['сколько будет маржа за следующий месяц'],
            'выручка составит' => ['какой составит выручка в феврале'],
            'показатель впереди глагола' => ['выручка в апреле какой будет'],
        ];
    }

    #[DataProvider('forecasts')]
    public function test_a_question_in_the_future_tense_is_not_answered_with_a_past_number(string $question): void
    {
        $gap = $this->advisor->find($question);

        $this->assertNotNull($gap, $question);
        $this->assertStringContainsString('Прогнозов я не строю', (string) $gap['answer']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function facts(): array
    {
        return [
            'выручка за прошлый месяц' => ['Какая выручка была в январе'],
            'арифметика с числом' => ['Сколько будет 15 процентов от выручки за ноябрь'],
            'закрытый месяц с «за»' => ['Сколько будет выручка за ноябрь?'],
            'прошедшее время' => ['какой был оборот вчера'],
            'будет в другом смысле' => ['Сколько будет стоить доставка'],
            'обычный вопрос' => ['Выручка по магазинам за октябрь'],
        ];
    }

    #[DataProvider('facts')]
    public function test_a_question_about_a_fact_or_arithmetic_is_not_taken_for_a_forecast(string $question): void
    {
        $gap = $this->advisor->find($question);

        $this->assertTrue($gap === null || ! str_contains((string) ($gap['answer'] ?? ''), 'Прогнозов я не строю'), $question);
    }
}
