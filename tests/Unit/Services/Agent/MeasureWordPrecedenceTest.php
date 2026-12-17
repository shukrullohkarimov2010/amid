<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\QueryPlanner;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Показатель вопроса определяется словом-показателем, а не общим «продаж».
 *
 * «Маржа продаж», «прибыль от продаж», «себестоимость продаж» называют предмет разговора («продажи»), а величину —
 * маржу, прибыль, себестоимость. Общее слово побеждало конкретное и в верной орфографии, и особенно с опечаткой:
 * ответ приходил выручкой, уверенный, с настоящими числами и о другой величине.
 */
class MeasureWordPrecedenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(''));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function questions(): array
    {
        return [
            'маржа продаж' => ['валовая маржа продаж за ноябрь', 'margin'],
            'прибыль от продаж' => ['прибыль от продаж за ноябрь', 'margin'],
            'себестоимость продаж' => ['себестоимость продаж за ноябрь', 'cost'],
            'пропущена буква' => ['себестоиость продаж за ноябрь', 'cost'],
            'буквы переставлены' => ['сеебстоимость продаж за ноябрь', 'cost'],
            'только продажи' => ['продажи за ноябрь', 'revenue'],
            'динамика продаж' => ['динамика продаж по неделям за октябрь', 'revenue'],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_named_measure_wins_over_the_general_word_sales(string $question, string $measure): void
    {
        $this->assertSame($measure, app(QueryPlanner::class)->recognized($question)['measure'] ?? null);
    }
}
