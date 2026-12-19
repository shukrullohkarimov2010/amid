<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Contracts;

use App\Services\Authorization\AccessScope;

/**
 * Что модель знает о витрине: логические представления (уже соединённые, с понятными колонками, валютой, единицами и
 * признаками качества данных) вместо сырых таблиц. Сами представления в ClickHouse не создаются: исполнитель подставляет
 * их определения как WITH-блок перед запросом, и права роли (магазины, категории) вшиты в эти определения.
 */
interface SemanticCatalog
{
    /**
     * Описание представлений для подсказки модели: назначение, колонки (тип, смысл, единица, валюта), правила вроде
     * «маржа без cost_known — выручка», примеры значений. Без технических путей к сырым таблицам.
     */
    public function promptText(): string;

    /**
     * Имена логических представлений, на которые можно ссылаться в запросе.
     *
     * @return list<string>
     */
    public function viewNames(): array;

    /**
     * Колонки представления (для проверки запроса).
     *
     * @return list<string>
     */
    public function columnsOf(string $view): array;

    /**
     * WITH-блок для запроса: определения только использованных представлений, с вшитыми правами роли.
     * Пустая строка, если представлений нет.
     *
     * @param  list<string>  $views
     */
    public function withClause(array $views, ?AccessScope $scope): string;

    /**
     * Обязательные оговорки к ответу по тому, какие колонки каких представлений использованы в запросе
     * (например, margin → «у части строк себестоимость не заведена»).
     *
     * @param  array<string, list<string>>  $columnsByView
     * @return list<string>
     */
    public function caveatsFor(array $columnsByView): array;

    /**
     * Валюта и единицы колонки: ['currency' => 'сомони'|null, 'unit' => 'шт'|'кг'|'%'|null].
     *
     * @return array{currency: string|null, unit: string|null}
     */
    public function measureInfo(string $view, string $column): array;

    /**
     * Последний загруженный день данных по представлению (YYYY-MM-DD) и признак, что этот день неполный.
     *
     * @return array{last_date: string|null, last_day_complete: bool}
     */
    public function dataWindow(string $view): array;
}
