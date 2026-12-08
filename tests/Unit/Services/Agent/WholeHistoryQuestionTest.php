<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\TestCase;

/**
 * «Всего» и «за всё время» — вся история, а не окно по умолчанию.
 *
 * «Сколько заказов всего» отвечалось числом за последние тридцать дней:
 * 5 145 вместо 176 796. Окно в ответе названо, но человек, написавший
 * «всего», окна не просил — и вопрос отвечен не тем числом.
 */
class WholeHistoryQuestionTest extends TestCase
{
    private QueryPlanner $planner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-13');

        $this->planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver(new FakeAssortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function overall(): array
    {
        return [
            'сколько заказов всего' => ['сколько заказов всего'],
            'сколько всего заказов' => ['сколько всего заказов было'],
            'за всё время' => ['какая выручка за всё время'],
            'за все время' => ['какая маржа за все время'],
            'за весь период' => ['сколько чеков за весь период'],
        ];
    }

    #[DataProvider('overall')]
    public function test_a_whole_history_question_is_not_cut_to_the_default_window(string $question): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        $this->assertNotNull($plan, "Нет плана для «{$question}».");
        $this->assertSame('all_time', $plan->arguments['period'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notOverall(): array
    {
        return [
            'больше всего' => ['какой товар продаётся больше всего'],
            'меньше всего' => ['какой склад продал меньше всего за месяц'],
            'прежде всего' => ['что прежде всего влияет на выручку'],
            'вчера' => ['сколько всего чеков было вчера'],
            'явный месяц' => ['сколько всего заказов в июле 2026'],
        ];
    }

    #[DataProvider('notOverall')]
    public function test_an_ordinary_use_of_the_word_does_not_widen_the_window(string $question): void
    {
        $plan = $this->planner->planAll($question)[0] ?? null;

        if ($plan !== null) {
            $this->assertNotSame('all_time', $plan->arguments['period'] ?? null, "«{$question}» расширено до всей истории.");
        }

        $this->addToAssertionCount(1);
    }
}
