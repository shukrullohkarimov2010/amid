<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Agent\DialogueFrame;
use App\Services\Agent\FollowUpResolution;
use App\Services\Agent\FollowUpResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Уточнение после «покажи чек» правит показ чека, а не начинает новый вопрос.
 *
 * Найдено живым диалогом: после показа чека реплика «покажи на магазин 5» отвечалась справкой о магазине (площадь, код),
 * хотя речь шла о чеках этого магазина.
 */
class ReceiptFollowUpTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    private const STORES = ['Магазин Амид- 5 (19 мкр.)', 'Магазин Амид-15 (Центр)', 'Магазин Амид-18 (Ф4 Душанбе7км)'];

    private function frame(): DialogueFrame
    {
        $plan = new QueryPlan('show_receipt', ['total_gt' => 1500, 'period' => 'last_30_days', 'limit' => 1], 'Нахожу чек', 'просьба показать чек');

        return DialogueFrame::fromPlan($plan, 'покажи один чек на сумму больше 1500', 'ru', 'ok', '');
    }

    private function resolve(string $utterance): FollowUpResolution
    {
        return (new FollowUpResolver($this->plannerOn(self::STORES)))->resolve($utterance, $this->frame(), '');
    }

    public function test_a_store_named_after_a_receipt_filters_the_receipt(): void
    {
        $resolution = $this->resolve('покажи на магазин 5');

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind);
        $plan = $resolution->plans[0];
        $this->assertSame('show_receipt', $plan->tool);
        $this->assertSame('Магазин Амид- 5 (19 мкр.)', $plan->arguments['warehouse']);
        $this->assertSame(1500, (int) $plan->arguments['total_gt'], 'порог прошлого вопроса сохраняется');
        $this->assertContains('магазин', $resolution->changes);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: mixed}>
     */
    public static function edits(): array
    {
        return [
            'новый порог' => ['а больше 2000', 'total_gt', 2000.0],
            'порог снизу' => ['покажи меньше 300', 'total_lt', 300.0],
            'число чеков' => ['покажи 5 чеков', 'limit', 5],
        ];
    }

    #[DataProvider('edits')]
    public function test_the_threshold_and_the_count_are_edited_in_place(string $utterance, string $key, mixed $expected): void
    {
        $resolution = $this->resolve($utterance);

        $this->assertSame(FollowUpResolution::PLANS, $resolution->kind, $utterance);
        $this->assertEquals($expected, $resolution->plans[0]->arguments[$key] ?? null, $utterance);
        $this->assertSame('show_receipt', $resolution->plans[0]->tool);
    }

    public function test_a_new_threshold_replaces_the_opposite_bound(): void
    {
        $arguments = $this->resolve('покажи меньше 300')->plans[0]->arguments;

        $this->assertArrayNotHasKey('total_gt', $arguments);
        $this->assertEquals(300, $arguments['total_lt']);
    }

    public function test_a_phrase_that_names_nothing_to_change_is_not_taken_for_an_edit(): void
    {
        $this->assertSame(FollowUpResolution::NONE, $this->resolve('спасибо')->kind);
    }
}
