<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Support\WordStart;

/**
 * Ближайшие по названию товары, когда товара с полным названием нет.
 *
 * Пустой отбор по «Ramis 5л гель для стирки» отвечал «данные не найдены», хотя гель Рамис есть в других
 * фасовках. Подставить его вместо спрошенного нельзя — это другой товар, — но показать рядом, с честной
 * пометкой, можно: пользователь видит, что именно есть, и уточняет сам.
 *
 * Слова ослабляются по очереди: сначала снимается фасовка, затем слова с конца, пока что-то не найдётся.
 * Бренд (первое слово) не снимается никогда: «ближайший» товар другой марки был бы подменой.
 */
final class ClosestProducts
{
    private const LIMIT = 8;

    private const SIZE = '/^\d+(?:[.,]\d+)?\s*(?:мл|ml|л|l|кг|kg|гр|gr|г|g)$/u';

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * @param  list<string>  $words  слова фильтра по наименованию, бренд первым
     * @return list<string> названия активных товаров справочника; пусто, если ближе ничего нет
     */
    public function for(array $words): array
    {
        $words = array_values(array_filter(array_map('trim', $words), static fn (string $word): bool => $word !== ''));

        if (count($words) < 2) {
            return [];
        }

        $withoutSize = array_values(array_filter($words, static fn (string $word): bool => preg_match(self::SIZE, mb_strtolower($word)) !== 1));

        for ($keep = count($withoutSize); $keep >= 1; $keep--) {
            $names = $this->names(array_slice($withoutSize, 0, $keep));

            if ($names !== []) {
                return $names;
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $words
     * @return list<string>
     */
    private function names(array $words): array
    {
        $conditions = array_map(
            static fn (string $word): string => 'match(lowerUTF8(name), '.SqlEscaper::literal(WordStart::pattern(mb_strtolower($word))).')',
            $words,
        );

        // Сначала то, что продавалось, по убыванию выручки: «ближайший» товар, которого никто не покупал,
        // для общего слова вроде «гель» оказывался случайным из сотен. Справочник — запасной путь.
        $sold = $this->clickHouse->readQuery(sprintf(
            'SELECT product_name AS name FROM %s WHERE %s%s GROUP BY product_name ORDER BY sum(revenue) DESC, product_name LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            str_replace('lowerUTF8(name)', 'lowerUTF8(product_name)', implode(' AND ', $conditions)),
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
            self::LIMIT,
        ));

        if ($sold !== []) {
            return array_values(array_map(static fn (array $row): string => (string) $row['name'], $sold));
        }

        $sql = sprintf(
            'SELECT name FROM %s WHERE is_active = 1 AND %s%s GROUP BY name ORDER BY name LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            implode(' AND ', $conditions),
            AccessScope::andCondition(AnalyticsSchema::TABLE_NOMENCLATURE),
            self::LIMIT,
        );

        return array_values(array_map(
            static fn (array $row): string => (string) $row['name'],
            $this->clickHouse->readQuery($sql),
        ));
    }
}
