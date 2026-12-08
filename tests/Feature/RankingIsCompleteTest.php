<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\DTO\ToolCall;
use App\Services\Agent\AgentService;
use ReflectionClass;
use Tests\TestCase;

/**
 * «Топ 5 товаров по выручке» отвечался двумя строками и общим итогом: три позиции из пяти в ответе
 * отсутствовали. Недостающие строки рейтинга приложение дописывает само, из результата инструмента.
 */
final class RankingIsCompleteTest extends TestCase
{
    /** @param array<int, array<string, mixed>> $rows */
    private function pivotCall(array $rows, int $limit, bool $truncated = true): ToolCall
    {
        return new ToolCall('1', 'run_pivot_query', ['limit' => $limit], [
            'success' => true,
            'data' => [
                'dimensions' => ['product_name'],
                'rows' => $rows,
                'truncated' => $truncated,
                'measures' => ['revenue' => ['label' => 'Выручка', 'unit' => 'RUB', 'additive' => true]],
            ],
        ]);
    }

    private function complete(string $answer, ToolCall $call): string
    {
        $agent = app(AgentService::class);
        $method = (new ReflectionClass($agent))->getMethod('withCompleteRanking');
        $method->setAccessible(true);

        return (string) $method->invoke($agent, $answer, [$call]);
    }

    /** @return array<int, array<string, mixed>> */
    private function five(): array
    {
        return [
            ['product_name' => 'Швабра «Хозяйский Двор» большой', 'revenue' => 8_432_767.09],
            ['product_name' => 'Пиво «Купаж» 0,33 л', 'revenue' => 5_956_917.27],
            ['product_name' => 'Мыло жидкое «Сияние Плюс» 250 мл', 'revenue' => 4_100_000.5],
            ['product_name' => 'Сардельки «Селянка» 500 г', 'revenue' => 3_300_000.0],
            ['product_name' => 'Вино «Хмельной Двор» 5 лет', 'revenue' => 2_775_041.96],
        ];
    }

    public function test_the_missing_rows_of_a_five_row_ranking_are_added(): void
    {
        $answer = 'Лидирует швабра «Хозяйский Двор» большой (8 432 767,09), вторым идёт пиво «Купаж» 0,33 л.';

        $result = $this->complete($answer, $this->pivotCall($this->five(), 5));

        $this->assertStringContainsString('Полный рейтинг (5)', $result);
        $this->assertStringContainsString('3. Мыло жидкое «Сияние Плюс» 250 мл — 4 100 000,50 ₽', $result);
        $this->assertStringContainsString('4. Сардельки «Селянка» 500 г', $result);
    }

    public function test_a_complete_answer_is_left_alone(): void
    {
        $answer = implode('; ', array_column($this->five(), 'product_name'));

        $this->assertSame($answer, $this->complete($answer, $this->pivotCall($this->five(), 5)));
    }

    public function test_an_ordinary_listing_is_not_touched(): void
    {
        $answer = 'Лидирует швабра.';

        $this->assertSame($answer, $this->complete($answer, $this->pivotCall($this->five(), 20)), 'Не рейтинг из названного числа.');
        $this->assertSame($answer, $this->complete($answer, $this->pivotCall($this->five(), 5, false)), 'Перечень не усечён.');
    }

    /**
     * «Чаще всего возвращали» — число документов: «629,00 шт» читалось как штуки товара, а их 2 142.
     */
    public function test_a_count_of_documents_is_a_whole_number_without_a_unit(): void
    {
        $call = new ToolCall('1', 'run_pivot_query', ['limit' => 3], [
            'success' => true,
            'data' => [
                'dimensions' => ['product_name'],
                'rows' => [
                    ['product_name' => 'Пакет Амид 10кг', 'documents_count' => 629.0],
                    ['product_name' => 'Пакет Амид 5кг', 'documents_count' => 384.0],
                    ['product_name' => 'Газированный напиток RC', 'documents_count' => 1175.0],
                ],
                'truncated' => true,
                'measures' => ['documents_count' => ['label' => 'Количество документов', 'unit' => 'шт', 'additive' => true]],
            ],
        ]);

        $result = $this->complete('Чаще всего возвращали пакет.', $call);

        $this->assertStringContainsString('1. Пакет Амид 10кг — 629', $result);
        $this->assertStringNotContainsString('629,00', $result);
        $this->assertStringNotContainsString('629 шт', $result);
        $this->assertStringContainsString('3. Газированный напиток RC — 1 175', $result);
    }
}
