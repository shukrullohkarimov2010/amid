<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use PHPUnit\Framework\TestCase;

class IntentClassifierTest extends TestCase
{
    private IntentClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new IntentClassifier;
    }

    public function test_classifies_sales_query_with_high_confidence(): void
    {
        $result = $this->classifier->classify('какой шампунь лучше продается на 400мл');

        $this->assertSame(IntentClassifier::INTENT_SALES, $result['intent']);
        $this->assertGreaterThanOrEqual(0.7, $result['confidence']);
    }

    public function test_classifies_inventory_query(): void
    {
        $result = $this->classifier->classify('сколько на складе гвоздей 100мм');

        $this->assertSame(IntentClassifier::INTENT_INVENTORY, $result['intent']);
    }

    public function test_classifies_nomenclature_query(): void
    {
        $result = $this->classifier->classify('какой артикул у синей изоленты шириной 20мм');

        $this->assertSame(IntentClassifier::INTENT_NOMENCLATURE, $result['intent']);
    }

    public function test_graceful_degradation_for_general_query(): void
    {
        $result = $this->classifier->classify('привет как дела');

        $this->assertSame(IntentClassifier::INTENT_GENERAL, $result['intent']);
        $this->assertLessThan(0.5, $result['confidence']);
    }

    public function test_case_insensitive_classification(): void
    {
        $result = $this->classifier->classify('ПРОДАЖИ ЗА МЕСЯЦ');

        $this->assertSame(IntentClassifier::INTENT_SALES, $result['intent']);
    }

    /**
     * Вопрос о позициях магазина — про остатки.
     *
     * Формулировка «сколько позиций в Казани и сколько закончилось» уходила
     * в general с нулевой уверенностью, и подсказка по выбору инструмента
     * получалась общей — а с ней модель после верного первого вызова
     * уходила искать посторонний товар.
     */
    public function test_classifies_a_question_about_shop_positions_as_inventory(): void
    {
        $result = $this->classifier->classify('Сколько позиций в Казани и сколько закончилось?');

        $this->assertSame(IntentClassifier::INTENT_INVENTORY, $result['intent']);
        $this->assertGreaterThanOrEqual(0.5, $result['confidence']);
    }
}
