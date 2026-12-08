<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Data\ClickHouseService;

/**
 * Категории товаров витрины: из этого списка администратор закрепляет категории за пользователем.
 *
 * Названия берутся как есть, без правки регистра и пробелов: ограничение по категории сравнивает строки точно.
 */
final class MartCategories
{
    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Категории по части названия, сначала самые крупные.
     *
     * @return list<array{name: string, products: int}>
     */
    public function search(string $query, int $limit = 30): array
    {
        $query = trim($query);

        $rows = $this->clickHouse->readQuery(sprintf(
            "SELECT category AS name, count() AS products FROM %s WHERE category != ''%s GROUP BY category ORDER BY products DESC, name LIMIT %d",
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            $query === '' ? '' : ' AND positionCaseInsensitiveUTF8(category, '.SqlEscaper::literal($query).') > 0',
            max(1, min($limit, 100)),
        ));

        return array_map(
            static fn (array $row): array => ['name' => (string) $row['name'], 'products' => (int) $row['products']],
            $rows,
        );
    }

    /**
     * Какие из названий есть в витрине (точное совпадение).
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function existing(array $names): array
    {
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));

        if ($names === []) {
            return [];
        }

        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT DISTINCT category AS name FROM %s WHERE category IN (%s)',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            implode(', ', array_map(SqlEscaper::literal(...), $names)),
        ));

        return array_values(array_map(static fn (array $row): string => (string) $row['name'], $rows));
    }
}
