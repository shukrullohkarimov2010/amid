<?php

declare(strict_types=1);

namespace App\Services\SqlChat\Catalog;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\SqlAccessDeniedException;

/**
 * Логическое представление витрины: готовый SELECT над сырыми таблицами с понятными колонками, единицами, валютой и
 * признаками качества данных. В ClickHouse оно не создаётся, а подставляется в запрос как WITH-блок, и права роли
 * (категории, магазины) вшиваются прямо в его определение.
 */
abstract class ViewSpec
{
    /** Имя представления в запросе модели. */
    abstract public function name(): string;

    /** Короткое название для подсказки: «Продажи (строки чеков)». */
    abstract public function title(): string;

    /** Что это и как с ним обращаться: смысл, правила, ловушки. Без чисел, которые устаревают. */
    abstract public function description(): string;

    /**
     * @return list<Column>
     */
    abstract public function columns(): array;

    /**
     * SELECT определения. `$where` — условие по правам роли для сырой таблицы (псевдоним `t`); «1», если ограничений нет.
     */
    abstract protected function select(string $where): string;

    /** Сырая таблица витрины, из которой читается представление (для окна данных). */
    abstract public function sourceTable(): string;

    /** Колонка сырой таблицы с датой записи; null — у представления нет даты. */
    public function sourceDateColumn(): ?string
    {
        return 'date';
    }

    /** Колонка сырой таблицы с категорией для прав роли; null — таблица по категориям не делится. */
    public function categoryColumn(): ?string
    {
        return 'category';
    }

    /**
     * Колонки сырой таблицы с магазином для прав роли. Перемещение между складами — две колонки: разрешены должны быть обе.
     *
     * @return list<string>
     */
    public function storeColumns(): array
    {
        return ['warehouse'];
    }

    /** Справочник сетевого уровня: без колонки магазина читается при любом ограничении по магазинам. */
    public function isNetworkLevel(): bool
    {
        return false;
    }

    /** Справочник магазинов не относится к категориям: ограничение по категориям его не закрывает. */
    public function ignoresCategoryScope(): bool
    {
        return false;
    }

    /**
     * Оговорки по использованным колонкам представления (короткие фразы без чисел).
     *
     * @param  list<string>  $usedColumns
     * @return list<string>
     */
    public function caveats(array $usedColumns): array
    {
        return [];
    }

    /**
     * Описание определения для WITH-блока: «sales AS (SELECT …)» с вшитыми правами.
     *
     * @throws SqlAccessDeniedException представление недоступно при ограничениях роли
     */
    public function definition(?AccessScope $scope): string
    {
        return $this->name().' AS ('.$this->select($this->scopeWhere($scope)).')';
    }

    /**
     * @return list<string>
     */
    public function columnNames(): array
    {
        return array_map(static fn (Column $column): string => $column->name, $this->columns());
    }

    public function column(string $name): ?Column
    {
        foreach ($this->columns() as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Условие прав роли для сырой таблицы. Закрыто по умолчанию: представление, которое не делится по ограниченному
     * измерению и не признано справочником сети, роли с таким ограничением недоступно.
     */
    protected function scopeWhere(?AccessScope $scope): string
    {
        if ($scope === null || ! $scope->isRestricted()) {
            return '1';
        }

        $parts = [];

        if ($scope->categories !== null && ! $this->ignoresCategoryScope()) {
            $column = $this->categoryColumn();

            if ($column === null) {
                throw SqlAccessDeniedException::viewWithoutCategories($this->name());
            }

            $parts[] = ScopeSql::inList('t.'.$column, $scope->categories);
        }

        if ($scope->stores !== null) {
            $columns = $this->storeColumns();

            if ($columns === [] && ! $this->isNetworkLevel()) {
                throw SqlAccessDeniedException::viewWithoutStores($this->name());
            }

            foreach ($columns as $column) {
                $parts[] = ScopeSql::inList('t.'.$column, $scope->stores);
            }
        }

        return $parts === [] ? '1' : implode(' AND ', $parts);
    }
}
