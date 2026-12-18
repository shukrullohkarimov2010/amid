<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\DTO\Agent\QueryPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPlannerOnFakeAssortment;
use Tests\TestCase;

/**
 * Цена товара в каждом магазине и цена рядом с перечнем брендов.
 *
 * Найдено живыми вопросами: «сколько стоит 1 банка горошка на магазинах» уходило в справочник номенклатуры (одна цена на весь
 * список), слово «банка» принималось за товар, а «на магазинах» и марка терялись молча; «покажи все бренды и сколько стоит»
 * отвечало таблицей без цены и фразой «данных по ценам нет».
 */
class PricePerStoreTest extends TestCase
{
    use BuildsPlannerOnFakeAssortment;

    private function onlyPlan(string $question): QueryPlan
    {
        $plans = $this->plannerOn()->planAll($question);

        $this->assertCount(1, $plans, $question.' '.json_encode(array_map(static fn ($plan): array => [$plan->tool, $plan->arguments, $plan->rationale], $plans), JSON_UNESCAPED_UNICODE));

        return $plans[0];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function perStoreQuestions(): array
    {
        return [
            'на магазинах' => ['сколько стоит лимонад на магазинах'],
            'по магазинам' => ['цена лимонада по магазинам'],
            'в каждом магазине' => ['почём лимонад в каждом магазине'],
            'единица в вопросе' => ['сколько стоит 1 банка лимонада на магазинах'],
            'за штуку' => ['цена лимонада за штуку по магазинам'],
        ];
    }

    #[DataProvider('perStoreQuestions')]
    public function test_a_price_by_store_question_gets_the_realised_unit_price_for_each_store(string $question): void
    {
        $plan = $this->onlyPlan($question);

        $this->assertSame('run_pivot_query', $plan->tool);
        $this->assertArrayNotHasKey('table', $plan->arguments, 'цена продажи считается по продажам, а не по справочнику');
        $this->assertSame(['average_price', 'quantity'], $plan->arguments['measures']);
        $this->assertContains('warehouse', $plan->arguments['dimensions']);
        $this->assertSame('лимонад', $plan->arguments['filters'][0]['value'] ?? null, 'товар назван словом «лимонад», а не единицей «банка»');
        $this->assertTrue($plan->arguments['list_page']);
        $this->assertTrue($plan->periodIsDeliberate);
        $this->assertSame('last_30_days', $plan->arguments['period']);
        $this->assertArrayHasKey('within_top', $plan->arguments, 'группа раскладывается по самым продаваемым позициям, а не сливается в одну цену');
        $this->assertSame(5, $plan->arguments['within_top']['limit']);
    }

    public function test_a_named_period_is_kept(): void
    {
        $plan = $this->onlyPlan('сколько стоит лимонад по магазинам в ноябре');

        $this->assertSame('2026-11-01', $plan->arguments['period_start'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function notPerStoreQuestions(): array
    {
        return [
            'цена одного товара' => ['сколько стоит лимонад'],
            'один магазин' => ['сколько стоит лимонад в магазине Гипермаркет Юг'],
            'выручка по магазинам' => ['выручка лимонада по магазинам'],
            'себестоимость' => ['себестоимость лимонада по магазинам'],
            'самый дорогой' => ['самый дорогой лимонад по магазинам'],
        ];
    }

    #[DataProvider('notPerStoreQuestions')]
    public function test_other_questions_keep_their_own_planners(string $question): void
    {
        foreach ($this->plannerOn()->planAll($question) as $plan) {
            $this->assertNotSame(['average_price', 'quantity'], $plan->arguments['measures'] ?? null, $question);
        }
    }

    public function test_the_price_is_added_to_a_list_of_brands_when_the_question_asks_for_it(): void
    {
        $with = $this->onlyPlan('покажи все бренды лимонада и сколько стоит');
        $without = $this->onlyPlan('покажи все бренды лимонада');

        $this->assertContains('average_price', $with->arguments['measures']);
        $this->assertStringContainsString('Цена за единицу спрошена', $with->focus);
        $this->assertNotContains('average_price', $without->arguments['measures'] ?? []);
    }

    public function test_cost_is_not_a_price_question(): void
    {
        $plan = $this->onlyPlan('покажи все бренды лимонада и себестоимость');

        $this->assertNotContains('average_price', $plan->arguments['measures'] ?? []);
    }
}
