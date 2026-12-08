<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Services\Agent\Glossary;
use App\Support\DistributionCenterName;
use PHPUnit\Framework\TestCase;

/**
 * Живой диалог: чат ответил «23 магазина, РЦ в это число не входят», а на «что такое РЦ» не понял вопроса.
 * В витрине признак РЦ не заполнен ни у одной точки, хотя «РЦС1» и «Центральный склад» — не магазины.
 */
final class DistributionCenterNameTest extends TestCase
{
    public function test_centres_and_warehouses_are_told_from_shops_by_name(): void
    {
        foreach (['РЦС1', 'РЦ Сибирский', 'Центральный склад', 'Распределительный центр Юг'] as $name) {
            $this->assertTrue(DistributionCenterName::matches($name), $name);
        }

        foreach (['Магазин Амид- 9', 'Магазин Амид-18 (Ф4 Душанбе7км)', 'Магазин Склад-Маркет', 'Гипермаркет Москва Северный', ''] as $name) {
            $this->assertFalse(DistributionCenterName::matches($name), $name);
        }
    }

    public function test_the_chat_defines_the_terms_it_uses_itself(): void
    {
        $glossary = new Glossary;

        foreach (['что такое РЦ', 'Что такое рц?', 'что значит распределительный центр', 'что такое артикул', 'что такое чек', 'что такое остаток', 'что такое сомони'] as $question) {
            $this->assertNotNull($glossary->definitionFor($question), $question);
        }

        $this->assertStringContainsString('распределительный центр', (string) $glossary->definitionFor('что такое РЦ'));
    }
}
