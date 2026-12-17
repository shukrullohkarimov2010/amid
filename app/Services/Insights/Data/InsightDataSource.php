<?php

declare(strict_types=1);

namespace App\Services\Insights\Data;

/**
 * Откуда движок причин берёт числа.
 *
 * Три чтения покрывают все шаги: суточный ряд по группам (значимость и сезонность), суммы окон по группам (вклады,
 * спуск) и суммы по позициям (раскладка «цена — объём — структура»). Настоящий источник — витрина через единственный
 * компилятор условий; в тестах — набор строк в памяти. Область доступа действует в обоих: источник не читает ничего
 * вне неё.
 */
interface InsightDataSource
{
    /** Подпись группы без названия (пустая строка в данных); в условиях она снова превращается в пустую строку. */
    public const BLANK = '(не задано)';

    /**
     * Суточные значения показателя по группам за оба окна.
     *
     * @return list<array{group: list<string>, day: string, value: float}>
     */
    public function dailySeries(InsightQuery $query): array;

    /**
     * Суммы показателя за окна по группам; группы, нулевые в обоих окнах, не возвращаются.
     *
     * @return list<array{group: list<string>, current: float, basis: float}>
     */
    public function windowTotals(InsightQuery $query): array;

    /**
     * Выручка и количество по позициям за окна: для раскладки на цену, объём и структуру.
     *
     * @return list<array{item: string, current_revenue: float, current_quantity: float, basis_revenue: float, basis_quantity: float, current_rows: int, basis_rows: int}>
     */
    public function itemSums(InsightQuery $query): array;
}
