<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\QueryPlanner;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Показатель, названный с опечаткой, — всё ещё названный показатель.
 *
 * Живой вопрос: «сколько прябили принесли напитки». Слово написано с двумя
 * перепутанными буквами, словарь его не узнал, и вопрос ушёл в умолчание —
 * выручку. Ответ пришёл честный по форме («принесли выручку
 * 21 648 610,66 ₽»), с настоящими числами и не о той величине, о которой
 * спросили: прибыль по тем же напиткам 5 578 275,96 ₽, вчетверо меньше.
 *
 * Отличить опечатку от обычного слова расстоянием нельзя: «покупатели»
 * отстоят от «покупают» ровно на столько же, на сколько «прябили»
 * от «прибыли». Различие в том, ЧТО перепутано — гласная не того ряда,
 * а не согласная, — и рубеж стоит именно на этом.
 */
class MeasureTypoTest extends TestCase
{
    private function measure(string $question): ?string
    {
        $method = new ReflectionMethod(QueryPlanner::class, 'measureDespiteATypo');
        $method->setAccessible(true);

        return $method->invoke(app(QueryPlanner::class), $question);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function typos(): array
    {
        return [
            'прябили' => ['сколько прябили принесли напитки', 'margin'],
            'прыбиль' => ['какая прыбиль по напиткам', 'margin'],
            'вырутка' => ['какая вырутка за месяц', 'revenue'],
            'вырычка' => ['покажи вырычку за неделю', 'revenue'],
        ];
    }

    /**
     * @dataProvider typos
     */
    public function test_a_mistyped_measure_is_still_recognised(string $question, string $measure): void
    {
        $this->assertSame($measure, $this->measure($question));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ordinaryWords(): array
    {
        return [
            // Отстоят от основ показателей на то же расстояние, что и опечатки,
            // и показателем не являются.
            'покупатели' => ['на что смотрят покупатели вувузел — на вкус или на объём'],
            'продукты' => ['сколько товаров в отделе свежие продукты'],
            'покупают' => ['что покупают вместе с хлебом'],
            'возврат' => ['как оформить возврат товара от покупателя'],
            'залежались' => ['какие продукты залежались'],
        ];
    }

    /**
     * @dataProvider ordinaryWords
     */
    public function test_an_ordinary_word_is_not_taken_for_a_measure(string $question): void
    {
        $this->assertNull($this->measure($question));
    }

    /**
     * Верное написание разбирается обычным путём и сюда не доходит.
     */
    public function test_a_correctly_spelled_measure_reaches_the_plan(): void
    {
        $planner = app(QueryPlanner::class);

        $this->assertSame(['margin'], $planner->planAll('сколько прибыли принесли напитки')[0]->arguments['measures']);
        $this->assertSame(['revenue'], $planner->planAll('какая выручка по напиткам')[0]->arguments['measures']);
    }

    /**
     * Описка в окончании до разбора опечаток не доходит вовсе: основа
     * в таком слове стоит целиком, и его узнаёт обычный словарь.
     */
    public function test_a_wrong_ending_is_caught_by_the_ordinary_lookup(): void
    {
        $this->assertSame(
            ['revenue'],
            app(QueryPlanner::class)->planAll('покажи выручко за неделю')[0]->arguments['measures'],
        );
    }

    /**
     * Опечатка доходит до плана, а не остаётся находкой разбора.
     */
    public function test_the_typo_reaches_the_plan(): void
    {
        $plan = app(QueryPlanner::class)->planAll('сколько прябили принесли напитки')[0];

        $this->assertSame(['margin'], $plan->arguments['measures']);
    }
}
