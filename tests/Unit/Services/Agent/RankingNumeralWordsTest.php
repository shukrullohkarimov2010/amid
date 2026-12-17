<?php

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\QueryPlanner;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Число позиций рейтинга словом — это длина рейтинга, а не название товара.
 *
 * «Пять лучших магазинов» получало отбор по товарам на «пять», и рейтинг магазинов превращался в одну строку
 * «1 ед.» по несуществующему товару. Слово-число обязано стать цифрой до всякого разбора, где бы оно ни стояло.
 */
class RankingNumeralWordsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(''));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function questions(): array
    {
        return [
            'число перед словом рейтинга' => ['пять лучших магазинов за октябрь по продажам', 5],
            'число после «первые»' => ['рейтинг магазинов за октябрь, первые пять', 5],
            'число после «топ»' => ['топ пять магазинов за октябрь', 5],
            'число после «лучшие»' => ['лучшие три магазина по марже за октябрь', 3],
            'первые десять' => ['первые десять категорий по выручке за ноябрь', 10],
            'цифрой' => ['топ 5 магазинов за октябрь', 5],
            'худшие' => ['три худших магазина за ноябрь', 3],
        ];
    }

    #[DataProvider('questions')]
    public function test_the_number_of_places_is_read_and_is_not_a_product_filter(string $question, int $places): void
    {
        $arguments = app(QueryPlanner::class)->planAll($question)[0]->arguments;

        $this->assertSame($places, $arguments['limit'] ?? null);

        foreach ($arguments['filters'] ?? [] as $filter) {
            $this->assertNotSame('product_name', $filter['column'], 'число позиций не должно становиться отбором по товару');
        }
    }
}
