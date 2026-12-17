<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\TypoCorrector;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAssortment;
use Tests\TestCase;

/**
 * Слово «продаж» с опечаткой исправляется до разбора, а глагол «продали» остаётся глаголом.
 *
 * «Себестоимость подаж» читалась названием товара: отбор шёл по слову «подар…», и ответ был про корзины для подарков.
 */
class MeasureWordTypoCorrectionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function questions(): array
    {
        return [
            'пропущена буква' => ['себестоимость подаж в ноябре', 'себестоимость продаж в ноябре'],
            'лишняя буква' => ['сумма проодаж за октябрь', 'сумма продаж за октябрь'],
            'верное слово' => ['продажи за ноябрь', 'продажи за ноябрь'],
            'глагол' => ['что продали вчера', 'что продали вчера'],
            'причастие' => ['товар продан', 'товар продан'],
            'выручка' => ['выручка за ноябрь', 'выручка за ноябрь'],
            'прибыль' => ['прибыль от продаж', 'прибыль от продаж'],
        ];
    }

    #[DataProvider('questions')]
    public function test_only_a_mistyped_measure_word_is_corrected(string $question, string $expected): void
    {
        $this->assertSame($expected, (new TypoCorrector(new FakeAssortment))->correct($question)['text']);
    }
}
