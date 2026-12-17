<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;

/**
 * Планировщик на подставном справочнике витрины: настоящий регистрируется синглтоном, и параметры контейнеру не передать.
 */
trait BuildsPlannerOnFakeAssortment
{
    /**
     * @param  list<string>  $warehouses
     * @param  list<string>  $categories
     */
    private function plannerOn(array $warehouses = [], array $categories = []): QueryPlanner
    {
        $assortment = new FakeAssortment(categories: $categories, warehouses: $warehouses);

        return new QueryPlanner(
            new IntentClassifier,
            new SubjectResolver($assortment),
            new AnalyticsSchema,
            new PeriodResolver,
            new FakeDepartments,
            warehouses: new WarehouseResolver($assortment),
            martIsTheSource: static fn (): bool => true,
        );
    }
}
