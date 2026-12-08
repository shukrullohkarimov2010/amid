<?php

namespace Tests\Feature;

use App\Services\Agent\AgentService;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Период, выбранный на панели, не спорит со словами вопроса.
 *
 * Живой случай: «составь на месяц ноябрь каждый день…» с выбранными 27.11–03.12 отвечался про ноябрь
 * и «данных за остальные дни нет», хотя посчитан был выбранный отрезок.
 */
class ChosenPeriodQuestionTest extends TestCase
{
    private function stripped(string $question, ?array $override): string
    {
        $agent = app(AgentService::class);
        (new ReflectionProperty($agent, 'periodOverride'))->setValue($agent, $override);

        return (new ReflectionMethod($agent, 'withoutOwnPeriod'))->invoke($agent, $question);
    }

    /** @return array{start: string, end: string} */
    private function chosen(): array
    {
        return ['start' => '2026-11-27', 'end' => '2026-12-03'];
    }

    public function test_the_months_and_turns_about_a_period_are_removed_when_dates_are_chosen(): void
    {
        $this->assertSame(
            'составь каждый день сколько принесла выручка магазин (период: 27.11.2026 – 03.12.2026)',
            $this->stripped('составь на месяц ноябрь каждый день сколько принесла выручка магазин (период: 27.11.2026 – 03.12.2026)', $this->chosen()),
        );
        $this->assertSame('выручка по товару Ramis гель', $this->stripped('выручка за последние 30 дней по товару Ramis гель', $this->chosen()));
        $this->assertSame('продажи и', $this->stripped('продажи вчера и сегодня', $this->chosen()));
    }

    public function test_the_store_name_and_the_chosen_dates_survive(): void
    {
        $text = $this->stripped('Магазин Амид-11 (32 мкр.) выручка за ноябрь (период: 27.11.2026 – 03.12.2026)', $this->chosen());

        $this->assertStringContainsString('Магазин Амид-11 (32 мкр.)', $text);
        $this->assertStringContainsString('(период: 27.11.2026 – 03.12.2026)', $text);
        $this->assertStringNotContainsString('ноябр', $text);
    }

    public function test_without_chosen_dates_the_question_is_untouched(): void
    {
        $question = 'составь на месяц ноябрь каждый день выручка';

        $this->assertSame($question, $this->stripped($question, null));
    }

    public function test_a_word_that_only_looks_like_a_month_is_kept(): void
    {
        $this->assertSame('выручка по товару мартини', $this->stripped('выручка по товару мартини', $this->chosen()));
    }
}
