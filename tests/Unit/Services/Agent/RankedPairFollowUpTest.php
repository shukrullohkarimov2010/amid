<?php

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolution;
use App\Services\Agent\FollowUpResolver;
use App\Services\Agent\QueryPlanner;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «Почему у второго ниже, чем у первого» — вопрос о двух местах прошлого рейтинга.
 *
 * Без прошлого рейтинга чат не мог его разобрать вовсе («не совсем понял вопрос»), а при догадке «второй» — это мог быть
 * любой магазин. Места берутся из рейтинга, который человек видел, номера считает инструмент.
 */
class RankedPairFollowUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(''));
    }

    private function frame(array $arguments): DialogueFrame
    {
        return DialogueFrame::fromPlan(new QueryPlan('run_pivot_query', $arguments, 'Рейтинг', 'тест'), 'топ магазинов по выручке за октябрь');
    }

    /**
     * @return array<string, mixed>
     */
    private function ranking(array $override = []): array
    {
        return $override + [
            'measures' => ['revenue', 'margin'], 'dimensions' => ['warehouse'], 'order_by' => 'revenue', 'order_direction' => 'desc',
            'limit' => 100, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'filters' => [['column' => 'warehouse', 'operator' => 'not_in', 'value' => ['Магазин Амид- 4 (Шелкокомбинат)']]],
        ];
    }

    private function resolve(string $utterance, DialogueFrame $frame): FollowUpResolution
    {
        return (new FollowUpResolver(app(QueryPlanner::class)))->resolve($utterance, $frame, '');
    }

    public function test_two_ordinals_after_a_ranking_become_a_pair_of_its_places(): void
    {
        $resolution = $this->resolve('почему у второго ниже, чем у первого?', $this->frame($this->ranking()));

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $arguments = $resolution->plans[0]->arguments;
        $this->assertSame([1, 2], $arguments['within_top']['places']);
        $this->assertSame(['warehouse'], $arguments['dimensions']);
        $this->assertSame($this->ranking()['filters'], $arguments['within_top']['filters'], 'исключение из рейтинга сохраняется: места те же, что человек видел');
        $this->assertSame('2026-10-01', $arguments['period_start']);
        $this->assertContains('orders_count', $arguments['measures']);
        $this->assertTrue($arguments['explain_pair']);
    }

    public function test_the_order_of_the_words_does_not_matter_for_the_places(): void
    {
        $arguments = $this->resolve('чем отличается третий от первого', $this->frame($this->ranking()))->plans[0]->arguments;

        $this->assertSame([1, 3], $arguments['within_top']['places']);
    }

    public function test_one_ordinal_is_not_a_pair(): void
    {
        $this->assertNotSame(FollowUpResolution::PLANS, $this->resolve('почему у второго так мало?', $this->frame($this->ranking()))->kind);
    }

    public function test_a_series_over_time_has_no_places(): void
    {
        $series = $this->frame($this->ranking(['dimensions' => ['day'], 'filters' => []]));

        $this->assertNotSame(FollowUpResolution::PLANS, $this->resolve('почему у второго ниже, чем у первого?', $series)->kind);
    }
}
