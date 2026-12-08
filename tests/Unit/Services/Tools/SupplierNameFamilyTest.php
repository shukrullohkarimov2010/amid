<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Tools;

use App\Services\Tools\PivotQueryTool;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * «Поставщик Туркуаз» отвечался «не найден, ближайшие варианты: Туркуаз Арнест…» — при том, что «Туркуаз» и есть начало
 * девяти названий поставщиков. Слово, стоящее целым словом в нескольких названиях, раскрывается до них всех,
 * и каждое выводится отдельной строкой.
 */
final class SupplierNameFamilyTest extends TestCase
{
    private const SUPPLIERS = [
        'Туркуаз Арнест', 'Туркуаз Рошен', 'Туркуаз Колгейт-Палмалив', 'Туркуаз Кимберли (Хаггис)',
        'Азизи', 'Восход', 'Колгейтовский двор',
    ];

    /** @var list<string> */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->queries = [];

        Http::fake(function (Request $request) {
            $body = $request->body();
            $this->queries[] = $body;

            if (str_contains($body, 'SELECT DISTINCT supplier AS value')) {
                $rows = array_map(static fn (string $value): array => ['value' => $value], self::SUPPLIERS);
            } else {
                $rows = match (true) {
                    str_contains($body, 'min(date) AS first_date') => [['first_date' => '2026-09-05', 'last_date' => '2026-12-05', 'rows' => 1000]],
                    str_contains($body, 'max(updated_at) AS updated_at') => [['updated_at' => '2026-12-05 03:00:00']],
                    default => [['supplier' => 'Туркуаз Рошен', 'm_purchase_amount' => 100.0]],
                };
            }

            return Http::response(implode("\n", array_map(
                static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $rows,
            )));
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function ask(string $name, array $extra = []): array
    {
        return app(PivotQueryTool::class)->execute([
            'table' => 'purchases', 'measures' => ['purchase_amount'], 'period_start' => '2026-09-05', 'period_end' => '2026-12-05',
            'filters' => [['column' => 'supplier', 'operator' => 'eq', 'value' => $name]],
        ] + $extra)['data'];
    }

    private function aggregateSql(): string
    {
        foreach ($this->queries as $sql) {
            if (str_contains($sql, 'm_purchase_amount')) {
                return $sql;
            }
        }

        return '';
    }

    public function test_a_word_that_starts_several_names_is_expanded_to_all_of_them(): void
    {
        $data = $this->ask('Туркуаз');

        $this->assertArrayNotHasKey('filter_value_not_found', $data);

        $sql = $this->aggregateSql();

        foreach (['Туркуаз Арнест', 'Туркуаз Рошен', 'Туркуаз Колгейт-Палмалив', 'Туркуаз Кимберли (Хаггис)'] as $name) {
            $this->assertStringContainsString($name, $sql);
        }

        $this->assertStringNotContainsString('Азизи', $sql);
        $this->assertStringNotContainsString('Восход', $sql);
    }

    public function test_the_expanded_name_is_broken_down_by_supplier(): void
    {
        $this->ask('Туркуаз');

        $this->assertMatchesRegularExpression('/GROUP BY[^\n]*supplier/u', $this->aggregateSql());
    }

    public function test_the_answer_is_told_how_the_name_was_understood(): void
    {
        $data = $this->ask('Туркуаз');

        $this->assertStringContainsString('«Туркуаз» → «Туркуаз Арнест»', (string) ($data['answer_guidance'] ?? ''));
        $this->assertStringContainsString('«Туркуаз Рошен»', (string) ($data['answer_guidance'] ?? ''));
    }

    public function test_a_whole_word_inside_a_hyphenated_name_is_found_but_not_a_longer_word(): void
    {
        $this->ask('Колгейт');

        $sql = $this->aggregateSql();

        $this->assertStringContainsString('Туркуаз Колгейт-Палмалив', $sql);
        $this->assertStringNotContainsString('Колгейтовский двор', $sql);
    }

    public function test_an_exact_name_is_not_broken_down_or_widened(): void
    {
        $this->ask('азизи');

        $sql = $this->aggregateSql();

        $this->assertStringContainsString("supplier = 'Азизи'", $sql);
        $this->assertDoesNotMatchRegularExpression('/GROUP BY[^\n]*supplier/u', $sql);
    }

    public function test_a_limit_set_for_one_name_grows_to_the_whole_family(): void
    {
        $this->ask('Туркуаз', ['dimensions' => ['supplier'], 'order_by' => 'purchase_amount', 'limit' => 1]);

        $this->assertMatchesRegularExpression('/LIMIT 4(?!\d)/', $this->aggregateSql());
    }

    public function test_an_unknown_supplier_is_still_not_found(): void
    {
        $data = $this->ask('Атлантида');

        $this->assertTrue($data['filter_value_not_found']);
        $this->assertSame('', $this->aggregateSql());
    }

    public function test_a_too_short_word_is_not_expanded(): void
    {
        $data = $this->ask('Ту');

        $this->assertTrue($data['filter_value_not_found']);
    }
}
