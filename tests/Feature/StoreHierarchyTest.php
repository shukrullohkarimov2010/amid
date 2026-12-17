<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\KnowsTheStores;
use App\Services\Analytics\StoreHierarchy;
use Tests\Support\FakeAllStores;
use Tests\TestCase;

/**
 * Иерархия магазинов (контракт C8): сеть, регион, город, группа, магазин.
 *
 * Основа — справочник магазинов витрины; поверх него — переопределения компании из конфигурации. Состав уровня
 * не записан в коде: новый магазин в городе попадает в его уровень сам, недостающие признаки остаются «не заданы».
 */
final class StoreHierarchyTest extends TestCase
{
    private FakeAllStores $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = new FakeAllStores;
        $this->app->instance(KnowsTheStores::class, $this->directory);
    }

    private function hierarchy(): StoreHierarchy
    {
        return app(StoreHierarchy::class);
    }

    public function test_the_city_is_taken_from_the_name_when_the_directory_leaves_it_empty(): void
    {
        $this->assertSame(
            ['Лавка Север- 1 (Ф1 Берёзовка1)', 'Лавка Север- 2 (Ф2 Берёзовка2)'],
            $this->hierarchy()->expand('city', 'Берёзовка'),
        );
        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)'], $this->hierarchy()->expand('city', 'Липовка'));
    }

    public function test_a_city_filled_in_the_directory_wins_over_the_name(): void
    {
        $this->assertSame(['Лавка Запад- 5'], $this->hierarchy()->expand('city', 'Осиновка'));
    }

    public function test_the_names_are_compared_without_case_yo_and_extra_spaces(): void
    {
        $this->assertSame($this->hierarchy()->expand('city', 'Берёзовка'), $this->hierarchy()->expand('city', '  березовка '));
        $this->assertSame(['Лавка Юг- 4'], $this->hierarchy()->expand('store', 'лавка  юг-  4'));
    }

    public function test_an_unknown_level_gives_no_stores_and_so_no_access(): void
    {
        $this->assertSame([], $this->hierarchy()->expand('city', 'Нет такого города'));
        $this->assertSame([], $this->hierarchy()->expand('region', 'Нет такого региона'));
        $this->assertSame([], $this->hierarchy()->expand('group', 'Нет такой группы'));
        $this->assertSame([], $this->hierarchy()->expand('store', 'Нет такого магазина'));
        $this->assertSame([], $this->hierarchy()->expand('galaxy', 'Млечный путь'));
    }

    public function test_the_network_level_is_every_store(): void
    {
        $this->assertCount(6, $this->hierarchy()->expand('network', ''));
    }

    public function test_a_new_store_enters_its_city_without_any_code_change(): void
    {
        $before = $this->hierarchy()->expand('city', 'Липовка');

        $this->directory->add('Лавка Юг- 6 (Ф6 Липовка2)');

        $after = $this->hierarchy()->expand('city', 'Липовка');

        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)'], $before);
        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)', 'Лавка Юг- 6 (Ф6 Липовка2)'], $after);
    }

    public function test_a_store_without_a_city_is_in_the_unset_bucket_and_in_no_city(): void
    {
        $groups = $this->hierarchy()->groups('city');

        $this->assertContains('Лавка Юг- 4', $groups[StoreHierarchy::UNSET]);
        $this->assertContains('РЦ Центральный', $groups[StoreHierarchy::UNSET]);

        // «Не задан» — подпись группы, а не город: доступа по ней нет.
        $this->assertSame([], $this->hierarchy()->expand('city', StoreHierarchy::UNSET));
    }

    public function test_company_overrides_add_region_format_and_aliases(): void
    {
        config()->set('semantic-layer.dimensions.store.overrides', [
            ['name' => 'Лавка Юг- 4', 'city' => 'Липовка', 'format' => 'Мини', 'aliases' => ['Южная четвёрка']],
            ['pattern' => '~^Лавка Север~u', 'region' => 'Северный округ'],
        ]);
        config()->set('semantic-layer.dimensions.store.regions', ['Южный округ' => ['Липовка']]);

        $hierarchy = $this->hierarchy();

        // Переопределение города переводит магазин в нужный город, а регион выводится из города.
        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)', 'Лавка Юг- 4'], $hierarchy->expand('city', 'Липовка'));
        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)', 'Лавка Юг- 4'], $hierarchy->expand('region', 'Южный округ'));
        $this->assertSame(['Лавка Север- 1 (Ф1 Берёзовка1)', 'Лавка Север- 2 (Ф2 Берёзовка2)'], $hierarchy->expand('region', 'Северный округ'));
        $this->assertSame(['Лавка Юг- 4'], $hierarchy->expand('store', 'южная четвёрка'));
        $this->assertSame(['Лавка Юг- 4'], $hierarchy->groups('format')['Мини']);
    }

    public function test_the_distribution_center_flag_can_be_set_by_the_company(): void
    {
        config()->set('semantic-layer.dimensions.store.overrides', [['name' => 'Лавка Юг- 4', 'is_dc' => true]]);

        $flags = array_column($this->hierarchy()->nodes(), 'is_dc', 'name');

        $this->assertTrue($flags['Лавка Юг- 4']);
        $this->assertTrue($flags['РЦ Центральный']);
        $this->assertFalse($flags['Лавка Север- 1 (Ф1 Берёзовка1)']);
    }

    public function test_groups_are_listed_by_name_or_by_pattern(): void
    {
        config()->set('semantic-layer.dimensions.store.groups', [
            'Север' => ['~^Лавка Север~u'],
            'Избранные' => ['Лавка Юг- 4', 'Лавка Запад- 5'],
        ]);

        $this->assertSame(['Лавка Север- 1 (Ф1 Берёзовка1)', 'Лавка Север- 2 (Ф2 Берёзовка2)'], $this->hierarchy()->expand('group', 'север'));
        $this->assertSame(['Лавка Юг- 4', 'Лавка Запад- 5'], $this->hierarchy()->expand('group', 'Избранные'));

        $groups = $this->hierarchy()->groups('group');
        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)', 'РЦ Центральный'], $groups[StoreHierarchy::UNSET]);
    }

    public function test_known_levels_depend_on_what_the_directory_actually_knows(): void
    {
        // Город выводится из названий, регионов и групп компания не задавала.
        $this->assertSame(['network', 'city', 'store'], $this->hierarchy()->knownLevels());

        config()->set('semantic-layer.dimensions.store.regions', ['Южный округ' => ['Липовка']]);
        config()->set('semantic-layer.dimensions.store.groups', ['Север' => ['~^Лавка Север~u']]);

        $this->assertSame(['network', 'region', 'city', 'group', 'store'], $this->hierarchy()->knownLevels());
    }

    public function test_a_broken_pattern_in_the_config_does_not_break_the_directory(): void
    {
        config()->set('semantic-layer.dimensions.store.city_from_name', ['~(незакрытая', '~\(\s*\p{Lu}\d+\s+(\p{Lu}\p{Ll}+)~u']);
        config()->set('semantic-layer.dimensions.store.overrides', [['pattern' => '~(тоже незакрытая']]);

        $this->assertSame(['Лавка Юг- 3 (Ф3 Липовка1)'], $this->hierarchy()->expand('city', 'Липовка'));
    }

    public function test_an_empty_directory_gives_no_stores(): void
    {
        $this->app->instance(KnowsTheStores::class, new FakeAllStores([]));

        $this->assertSame([], app(StoreHierarchy::class)->expand('network', ''));
        $this->assertSame(['network', 'store'], app(StoreHierarchy::class)->knownLevels());
    }
}
