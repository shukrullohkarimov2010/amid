<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SqlChat;

use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;
use App\Services\SqlChat\EntityHints;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeStores;
use Tests\Support\SqlChat\FakeSqlValidator;
use Tests\TestCase;

/**
 * Подсказка о сущностях: точные названия из справочника по словам вопроса в любом падеже, семейство поставщика, категория вместо
 * подстроки, честное «такого нет». Справочник подменён: ответ зависит от того, какая таблица спрошена.
 */
final class EntityHintsDirectoryTest extends TestCase
{
    /**
     * @param  list<string>  $suppliers
     * @param  list<string>  $categories
     */
    private function hints(array $suppliers, array $categories): EntityHints
    {
        $executor = new class($suppliers, $categories) implements SqlExecutor
        {
            /** @var list<string> */
            public array $queries = [];

            /**
             * @param  list<string>  $suppliers
             * @param  list<string>  $categories
             */
            public function __construct(private readonly array $suppliers, private readonly array $categories) {}

            public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
            {
                $this->queries[] = $sql->sql;
                $names = str_contains($sql->sql, 'FROM suppliers') ? $this->suppliers : (str_contains($sql->sql, 'AS found_name') ? $this->categories : []);
                $rows = array_map(static fn (string $name): array => ['found_name' => $name, 'matched_words' => 2], $names);

                return new SqlResult(['found_name', 'matched_words'], ['String', 'UInt8'], $rows, 0.01, false);
            }
        };

        $assortment = new FakeAssortment;

        return new EntityHints(new SubjectResolver($assortment), new WarehouseResolver($assortment, new FakeStores), new FakeSqlValidator(views: ['suppliers']), $executor);
    }

    public function test_a_supplier_in_another_case_is_resolved_to_the_exact_directory_name(): void
    {
        $hints = $this->hints(['Молочная радость', 'Бону (Молочная Радость)'], []);

        $text = $hints->for('Сколько закупили у Молочной радости за ноябрь?', null);

        $this->assertStringContainsString('Назван конкретный поставщик «Молочная радость»', $text);
        $this->assertStringContainsString("supplier = 'Молочная радость'", $text);
        $this->assertStringContainsString('Других контрагентов с похожими именами не включай', $text);
        $this->assertContains('Молочная радость', $hints->candidates());
    }

    public function test_when_the_name_is_only_part_of_several_names_all_strong_candidates_are_shown(): void
    {
        $hints = $this->hints(['Молочная радость', 'Зарзамин (Молочная Радость)'], []);

        $text = $hints->for('закупки у поставщиков со словом радости в названии', null);

        $this->assertStringContainsString('«Молочная радость» (2); «Зарзамин (Молочная Радость)» (2)', $text);
        $this->assertStringContainsString('покажи суммы по каждому поставщику отдельно', $text);
    }

    public function test_the_family_of_a_supplier_is_named_when_several_names_share_a_first_word(): void
    {
        $hints = $this->hints(['Таджеро Микс', 'Таджеро Нестле', 'Таджеро Хаёт', 'Таджеро Йогурт'], []);

        $text = $hints->for('долг перед поставщиком Таджеро', null);

        $this->assertStringContainsString('семейство «Таджеро» (4 названий', $text);
        $this->assertStringContainsString("supplier_family = 'Таджеро'", $text);
    }

    public function test_an_unknown_supplier_is_reported_as_absent_and_nothing_is_substituted(): void
    {
        $text = $this->hints([], [])->for('закупки у Фантомной Фирмы в ноябре', null);

        $this->assertStringContainsString('в справочнике поставщиков нет названия, похожего на «Фантомной»', $text);
        $this->assertStringContainsString('Не подставляй другого поставщика', $text);
    }

    public function test_a_category_in_another_case_is_found_and_preferred_to_a_substring(): void
    {
        $hints = $this->hints([], ['Масла подсолнечные']);

        $text = $hints->for('сколько продали подсолнечного масла в ноябре', null);

        $this->assertStringContainsString('«Масла подсолнечные» (2)', $text);
        $this->assertStringContainsString('предпочитай подстроке', $text);
        $this->assertContains('Масла подсолнечные', $hints->candidates());
    }

    public function test_service_and_period_words_are_never_looked_up(): void
    {
        $hints = $this->hints(['Молочная радость'], ['Масла подсолнечные']);

        $hints->for('Покажи выручку и продажи за ноябрь, сколько и какая динамика по поставщику', null);

        $this->assertSame([], array_filter($hints->candidates(), static fn (string $name): bool => str_contains($name, 'Масла')));
    }

    public function test_a_store_number_that_does_not_exist_is_remembered_with_the_nearest_ones(): void
    {
        $assortment = new FakeAssortment(warehouses: ['Магазин Амид-1', 'Магазин Амид-7', 'Магазин Амид-17', 'Магазин Амид-20']);
        $hints = new EntityHints(new SubjectResolver($assortment), new WarehouseResolver($assortment, new FakeStores), new FakeSqlValidator(views: ['suppliers']), new class implements SqlExecutor
        {
            public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
            {
                return new SqlResult(['found_name', 'matched_words'], ['String', 'UInt8'], [], 0.01, false);
            }
        });

        $text = $hints->for('Сколько продали в магазине Амид-77 за ноябрь?', null);

        $this->assertSame('77', $hints->missingStore()['number'] ?? null);
        $this->assertFalse($hints->namesKnownStore());
        $this->assertStringContainsString('такого в справочнике нет', $text);
    }

    public function test_a_known_store_next_to_an_unknown_one_keeps_the_question_for_the_model(): void
    {
        $assortment = new FakeAssortment(warehouses: ['Магазин Амид-1', 'Магазин Амид-7', 'Магазин Амид-20']);
        $hints = new EntityHints(new SubjectResolver($assortment), new WarehouseResolver($assortment, new FakeStores), new FakeSqlValidator(views: ['suppliers']), new class implements SqlExecutor
        {
            public function run(ValidatedSql $sql, ?AccessScope $scope): SqlResult
            {
                return new SqlResult(['found_name', 'matched_words'], ['String', 'UInt8'], [], 0.01, false);
            }
        });

        $hints->for('Сравни магазин Амид-7 и магазин Амид-77', null);

        $this->assertNotNull($hints->missingStore());
        $this->assertTrue($hints->namesKnownStore(), 'есть и существующий магазин: вопрос не отбрасывается целиком');
    }
}
