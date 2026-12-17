<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Services\Data\ClickHouseService;

/**
 * Источник для проверок данных внутри анализа: чтения идут через пул, поэтому тоже считаются в бюджете и не повторяются.
 *
 * Проверки реестра (`DataChecks`) читают витрину сами; без этой обёртки их запросы выпадали бы из счёта, и «не более
 * двенадцати запросов» было бы неправдой. Запись и прочие методы родителя здесь недоступны по назначению:
 * переопределено только чтение.
 */
final class BudgetedClickHouse extends ClickHouseService
{
    public function __construct(private readonly QueryPool $pool)
    {
        parent::__construct();
    }

    public function readQuery(string $query): array
    {
        return $this->pool->read($query, 'data_check');
    }
}
