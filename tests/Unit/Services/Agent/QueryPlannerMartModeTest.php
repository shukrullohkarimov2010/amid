<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Agent;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Tests\Support\FakeAssortment;
use Tests\Support\FakeDepartments;
use Tests\Support\FakeStores;
use Tests\TestCase;

/**
 * Витрина — источник: остатки склада и отдела берутся из неё, а не из сервиса 1С по HTTP.
 *
 * При подключённой SQL-базе сервиса 1С по HTTP нет, и вопрос «что лежит на складе РЦ
 * Центральный» кончался отказом «источник недоступен» при полных остатках в витрине.
 * Рядом проверяется другая найденная ошибка: место, которого в данных нет («на Марсе»),
 * выпадало из разбора, и вопрос отвечался выручкой всей сети под этим названием.
 */
final class QueryPlannerMartModeTest extends TestCase
{
    private function planner(?bool $martIsTheSource): QueryPlanner
    {
        $assortment = new FakeAssortment;

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: $martIsTheSource === null ? null : static fn (): bool => $martIsTheSource,
        );
    }

    public function test_warehouse_stock_comes_from_the_mart_when_a_sql_base_is_connected(): void
    {
        $plan = $this->planner(true)->plan('что лежит на складе РЦ Центральный');

        $this->assertSame('run_pivot_query', $plan?->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame([['column' => 'warehouse', 'operator' => 'eq', 'value' => 'РЦ Центральный']], $plan->arguments['filters']);
    }

    public function test_warehouse_stock_still_goes_to_one_c_over_http_otherwise(): void
    {
        $plan = $this->planner(false)->plan('что лежит на складе РЦ Центральный');

        $this->assertSame('get_inventory', $plan?->tool);
        $this->assertSame('get_inventory', $this->planner(null)->plan('что лежит на складе РЦ Центральный')?->tool);
    }

    public function test_an_unknown_warehouse_is_never_answered_with_the_whole_network_stock(): void
    {
        $plan = $this->planner(true)->plan('что лежит на складе Гипермаркет Луна');

        // Либо плана нет, либо у него есть отбор: остаток всей сети под именем склада недопустим.
        $answersWithTheWholeNetwork = $plan !== null
            && ($plan->arguments['table'] ?? null) === 'stock'
            && ! isset($plan->arguments['filters']);

        $this->assertFalse($answersWithTheWholeNetwork);
    }

    public function test_a_department_is_expanded_into_its_categories_in_the_mart(): void
    {
        $plan = $this->planner(true)->plan('сколько товаров в отделе свежие продукты');

        $this->assertSame('run_pivot_query', $plan?->tool);
        $this->assertSame('stock', $plan->arguments['table']);
        $this->assertSame('category', $plan->arguments['filters'][0]['column']);
        $this->assertSame(['Молочные продукты', 'Мясо и птица', 'Овощи и фрукты'], $plan->arguments['filters'][0]['value']);
    }

    public function test_a_failing_source_probe_means_the_old_route(): void
    {
        $assortment = new FakeAssortment;
        $planner = new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment, new FakeStores),
            martIsTheSource: static function (): bool {
                throw new \RuntimeException('база настроек недоступна');
            },
        );

        $this->assertSame('get_inventory', $planner->plan('что лежит на складе РЦ Центральный')?->tool);
    }

    public function test_a_place_unknown_to_the_data_is_refused_not_dropped(): void
    {
        $planner = $this->planner(null);

        $this->assertSame('Марсе', $planner->missingEntity('какая выручка на Марсе в прошлом месяце'));
        $this->assertSame('Томске', $planner->missingEntity('выручка в Томске'));
    }

    public function test_known_places_months_and_abbreviations_are_not_refused(): void
    {
        $planner = $this->planner(null);

        foreach ([
            'какая выручка в Москве за прошлый месяц',
            'выручка в Нижнем Новгороде',
            'выручка в Марте',
            'выручка в Сентябре 2026',
            'выручка в 1С за июль',
            'выручка в Новый год',
            'покажи данные по Омску',
        ] as $question) {
            $this->assertNull($planner->missingEntity($question), "«{$question}» отвергнут как неизвестное место");
        }
    }
}
