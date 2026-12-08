<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Форма запросов, отправляемых в витрину.
 *
 * Подставная витрина отвечает на любой SQL, поэтому ошибка в разборе имён
 * на ней невидима: тест зелёный, а живой ClickHouse отвечает отказом.
 * Так и вышло — три инструмента не работали вовсе, и каждый отвечал
 * пользователю «витрина данных временно недоступна»:
 *
 *  - basket_analysis: any(category) AS category при отборе по категории;
 *  - inventory_analytics: sum(quantity) AS quantity рядом с
 *    sum(quantity) - sum(reserved);
 *  - product_profile: any(name) AS name при поиске по вхождению в name.
 *
 * Причина у всех одна: псевдоним агрегата назван именем колонки, и второе
 * упоминание этой колонки в том же запросе разрешается уже в псевдоним —
 * ClickHouse отвечает ILLEGAL_AGGREGATION.
 *
 * Проверяется здесь именно форма запроса, а не результат: другого способа
 * поймать такую ошибку без живой витрины нет.
 */
class AnalyticsQueryShapeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->user = User::factory()->create();
        $this->user->assignRole('admin');
    }

    /**
     * Вызовы, при которых инструмент действительно обращается к витрине.
     *
     * @return array<string, array<string, mixed>>
     */
    private function calls(): array
    {
        return [
            'run_pivot_query' => ['measures' => ['revenue'], 'dimensions' => ['category'], 'period' => 'last_90_days'],
            'resolve_entity' => ['query' => 'лимонад', 'entity_type' => 'product'],
            'analyze_trend' => ['measure' => 'revenue', 'grain' => 'month', 'period' => 'last_12_months'],
            'abc_xyz_analysis' => ['dimension' => 'category', 'period' => 'last_90_days'],
            'inventory_analytics' => ['action' => 'overview', 'period' => 'last_90_days'],
            'order_analytics' => ['period' => 'last_90_days'],
            'explain_change' => ['measure' => 'revenue', 'period' => 'last_month'],
            'detect_anomalies' => ['measure' => 'revenue', 'grain' => 'day', 'period' => 'last_90_days'],
            'product_profile' => ['name' => 'лимонад', 'period' => 'last_90_days'],
            'analyze_product_attributes' => ['query' => 'лимонад', 'period' => 'last_90_days'],
            // Отбор по категории — тот самый случай, на котором разбор чеков
            // падал: категория и в условии, и в списке выбираемых полей.
            'basket_analysis' => ['category' => 'Напитки', 'mode' => 'together', 'period' => 'last_90_days'],
        ];
    }

    public function test_no_aggregate_is_aliased_to_a_column_the_query_still_uses(): void
    {
        // Промежуточные запросы обязаны вернуть что-то осмысленное, иначе
        // инструмент останавливается до главного запроса, и проверять
        // становится нечего.
        Http::fake(function (Request $request) {
            $sql = $request->body();

            if (str_contains($sql, 'min(date) AS first_date')) {
                return Http::response($this->jsonEachRow([[
                    'first_date' => '2025-01-01', 'last_date' => '2026-08-09', 'rows' => 1000,
                ]]));
            }

            if (str_contains($sql, 'max(updated_at) AS updated_at')) {
                return Http::response($this->jsonEachRow([['updated_at' => '2026-08-09 03:00:00']]));
            }

            if (str_contains($sql, 'AS total_baskets')) {
                return Http::response($this->jsonEachRow([[
                    'total_baskets' => 10000, 'target_baskets' => 1000,
                    'empty_rows' => 0, 'total_rows' => 50000,
                ]]));
            }

            return Http::response('');
        });

        $registry = app(ToolRegistry::class);

        foreach ($this->calls() as $name => $arguments) {
            $tool = $registry->get($name);

            $this->assertNotNull($tool, "Инструмент {$name} не зарегистрирован.");

            $tool->execute($arguments, $this->user);
        }

        $problems = [];
        $seen = [];

        Http::recorded(function (Request $request) use (&$problems, &$seen) {
            $sql = $request->body();
            $seen[] = $sql;

            foreach ($this->shadowedAliases($sql) as $column) {
                $problems[] = $column.' в запросе: '.mb_substr($sql, 0, 200);
            }

            return true;
        });

        // Тест обязан доказать, что проверял именно те запросы, ради которых
        // написан: инструмент, остановившийся до главного запроса, молча
        // превратил бы проверку в пустую.
        $this->assertQueryWasSent($seen, 'AS partner', 'разбор чеков');
        $this->assertQueryWasSent($seen, 'USING (sku)', 'аналитика запасов');
        $this->assertQueryWasSent($seen, 'positionCaseInsensitiveUTF8(name', 'карточка товара');

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @param  list<string>  $queries
     */
    private function assertQueryWasSent(array $queries, string $needle, string $what): void
    {
        foreach ($queries as $sql) {
            if (str_contains($sql, $needle)) {
                $this->assertTrue(true);

                return;
            }
        }

        $this->fail("Запрос «{$what}» в витрину не уходил — проверять было нечего.");
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function jsonEachRow(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $rows,
        ));
    }

    /**
     * Псевдонимы агрегатов, перекрывающие колонку, которая в этом же запросе
     * используется ещё где-то.
     *
     * @return list<string>
     */
    private function shadowedAliases(string $sql): array
    {
        preg_match_all(
            '/\b(?:sum|any|anyLast|max|min|avg|count|uniq\w*)\(\s*([a-z_]+)\s*\)\s+AS\s+\1\b/i',
            $sql,
            $matches,
            PREG_SET_ORDER,
        );

        $shadowed = [];

        foreach ($matches as $match) {
            $column = $match[1];

            $quoted = preg_quote($column, '/');

            // Из запроса убирается всё, что перекрытием быть не может:
            // выдача псевдонима («AS category») и обращение через префикс
            // подзапроса («st.category») — последнее ClickHouse разрешает
            // в колонку подзапроса, а не в агрегат.
            $stripped = (string) preg_replace('/\bAS\s+'.$quoted.'\b/i', 'AS _', $sql);
            $stripped = (string) preg_replace('/\b\w+\.'.$quoted.'\b/i', '_', $stripped);

            $remaining = preg_match_all('/\b'.$quoted.'\b/i', $stripped);
            $declarations = preg_match_all(
                '/\b(?:sum|any|anyLast|max|min|avg|count|uniq\w*)\(\s*'.$quoted.'\s*\)/i',
                $stripped,
            );

            // Каждое объявление законно упоминает колонку один раз — внутри
            // самого агрегата. Всё сверх того и есть второе упоминание,
            // которое разрешится в псевдоним.
            if ($remaining > $declarations) {
                $shadowed[] = $column;
            }
        }

        return array_values(array_unique($shadowed));
    }
}
