<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use Throwable;

/**
 * Магазин с остатками, но без единой продажи в данных: спрос, «что заканчивается», выручку и чеки по нему считать не из
 * чего, и пустой ответ без этого факта читается как «всё в порядке».
 */
final class StoreActivity
{
    public function __construct(
        private readonly SqlValidator $validator,
        private readonly SqlExecutor $executor,
    ) {}

    /**
     * Номера магазинов, по которым отбирает запрос (`store_number = 9`, `store_number IN (5, 9)`, `store = '… Амид-9'`).
     *
     * @return list<int>
     */
    public static function numbersIn(string $sql): array
    {
        preg_match_all('/\bstore_number\s*(?:=\s*(\d{1,3})\b|IN\s*\(([\d\s,]+)\))/i', $sql, $byNumber, PREG_SET_ORDER);
        preg_match_all("/\\bstore\\s*(?:=\\s*('[^']*')|IN\\s*\\(((?:\\s*'[^']*'\\s*,?)+)\\))/iu", $sql, $byName, PREG_SET_ORDER);

        $numbers = [];

        foreach ($byNumber as $match) {
            preg_match_all('/\d+/', ($match[1] ?? '').','.($match[2] ?? ''), $found);
            $numbers = [...$numbers, ...array_map('intval', $found[0])];
        }

        foreach ($byName as $match) {
            preg_match_all("/'([^']*)'/u", ($match[1] ?? '').($match[2] ?? ''), $names);
            $numbers = [...$numbers, ...array_filter(array_map(self::numberOf(...), $names[1]), 'is_int')];
        }

        return array_values(array_unique($numbers));
    }

    /**
     * «Магазин Амид-19 (ЦУМ)» → 19; null — номера в названии нет.
     */
    public static function numberOf(string $name): ?int
    {
        return preg_match('/-\s*(\d{1,3})(?!\d)/u', $name, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * @return array{number: int, positions: int, positive: int, negative: int, first: string, last: string}|null
     *                                                                                                            null — продажи есть, магазина в остатках не видно или проверить не удалось
     */
    public function silent(int $number, ?AccessScope $scope): ?array
    {
        try {
            // Сначала остатки: это быстро, и по неизвестному номеру продажи не просматриваются.
            $stock = $this->rows('SELECT count() AS positions, countIf(available_real > 0) AS positive, countIf(available_real < 0) AS negative FROM stock_coverage WHERE store_number = '.$number, $scope)[0] ?? [];

            if ((int) ($stock['positions'] ?? 0) === 0 || $this->rows('SELECT date FROM sales WHERE store_number = '.$number.' LIMIT 1', $scope) !== []) {
                return null;
            }

            $window = $this->rows('SELECT min(date) AS first_day, max(date) AS last_day FROM sales', $scope)[0] ?? [];
        } catch (Throwable) {
            return null;
        }

        if (! isset($window['first_day'], $window['last_day'])) {
            return null;
        }

        return [
            'number' => $number,
            'positions' => (int) $stock['positions'],
            'positive' => (int) ($stock['positive'] ?? 0),
            'negative' => (int) ($stock['negative'] ?? 0),
            'first' => (string) $window['first_day'],
            'last' => (string) $window['last_day'],
        ];
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    private function rows(string $sql, ?AccessScope $scope): array
    {
        return $this->executor->run($this->validator->validate($sql), $scope)->rows;
    }
}
