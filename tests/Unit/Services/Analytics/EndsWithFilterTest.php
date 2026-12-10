<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Analytics;

use App\DTO\Analytics\AnalyticsFilter;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\QueryCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Отбор по концу наименования: фасовка.
 *
 * Объём и вес стоят в конце наименования («Напиток изотонический «Родник
 * Плюс» 5 л»), и вхождением их не отобрать: «содержит 5 л» захватывает
 * и «1,5 л», и «0,5 л». Живой вопрос «сколько остаток у родник плюс 5л»
 * из-за этого складывал 68 наименований всей марки и выдавал 8 637 шт
 * за остаток одного товара при настоящих 1 095.
 */
final class EndsWithFilterTest extends TestCase
{
    private AnalyticsSchema $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new AnalyticsSchema;
    }

    public function test_the_operator_is_allowed_on_text_columns(): void
    {
        $filter = AnalyticsFilter::fromArray(
            ['column' => 'product_name', 'operator' => 'ends_with', 'value' => ' 5 л'],
            $this->schema,
            AnalyticsSchema::TABLE_STOCK,
        );

        $this->assertSame('ends_with', $filter->operator);
        $this->assertSame([' 5 л'], $filter->values);
    }

    /**
     * Числовым колонкам конец строки не применим: у числа нет конца,
     * и такой отбор был бы бессмыслицей, принятой молча.
     */
    public function test_the_operator_is_rejected_on_numeric_columns(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        AnalyticsFilter::fromArray(
            ['column' => 'quantity', 'operator' => 'ends_with', 'value' => '5'],
            $this->schema,
            AnalyticsSchema::TABLE_STOCK,
        );
    }

    public function test_it_requires_exactly_one_value(): void
    {
        $this->expectException(InvalidAnalyticsQueryException::class);

        AnalyticsFilter::fromArray(
            ['column' => 'product_name', 'operator' => 'ends_with', 'value' => [' 5 л', ' 1 л']],
            $this->schema,
            AnalyticsSchema::TABLE_STOCK,
        );
    }

    /**
     * Условие строится через endsWith по приведённым к нижнему регистру
     * значениям, а не сравнением позиции вхождения с длиной строки.
     *
     * Позицией было бы неверно: positionCaseInsensitiveUTF8 находит ПЕРВОЕ
     * вхождение, и наименование, где искомое встречается дважды, не сошлось
     * бы с длиной, хотя на него и заканчивается.
     */
    public function test_it_compiles_to_ends_with_and_not_to_a_position_check(): void
    {
        $sql = $this->compile(' 5 л');

        $this->assertStringContainsString('endsWith(lowerUTF8(product_name)', $sql);
        $this->assertStringNotContainsString('positionCaseInsensitiveUTF8', $sql);
    }

    /**
     * Значение уходит в SQL только через экранирование: кавычка в фасовке
     * не должна закрывать строковый литерал.
     */
    public function test_the_value_is_escaped(): void
    {
        $sql = $this->compile("' OR 1=1 --");

        // Проверяется не отсутствие текста — он законно остаётся внутри
        // литерала, — а то, что кавычка обезврежена и литерал не закрылся.
        // Первая редакция теста требовала отсутствия подстроки и падала
        // на верном поведении: экранирование сработало, а проверка нет.
        $this->assertStringContainsString("\\' OR 1=1 --", $sql);
        $this->assertStringStartsWith('endsWith(lowerUTF8(product_name)', $sql);
    }

    #[DataProvider('packagings')]
    public function test_it_separates_packagings_that_share_a_tail(string $name, string $needle, bool $expected): void
    {
        // Та же проверка, что и в ClickHouse, но на стороне PHP: правило
        // «строка заканчивается на» должно отделять «5 л» от «1,5 л»
        // и «0,5 л», иначе фасовки снова сложатся в один итог.
        $this->assertSame(
            $expected,
            str_ends_with(mb_strtolower($name), mb_strtolower($needle)),
        );
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function packagings(): array
    {
        return [
            'пять литров совпадает' => ['Напиток изотонический «Родник Плюс» 5 л', ' 5 л', true],
            'полтора литра не совпадает' => ['Компот «Родник Плюс» 1,5 л', ' 5 л', false],
            'полулитровая не совпадает' => ['Морс «Родник Плюс» 0,5 л', ' 5 л', false],
            'упаковка вместо объёма' => ['Квас «Родник Плюс» стекло', ' 5 л', false],
            'вес отделяется так же' => ['Соль «Продукт №1» 800 г', ' 800 г', true],
        ];
    }

    private function compile(string $value): string
    {
        $filter = AnalyticsFilter::fromArray(
            ['column' => 'product_name', 'operator' => 'ends_with', 'value' => $value],
            $this->schema,
            AnalyticsSchema::TABLE_STOCK,
        );

        $compiler = new QueryCompiler($this->schema);
        $method = new \ReflectionMethod($compiler, 'filterCondition');

        return (string) $method->invoke($compiler, AnalyticsSchema::TABLE_STOCK, $filter, null, [$filter]);
    }
}
