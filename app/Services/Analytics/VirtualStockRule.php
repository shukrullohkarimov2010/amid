<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Условный остаток 1С: слой, который не лежит на полке, и потому залежавшимся не считается.
 *
 * Товары собственного производства (выпечка, торты, салаты, готовые блюда, полуфабрикаты) 1С ведёт без учёта остатка и
 * держит под них условный слой около 10 000 ед. в каждом магазине (10 000 минус то, что списали; бывает и 20 000, и 30 000).
 * Загрузчик отсекает слой от 90 000 ед., а этот, нижний, раньше попадал в залежавшееся и давал 60 % его количества.
 *
 * Строка остатка условная, если вместе выполняются три признака: количество в строке не меньше порога, склад — магазин
 * (у него есть продажи; у распределительных центров продаж нет, и их остатки настоящие) и категория не из списка
 * настоящих крупных партий (расходные материалы магазинов покупаются упаковками по тысячам штук). Порог и список — в
 * config/chat.php. Правило одно на все места, где считается залежавшееся: итоги, таблица по магазинам и окно магазина
 * должны сходиться между собой, поэтому условие собирается здесь, а не пишется заново в каждом запросе.
 *
 * Данные не удаляются и не скрываются молча: сколько позиций и единиц исключено, называют ответ и окно магазина.
 */
final class VirtualStockRule
{
    public function __construct(private readonly AnalyticsSchema $schema) {}

    /**
     * Включено ли правило: порог ноль и ниже отключает его целиком.
     */
    public function enabled(): bool
    {
        return $this->minQuantity() > 0;
    }

    /**
     * Количество в строке остатка, от которого слой считается условным.
     */
    public function minQuantity(): float
    {
        return (float) config('chat.virtual_stock.min_quantity', 9000);
    }

    /**
     * Категории, в которых крупные остатки настоящие и под правило не попадают.
     *
     * @return list<string>
     */
    public function genuineCategories(): array
    {
        $categories = config('chat.virtual_stock.genuine_categories', []);

        return is_array($categories) ? array_values(array_filter(array_map('strval', $categories), static fn (string $category): bool => $category !== '')) : [];
    }

    /**
     * Условие «строка остатка условная» для подзапроса к таблице остатков (столбцы без префикса).
     *
     * @param  string  $salesWhere  условие области доступа для подзапроса к продажам («категория … AND магазин …», без « AND »
     *                              в начале); без него подзапрос читает все склады с продажами
     */
    public function virtualRowCondition(string $salesWhere = ''): string
    {
        if (! $this->enabled()) {
            return '0';
        }

        $condition = sprintf(
            'quantity >= %s AND warehouse IN (SELECT DISTINCT warehouse FROM %s%s)',
            SqlEscaper::number($this->minQuantity()),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere === '' ? '' : ' WHERE '.$salesWhere,
        );

        $genuine = $this->genuineCategories();

        if ($genuine !== []) {
            $condition .= ' AND category NOT IN ('.implode(', ', array_map(SqlEscaper::literal(...), $genuine)).')';
        }

        return '('.$condition.')';
    }

    /**
     * Условие «строка остатка настоящая» — для WHERE подзапроса остатков и для sumIf.
     */
    public function realRowCondition(string $salesWhere = ''): string
    {
        return $this->enabled() ? 'NOT '.$this->virtualRowCondition($salesWhere) : '1';
    }

    /**
     * Сколько пар «артикул × склад» залежавшегося целиком или частично состоят из условного остатка и сколько там единиц.
     *
     * Залежавшееся определяется так же, как везде: товар за период не продан нигде в сети, а остаток (за вычетом резерва)
     * положителен. Условия отбора по складу и категории — те же, что у запроса, к которому раскрытие относится.
     *
     * @param  string  $stockWhere  условие отбора остатков (без условного слоя)
     * @param  string  $salesWhere  условие отбора продаж за период
     */
    public function excludedSql(string $stockWhere, string $salesWhere): string
    {
        return sprintf(
            'SELECT count() AS virtual_pairs, uniqExact(vs.sku) AS virtual_articles, sum(vs.virtual_quantity) AS virtual_units '
                .'FROM (SELECT sku, warehouse, sumIf(quantity - reserved, %1$s) AS virtual_quantity FROM %2$s WHERE %3$s '
                .'GROUP BY sku, warehouse HAVING virtual_quantity > 0 '
                .'AND sku NOT IN (SELECT sku FROM %4$s WHERE %5$s GROUP BY sku HAVING sum(quantity) <> 0)) AS vs',
            $this->virtualRowCondition(),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            $stockWhere,
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            $salesWhere,
        );
    }

    /**
     * Строка результата запроса excludedSql() в раскрытие для ответа и окна.
     *
     * @param  array<string, mixed>  $row
     * @return array{positions: int, articles: int, quantity: float, rule: string}
     */
    public function disclosure(array $row): array
    {
        return [
            'positions' => (int) round((float) ($row['virtual_pairs'] ?? 0)),
            'articles' => (int) round((float) ($row['virtual_articles'] ?? 0)),
            'quantity' => round((float) ($row['virtual_units'] ?? 0), 2),
            'rule' => $this->ruleText(),
        ];
    }

    /**
     * Правило словами — для ответа и окна.
     */
    public function ruleText(): string
    {
        if (! $this->enabled()) {
            return 'правило условного остатка отключено';
        }

        return sprintf(
            'в магазине (складе с продажами) строка остатка от %s ед. — 1С держит такой условный слой под товары собственного '
                .'производства; склады без продаж (распределительные центры) и расходные материалы магазинов не исключаются',
            number_format($this->minQuantity(), 0, ',', ' '),
        );
    }

    /**
     * Фраза о том, что не учтено, — для вывода инструмента и окна магазина; пусто, если исключать было нечего.
     *
     * @param  array{positions: int, articles: int, quantity: float, rule: string}  $disclosure
     */
    public function sentence(array $disclosure): string
    {
        if ($disclosure['positions'] <= 0) {
            return '';
        }

        return sprintf(
            ' Не учтён условный остаток 1С по собственному производству (%s): %d пар артикул — склад, %s ед. Это не товар на полке, '
                .'а условный слой учёта, поэтому в залежавшееся он не включён; скажи об этом в ответе.',
            $disclosure['rule'],
            $disclosure['positions'],
            number_format($disclosure['quantity'], 0, ',', ' '),
        );
    }
}
