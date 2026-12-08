<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\WarehouseResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Магазин, названный без района в скобках: «Амид-3» вместо «Магазин Амид- 3 (13 мкр.)».
 *
 * Живой случай: «Амид-3» магазином не находился, слово «амид» уходило в отбор по наименованию товара,
 * и ответ был выручкой товаров с «Амид» в названии, а не магазина.
 */
final class WarehouseShortNameTest extends TestCase
{
    private WarehouseResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $assortment = new FakeAssortment(warehouses: [
            'Магазин Амид- 3 (13 мкр.)',
            'Магазин Амид-11 (32 мкр.)',
            'Магазин Амид-31 (Центр)',
            'Магазин Амид-5 (Север)',
            'Магазин Амид-5 (Юг)',
        ]);

        $this->resolver = new WarehouseResolver($assortment, new FakeStores);
    }

    public function test_the_short_name_finds_the_store(): void
    {
        $this->assertSame(['Магазин Амид- 3 (13 мкр.)'], $this->resolver->namedIn('сколько заработал магазин Амид-3 за последние 7 дней'));
        $this->assertSame(['Магазин Амид-11 (32 мкр.)'], $this->resolver->namedIn('выручка Амид-11 за ноябрь'));
    }

    public function test_the_number_must_be_named_whole(): void
    {
        $this->assertSame(['Магазин Амид-31 (Центр)'], $this->resolver->namedIn('выручка Амид-31 за ноябрь'));
        $this->assertSame([], $this->resolver->namedIn('выручка Амид-1 за ноябрь'));
    }

    public function test_a_short_name_shared_by_two_stores_names_neither(): void
    {
        $this->assertSame([], $this->resolver->namedIn('выручка магазина Амид-5 за ноябрь'));
    }

    public function test_a_number_of_days_next_to_the_brand_is_not_a_store(): void
    {
        $this->assertSame([], $this->resolver->namedIn('товары Амид за 3 дня'));
    }

    public function test_the_brand_glued_to_the_number_finds_the_store(): void
    {
        $this->assertSame(['Магазин Амид- 3 (13 мкр.)'], $this->resolver->namedIn('амид3 продажи за ноябрь'));
        $this->assertSame(['Магазин Амид-11 (32 мкр.)'], $this->resolver->namedIn('выручка АМИД11'));
    }

    /**
     * Живой случай: «сколько продал Амид-9 в ноябре» — у «Магазин Амид- 9» нет района в скобках,
     * магазин не находился, и считались товары со словом «Амид» в названии.
     */
    public function test_a_store_without_a_district_in_brackets_is_found_in_every_spelling(): void
    {
        $resolver = $this->resolverForTheChain();

        foreach (['сколько продал Амид-9 в ноябре', 'амид9 продажи за ноябрь', 'выручка амид 9', 'остатки в амид №9'] as $question) {
            $this->assertSame(['Магазин Амид- 9'], $resolver->namedIn($question), $question);
        }

        $this->assertSame(['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'], $resolver->namedIn('выручка амид 19'), 'номер называется целиком: 19 — не 9');
    }

    /**
     * Живой случай: «скока продал шелкокомбинат в ноябре» отвечалось выручкой всей сети.
     */
    public function test_a_store_is_found_by_its_district(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame(['Магазин Амид- 4 (Шелкокомбинат)'], $resolver->namedIn('скока продал шелкокомбинат в ноябре'));
        $this->assertSame(['Магазин Амид-14 (Бустон)'], $resolver->namedIn('выручка в бустоне за неделю'));
    }

    public function test_a_district_word_that_is_also_in_product_names_needs_a_place_word(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame([], $resolver->namedIn('выручка театр за ноябрь'), 'конфеты «Театр» — товар, не магазин');
        $this->assertSame(['Магазин Амид- 1 (Театр)'], $resolver->namedIn('выручка в театре за ноябрь'));
        $this->assertSame(['Магазин Амид- 1 (Театр)'], $resolver->namedIn('выручка магазина театр за ноябрь'));
    }

    public function test_a_district_word_shared_by_two_stores_names_neither(): void
    {
        $resolver = new WarehouseResolver(new FakeAssortment(warehouses: [
            'Магазин Амид- 7 (Ф1 Исфара1)',
            'Магазин Амид-20 (Ф1 Исфара2)',
            'Магазин Амид-14 (Бустон)',
        ]), new FakeStores);

        $this->assertSame([], $resolver->namedIn('выручка исфара за ноябрь'));
    }

    public function test_a_store_written_in_latin_letters_is_found(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame(['Магазин Амид- 9'], $resolver->namedIn('выручка amid9 за ноябрь'));
        $this->assertSame(['Магазин Амид- 4 (Шелкокомбинат)'], $resolver->namedIn('продажи shelkokombinat'));
    }

    public function test_a_store_is_found_by_its_number_next_to_the_word_store(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame(['Магазин Амид- 9'], $resolver->namedIn('выручка магазина 9 за ноябрь'));
        $this->assertSame(['Магазин Амид- 9'], $resolver->namedIn('выручка 9-го магазина'));
        $this->assertSame(['Магазин Амид- 4 (Шелкокомбинат)'], $resolver->namedIn('выручка магазин 4 за 7 дней'));
    }

    public function test_a_number_of_stores_or_a_date_is_not_a_store_number(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame([], $resolver->namedIn('топ 4 магазинов за ноябрь'));
        $this->assertSame([], $resolver->namedIn('выручка за 4 дня по магазинам'));
        $this->assertSame([], $resolver->namedIn('выручка магазина 9 ноября'));
    }

    public function test_a_typo_in_the_district_is_corrected_when_only_one_store_fits(): void
    {
        $resolver = $this->resolverForTheChain();

        $this->assertSame(['Магазин Амид- 4 (Шелкокомбинат)'], $resolver->namedIn('продажи шелкокомбинт в ноябре'));
        $this->assertSame([], $resolver->namedIn('продажи шоколада в ноябре'));
    }

    /**
     * Решение Q2: на несуществующий номер — уточнение, а не числа товаров со словом «Амид».
     */
    public function test_a_store_number_that_does_not_exist_is_reported_with_similar_stores(): void
    {
        $resolver = $this->resolverForTheChain();

        foreach (['выручка амид 99 за октябрь', 'остатки в амид99', 'выручка amid99', 'выручка магазина 40'] as $question) {
            $this->assertNotNull($resolver->unknownNumberIn($question), $question);
        }

        $this->assertSame('Магазин Амид-19 (Ф5 ДушанбеЦУМ)', $resolver->unknownNumberIn('выручка амид 29')['similar'][0]);
    }

    public function test_a_number_with_a_unit_a_date_or_an_existing_number_is_not_an_unknown_store(): void
    {
        $resolver = $this->resolverForTheChain();

        foreach (['выручка Амид 400 гр', 'амид 500мл алоэ', 'амид 99%', 'выручка амид 9', 'выручка амид за 30 дней', 'амид 25 ноября', 'топ 99 магазинов'] as $question) {
            $this->assertNull($resolver->unknownNumberIn($question), $question);
        }
    }

    public function test_a_pack_size_after_the_brand_is_not_a_store(): void
    {
        $this->assertSame([], $this->resolverForTheChain()->namedIn('молоко амид 1 л'));
    }

    public function test_a_store_is_found_by_its_microdistrict_number(): void
    {
        $resolver = new WarehouseResolver(new FakeAssortment(warehouses: [
            'Магазин Амид- 2 (31 мкр.)',
            'Магазин Амид-13 (8 мкр.)',
            'Магазин Амид-17 (8мкр-Миёна)',
        ]), new FakeStores);

        $this->assertSame(['Магазин Амид- 2 (31 мкр.)'], $resolver->namedIn('топ товаров в амид 31 мкр'));
        $this->assertSame(['Магазин Амид-13 (8 мкр.)', 'Магазин Амид-17 (8мкр-Миёна)'], $resolver->namedIn('выручка 8 мкр'));
        $this->assertSame(['Магазин Амид-13 (8 мкр.)'], $resolver->namedIn('выручка Магазин Амид-13 (8 мкр.)'));
    }

    /**
     * Живой случай: «продажи в Исфаре» отбирали товары со словом «Исфара», «в Душанбе» — один магазин из двух.
     */
    public function test_a_town_written_only_in_store_names_names_all_its_stores(): void
    {
        $names = ['Магазин Амид- 7 (Ф1 Исфара1)', 'Магазин Амид-20 (Ф1 Исфара2)', 'Магазин Амид-18 (Ф4 Душанбе7км)', 'Магазин Амид-19 (Ф5 ДушанбеЦУМ)'];
        $stores = array_map(static fn (string $name): array => ['name' => $name, 'city' => '', 'format' => '', 'is_distribution_center' => false], $names);
        $resolver = new WarehouseResolver(new FakeAssortment(warehouses: $names), new FakeStores($stores));

        $this->assertSame(array_slice($names, 0, 2), $resolver->namedByPlace('продажи в Исфаре')['names']);
        $this->assertSame(array_slice($names, 2), $resolver->namedByPlace('выручка по Душанбе')['names']);
        $this->assertSame([], $resolver->namedIn('выручка в Душанбе'), 'один из двух магазинов города вместо обоих');
        $this->assertSame(['Магазин Амид-19 (Ф5 ДушанбеЦУМ)'], $resolver->namedIn('выручка душанбецум'));
        $this->assertSame(['Исфара', 'Душанбе'], array_keys($resolver->comparedGroups('сравни Исфару и Душанбе')['groups']));
    }

    private function resolverForTheChain(): WarehouseResolver
    {
        return new WarehouseResolver(new FakeAssortment(
            names: ['Конфеты «Театр» 200 г', 'Молоко «Амид» 1 л'],
            warehouses: [
                'Магазин Амид- 1 (Театр)',
                'Магазин Амид- 4 (Шелкокомбинат)',
                'Магазин Амид- 9',
                'Магазин Амид-14 (Бустон)',
                'Магазин Амид-19 (Ф5 ДушанбеЦУМ)',
            ],
        ), new FakeStores);
    }
}
