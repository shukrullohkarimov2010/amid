<?php

namespace Tests\Unit\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\DTO\Analytics\PivotSpec;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\QueryCompiler;
use App\Support\WordStart;
use Tests\TestCase;

/**
 * Совпадение с началом слова — и одно правило на счёт и на отбор.
 *
 * Справочник принимал предмет, считая совпадения по началу слова, а отбор
 * искал вхождение подстроки. Живой вопрос «есть ли в наличии кока-кола»
 * получал ответ «товаров с названием „кола“ нет; поиск вернул 10 позиций
 * (например, шоколад и халва)» — сам себе противоречащий: «кола» стоит
 * внутри слова «шоколад», и таких позиций в справочнике 131 из 188.
 */
class WordStartFilterTest extends TestCase
{
    private function compiler(): QueryCompiler
    {
        return app(QueryCompiler::class);
    }

    public function test_the_pattern_demands_a_word_boundary_on_the_left(): void
    {
        $pattern = '/'.str_replace('/', '\/', WordStart::pattern('кола')).'/u';

        $this->assertSame(1, preg_match($pattern, mb_strtolower('Кола «Газировка №1» 2 л')));
        $this->assertSame(0, preg_match($pattern, mb_strtolower('Шоколад молочный «Ваниль» 90 г')));

        $juice = '/'.str_replace('/', '\/', WordStart::pattern('сок')).'/u';

        $this->assertSame(1, preg_match($juice, mb_strtolower('Сок детский «Агуша Плюс» 4 мес+')));
        $this->assertSame(0, preg_match($juice, mb_strtolower('Лаваш «Колосок» 650 г')));
    }

    /**
     * Падежное окончание совпадение не отменяет: основа приходит обрезанной.
     */
    public function test_a_case_ending_still_matches(): void
    {
        $pattern = '/'.str_replace('/', '\/', WordStart::pattern('молок')).'/u';

        $this->assertSame(1, preg_match($pattern, mb_strtolower('Молоко «Заря Полей» 1 л')));
        $this->assertSame(1, preg_match($pattern, mb_strtolower('Молока «Фермерская Марка» 0,5 л')));
    }

    public function test_joined_product_line_matches_catalogue_words_without_losing_the_pack_size(): void
    {
        $matches = static function (string $name): bool {
            foreach (['колгейт', 'максфреш', '100мл'] as $word) {
                if (preg_match('/'.WordStart::pattern($word).'/u', mb_strtolower($name)) !== 1) {
                    return false;
                }
            }

            return true;
        };
        $this->assertTrue($matches('Колгейт 100мл Макс Фреш взрывная мята'));
        $this->assertTrue($matches('Колгейт МаксФреш 100 мл'));
        $this->assertFalse($matches('Колгейт 100мл Макс Блеск'));
        $this->assertFalse($matches('Колгейт 2х100мл Макс Фреш взрывная мята'));
        $this->assertFalse($matches('Колгейт 50мл МаксФреш'));
    }

    /**
     * Счёт и отбор обязаны спрашивать об одном и том же.
     *
     * Рубеж сравнивает шаблон в SQL отбора с шаблоном, которым справочник
     * считает совпадения. Разойдись они снова — и разбор снова примет
     * предмет по одному числу, а ответит по другому.
     */
    public function test_the_filter_asks_exactly_what_the_catalogue_counted(): void
    {
        $sql = $this->compiler()->compile(new PivotSpec(
            table: AnalyticsSchema::TABLE_NOMENCLATURE,
            measures: ['sku_count'],
            dimensions: [],
            filters: [AnalyticsFilter::fromArray(
                ['column' => 'name', 'operator' => 'word_starts', 'value' => 'кола'],
                app(AnalyticsSchema::class),
                AnalyticsSchema::TABLE_NOMENCLATURE,
            )],
            period: null,
            orderBy: null,
            orderDirection: 'desc',
            limit: 1,
        ));

        $this->assertStringContainsString(WordStart::pattern('кола'), $sql);
        $this->assertStringContainsString('match(lowerUTF8(', $sql);
    }
}
