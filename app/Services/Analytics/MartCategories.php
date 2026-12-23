<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;
use App\Services\Data\ClickHouseService;
use Illuminate\Support\Facades\Cache;

/**
 * Категории товаров витрины: из этого списка администратор выбирает категории для пользователя и для права роли.
 *
 * Названия берутся как есть, без правки регистра и пробелов: ограничение по категории сравнивает строки точно.
 * Источники — справочник товаров, продажи и остатки: категория может быть в продажах и не быть в справочнике,
 * а без неё в списке её нельзя открыть никому, кто ограничен категориями.
 */
final class MartCategories
{
    /** Сколько секунд помнится список: витрина меняется, поэтому недолго. */
    private const CACHE_SECONDS = 60;

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Все категории витрины, сначала самые крупные по числу товаров справочника.
     *
     * @return list<array{name: string, products: int}>
     */
    public function all(): array
    {
        return Cache::remember('mart.categories', self::CACHE_SECONDS, function (): array {
            $rows = $this->clickHouse->readQuery(sprintf(
                "SELECT category AS name, sum(in_directory) AS products FROM (SELECT category, 1 AS in_directory FROM %s WHERE category != ''"
                ." UNION ALL SELECT category, 0 AS in_directory FROM %s WHERE category != '' GROUP BY category"
                ." UNION ALL SELECT category, 0 AS in_directory FROM %s WHERE category != '' GROUP BY category) GROUP BY category ORDER BY products DESC, name",
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
            ));

            return array_map(
                static fn (array $row): array => ['name' => (string) $row['name'], 'products' => (int) $row['products']],
                $rows,
            );
        });
    }

    /**
     * Категории по части названия; пустой запрос — все.
     *
     * @return list<array{name: string, products: int}>
     */
    public function search(string $query): array
    {
        $query = trim($query);

        return $query === ''
            ? $this->all()
            : array_values(array_filter($this->all(), static fn (array $item): bool => mb_stripos($item['name'], $query) !== false));
    }

    /**
     * Какие из названий есть в витрине (точное совпадение).
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function existing(array $names): array
    {
        if ($names === []) {
            return [];
        }

        return array_values(array_intersect(array_unique($names), array_column($this->all(), 'name')));
    }

    /**
     * Какие из выбранных названий в витрине больше не встречаются. Пока витрина недоступна, «пропавших» нет:
     * проверить нечем, и пугать всеми названиями сразу нельзя.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function missing(array $names): array
    {
        if ($names === []) {
            return [];
        }

        try {
            $known = array_column($this->all(), 'name');
        } catch (DataSourceUnavailableException) {
            return [];
        }

        return $known === [] ? [] : array_values(array_diff(array_unique($names), $known));
    }
}
