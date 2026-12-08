<?php

declare(strict_types=1);

namespace App\Services\TestData;

use DateTimeImmutable;
use Generator;

/**
 * Генератор тестовых данных сети продуктовых гипермаркетов.
 *
 * Данные не хранятся: они вычисляются из seed по запросу. Это сознательное
 * решение, а не экономия места.
 *
 * 1. Пять миллионов строк продаж в файлах — это сотни мегабайт, которые
 *    пришлось бы держать в репозитории или пересобирать перед каждым запуском.
 * 2. Mock-сервер 1С и загрузчик в ClickHouse — разные процессы. Вычисляя
 *    строки из одного seed, оба получают побайтно одинаковые данные, поэтому
 *    витрину можно сверять с «источником»: расхождение будет означать
 *    ошибку в ETL, а не разные наборы данных.
 * 3. Любой период можно выгрузить повторно, не перезаписывая остальные.
 *
 * Никакой связи с Laravel у класса нет специально: mock-сервер 1С поднимается
 * отдельным PHP-процессом и подключает только автозагрузчик composer.
 *
 * @phpstan-type ProductRow array{
 *     sku: string, name: string, category: string, category_code: string,
 *     department: string, department_name: string, unit: string, article: string,
 *     price: float, margin_ratio: float, popularity: float, volatility: float,
 *     is_active: int, warehouses: list<string>, launch_offset: int, discontinued_offset: int|null
 * }
 */
final class StoreDataGenerator
{
    public const DEFAULT_SEED = 20260813;

    /** Годовая инфляция: цены прошлых лет ниже сегодняшних. */
    private const ANNUAL_INFLATION = 0.07;

    /** Годовой рост сети сверх инфляции. */
    private const ANNUAL_GROWTH = 0.06;

    /**
     * Эталонная длина периода, к которой привязаны позиции заложенных событий.
     * Ровно три года — набор по умолчанию.
     */
    private const REFERENCE_SPAN_DAYS = 1095;

    /** Множители трафика по дням недели: понедельник … воскресенье. */
    private const WEEKDAY_FACTORS = [0.82, 0.80, 0.86, 0.95, 1.28, 1.42, 1.12];

    private readonly DateTimeImmutable $dateFrom;

    private readonly DateTimeImmutable $dateTo;

    /** @var list<ProductRow>|null */
    private ?array $products = null;

    /** @var array<string, int>|null индекс sku => позиция в products */
    private ?array $skuIndex = null;

    /**
     * Корзины для взвешенного выбора товара внутри категории.
     *
     * @var array<string, list<int>>|null
     */
    private ?array $categoryBuckets = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $anomalies = null;

    public function __construct(
        private readonly int $skuCount = 10000,
        string $dateFrom = '',
        string $dateTo = '',
        private readonly int $targetSalesRows = 5000000,
        private readonly int $seed = self::DEFAULT_SEED,
        private readonly int $ordersPerDay = 140,
    ) {
        $this->dateTo = new DateTimeImmutable($dateTo !== '' ? $dateTo : 'today');
        $this->dateFrom = new DateTimeImmutable($dateFrom !== '' ? $dateFrom : $this->dateTo->modify('-3 years +1 day')->format('Y-m-d'));
    }

    public function dateFrom(): string
    {
        return $this->dateFrom->format('Y-m-d');
    }

    public function dateTo(): string
    {
        return $this->dateTo->format('Y-m-d');
    }

    public function dayCount(): int
    {
        return (int) $this->dateFrom->diff($this->dateTo)->days + 1;
    }

    // ------------------------------------------------------------------
    // Справочники
    // ------------------------------------------------------------------

    /**
     * Отделы магазина — подразделения в терминах 1С.
     *
     * @return list<array{ref_key: string, code: string, name: string}>
     */
    public function departments(): array
    {
        $departments = [];

        foreach (StoreCatalogData::DEPARTMENTS as $code => $name) {
            $departments[] = [
                'ref_key' => $this->guid('department|'.$code),
                'code' => $code,
                'name' => $name,
            ];
        }

        return $departments;
    }

    /**
     * Торговые объекты.
     *
     * @return list<array{ref_key: string, code: string, name: string, city: string, factor: float, selling: bool}>
     */
    public function warehouses(): array
    {
        $warehouses = [];

        foreach (StoreCatalogData::WAREHOUSES as $warehouse) {
            $warehouses[] = ['ref_key' => $this->guid('warehouse|'.$warehouse['code'])] + $warehouse;
        }

        return $warehouses;
    }

    /**
     * Только те объекты, где идут продажи: у распределительного центра
     * есть остатки, но нет чеков.
     *
     * @return list<array{ref_key: string, code: string, name: string, city: string, factor: float, selling: bool}>
     */
    public function sellingWarehouses(): array
    {
        return array_values(array_filter($this->warehouses(), static fn (array $w): bool => $w['selling']));
    }

    /**
     * Справочник номенклатуры целиком.
     *
     * @return list<ProductRow>
     */
    public function products(): array
    {
        if ($this->products !== null) {
            return $this->products;
        }

        $products = [];
        $warehouseCodes = array_map(
            static fn (array $w): string => $w['code'],
            $this->sellingWarehouses(),
        );
        $days = $this->dayCount();

        foreach (StoreCatalogData::CATEGORIES as $category) {
            $needed = max(1, (int) round($category['share'] * $this->skuCount));
            $products = array_merge(
                $products,
                $this->buildCategoryProducts($category, $needed, $warehouseCodes, $days),
            );
        }

        $this->products = $products;
        $this->skuIndex = [];

        foreach ($products as $position => $product) {
            $this->skuIndex[$product['sku']] = $position;
        }

        return $this->products;
    }

    /**
     * @return ProductRow|null
     */
    public function product(string $sku): ?array
    {
        $products = $this->products();
        $position = $this->skuIndex[$sku] ?? null;

        return $position === null ? null : $products[$position];
    }

    /**
     * Товары одной категории.
     *
     * @param  array<string, mixed>  $category
     * @param  list<string>  $warehouseCodes
     * @return list<ProductRow>
     */
    private function buildCategoryProducts(array $category, int $needed, array $warehouseCodes, int $days): array
    {
        $items = $category['items'];
        $brands = $category['brands'];
        $variants = $category['variants'];

        $itemCount = count($items);
        $brandCount = count($brands);
        $space = $itemCount * $brandCount * count($variants);

        // Комбинации перебираются шагом, взаимно простым с размером
        // пространства: так наименования не повторяются и при этом не идут
        // подряд («Молоко Лугово 0,5 л», «Молоко Лугово 1 л», …), из-за чего
        // соседние артикулы выглядели бы клонами друг друга.
        $step = $this->coprimeStep($space);
        $products = [];

        for ($n = 0; $n < $needed; $n++) {
            $combination = ($n * $step + 17) % $space;

            $itemIndex = $combination % $itemCount;
            $item = $items[$itemIndex];
            $brand = $brands[intdiv($combination, $itemCount) % $brandCount];
            $variant = $variants[intdiv($combination, $itemCount * $brandCount)];

            $sku = sprintf('%s-%05d', $category['code'], $n + 1);
            $rng = Rng::forKey($this->seed, 'product|'.$sku);

            // Ранг задаёт популярность: несколько «локомотивов» на категорию,
            // длинный хвост почти неподвижных позиций. Ровное распределение
            // сделало бы ABC-анализ бессмысленным — все товары попали бы в B.
            $rank = $n + 1;
            $popularity = $category['turnover'] / ($rank ** 0.82);

            // Цена берётся не из всего диапазона категории, а из окрестности
            // места, которое товар занимает в списке: списки упорядочены от
            // дешёвого к дорогому. Иначе кефир мог бы стоить как сыр — на
            // распределении это не сказывается, но при просмотре выдачи
            // в чате такие цены сразу выдают выдуманность данных.
            $price = $this->roundPrice($this->priceForItem($category, $itemIndex, $itemCount, $rng));

            // Часть ассортимента живёт не весь период: новинки появляются
            // в середине, часть позиций выводится. Без этого «продажи упали
            // до нуля» никогда бы не имело законной причины.
            $launchOffset = $rng->chance(0.06) ? $rng->int((int) ($days * 0.3), $days - 45) : 0;
            $discontinuedOffset = $launchOffset === 0 && $rng->chance(0.04)
                ? $rng->int((int) ($days * 0.4), $days - 30)
                : null;

            $products[] = [
                'sku' => $sku,
                'name' => trim("{$item} «{$brand}» {$variant}"),
                'category' => $category['name'],
                'category_code' => $category['code'],
                'department' => $category['department'],
                'department_name' => StoreCatalogData::DEPARTMENTS[$category['department']],
                'unit' => $category['unit'],
                'article' => $this->article($sku),
                'price' => $price,
                'margin_ratio' => round($rng->between($category['margin'][0], $category['margin'][1]), 4),
                'popularity' => $popularity,
                // Разброс спроса: стабильные товары (хлеб, молоко) против
                // импульсных. Нужен, чтобы XYZ-анализ давал разные классы.
                'volatility' => round($rng->between(0.10, 0.85), 3),
                'is_active' => $discontinuedOffset === null ? 1 : 0,
                'warehouses' => $this->assortmentFor($rng, $rank, $needed, $warehouseCodes),
                'launch_offset' => $launchOffset,
                'discontinued_offset' => $discontinuedOffset,
            ];
        }

        return $products;
    }

    /**
     * В каких магазинах продаётся товар.
     *
     * Ходовые позиции стоят везде, хвост — в нескольких магазинах. Полный
     * ассортимент в каждом магазине дал бы 110 000 строк остатков, одинаковых
     * с точностью до количества, и вопрос «где нет товара» потерял бы смысл.
     *
     * @param  list<string>  $warehouseCodes
     * @return list<string>
     */
    private function assortmentFor(Rng $rng, int $rank, int $categorySize, array $warehouseCodes): array
    {
        $share = $rank / max(1, $categorySize);

        $count = match (true) {
            $share < 0.15 => count($warehouseCodes),
            $share < 0.40 => $rng->int(8, count($warehouseCodes)),
            $share < 0.75 => $rng->int(4, 9),
            default => $rng->int(1, 5),
        };

        $shuffled = $warehouseCodes;
        // Перемешивание Фишера — Йетса на нашем ГПСЧ: shuffle() зависит от
        // глобального seed и сломал бы воспроизводимость.
        for ($i = count($shuffled) - 1; $i > 0; $i--) {
            $j = $rng->int(0, $i);
            [$shuffled[$i], $shuffled[$j]] = [$shuffled[$j], $shuffled[$i]];
        }

        $selected = array_slice($shuffled, 0, $count);
        sort($selected);

        return array_values($selected);
    }

    // ------------------------------------------------------------------
    // Остатки
    // ------------------------------------------------------------------

    /**
     * Остатки на текущий момент: снимок, истории не содержит.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function stockRows(): Generator
    {
        $updatedAt = $this->dateTo->setTime(4, 30)->format('Y-m-d H:i:s');

        foreach ($this->products() as $product) {
            $codes = $product['warehouses'];

            // Распределительный центр держит запас по всему ассортименту:
            // именно там лежит товар, которого нет в магазинах.
            $codes[] = 'DC1';

            foreach ($codes as $code) {
                $rng = Rng::forKey($this->seed, "stock|{$product['sku']}|{$code}");

                if ($product['is_active'] === 0) {
                    // Выведенная позиция: остатки распроданы, кое-где висят хвосты.
                    $quantity = $rng->chance(0.25) ? (float) $rng->int(1, 9) : 0.0;
                } elseif ($code === 'DC1') {
                    $quantity = round($product['popularity'] * $rng->between(180, 900), 3);
                } else {
                    // Дефицит: примерно каждая одиннадцатая позиция в нуле.
                    // Продажи по ней при этом были — на этом проверяется,
                    // ловит ли отчёт out-of-stock, а не только «мало осталось».
                    $quantity = $rng->chance(0.09)
                        ? 0.0
                        : round(max(0.0, $rng->normal($product['popularity'] * 45 + 12, $product['popularity'] * 30 + 8, 0)), 3);
                }

                $reserved = $quantity > 0 ? min($quantity, $quantity * $rng->between(0.0, 0.18)) : 0.0;

                // Штучный товар не бывает дробным: «40,22 пачки молока»
                // на остатках сразу выдало бы синтетику.
                $precision = $product['unit'] === 'шт' ? 0 : 3;
                $quantity = round($quantity, $precision);
                $reserved = round($reserved, $precision);

                yield [
                    'sku' => $product['sku'],
                    'product_name' => $product['name'],
                    'category' => $product['category'],
                    'department' => $product['department'],
                    'department_name' => $product['department_name'],
                    'warehouse' => $this->warehouseName($code),
                    'warehouse_code' => $code,
                    'quantity' => $quantity,
                    'reserved' => $reserved,
                    'price' => $this->priceAt($product, $this->dateTo, $code),
                    'updated_at' => $updatedAt,
                ];
            }
        }
    }

    // ------------------------------------------------------------------
    // Продажи
    // ------------------------------------------------------------------

    /**
     * Строки продаж за один день по всей сети.
     *
     * Одна строка — позиция в чеке, как и описано в витрине: агрегировать
     * до товара-дня нельзя, иначе средний чек и число чеков посчитать не из чего.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function salesRowsForDate(string $date): Generator
    {
        $day = new DateTimeImmutable($date);

        if ($day < $this->dateFrom || $day > $this->dateTo) {
            return;
        }

        $dayOffset = (int) $this->dateFrom->diff($day)->days;
        $categoryWeights = $this->categoryWeightsFor($day);
        $basePerStore = $this->baseLinesPerStoreDay();
        $seasonFactor = $this->dayFactor($day);

        foreach ($this->sellingWarehouses() as $warehouse) {
            $code = $warehouse['code'];

            if ($this->isClosed($code, $day)) {
                continue;
            }

            $rng = Rng::forKey($this->seed, "sales|{$date}|{$code}");
            $lines = (int) round($basePerStore * $warehouse['factor'] * $seasonFactor * $rng->between(0.88, 1.12));

            if ($lines <= 0) {
                continue;
            }

            yield from $this->receiptsFor($rng, $day, $dayOffset, $warehouse, $lines, $categoryWeights);
        }
    }

    /**
     * Строки продаж за период. Итератор, а не массив: пять миллионов строк
     * в памяти не помещаются ни у mock-сервера, ни у загрузчика.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function salesRowsBetween(string $dateFrom, string $dateTo): Generator
    {
        $cursor = new DateTimeImmutable($dateFrom);
        $end = new DateTimeImmutable($dateTo);

        while ($cursor <= $end) {
            yield from $this->salesRowsForDate($cursor->format('Y-m-d'));
            $cursor = $cursor->modify('+1 day');
        }
    }

    /**
     * Чеки одного магазина за один день.
     *
     * @param  array<string, mixed>  $warehouse
     * @param  array{codes: list<string>, cumulative: list<float>, total: float}  $categoryWeights
     * @return Generator<int, array<string, mixed>>
     */
    private function receiptsFor(
        Rng $rng,
        DateTimeImmutable $day,
        int $dayOffset,
        array $warehouse,
        int $lines,
        array $categoryWeights,
    ): Generator {
        $date = $day->format('Y-m-d');
        $code = $warehouse['code'];
        $produced = 0;
        $receipt = 0;

        while ($produced < $lines) {
            $receipt++;
            $receiptLines = $this->receiptSize($rng);
            $documentId = sprintf('Ч-%s-%s-%05d', $code, $day->format('Ymd'), $receipt);

            for ($i = 0; $i < $receiptLines && $produced < $lines; $i++) {
                $product = $this->pickProduct($rng, $categoryWeights, $code);

                if ($product === null) {
                    continue;
                }

                if ($dayOffset < $product['launch_offset']) {
                    continue;
                }

                if ($product['discontinued_offset'] !== null && $dayOffset > $product['discontinued_offset']) {
                    continue;
                }

                $row = $this->salesLine($rng, $product, $day, $dayOffset, $code, $documentId);

                if ($row === null) {
                    continue;
                }

                $produced++;

                yield $row;
            }
        }
    }

    /**
     * Одна строка чека.
     *
     * @param  ProductRow  $product
     * @return array<string, mixed>|null
     */
    private function salesLine(
        Rng $rng,
        array $product,
        DateTimeImmutable $day,
        int $dayOffset,
        string $warehouseCode,
        string $documentId,
    ): ?array {
        $modifier = $this->anomalyModifier($product, $warehouseCode, $dayOffset);

        if ($modifier['skip']) {
            return null;
        }

        // Товар с нулевой вероятностью покупки при аномалии-провале всё же
        // иногда продаётся: полный ноль по категории выглядел бы как сбой
        // выгрузки, а не как сломавшийся холодильник.
        if ($modifier['factor'] < 1.0 && ! $rng->chance($modifier['factor'])) {
            return null;
        }

        $quantity = $this->quantityFor($rng, $product, $modifier['factor']);
        $price = $this->priceAt($product, $day, $warehouseCode) * $modifier['price_factor'];

        // Скидка по акции или по карте лояльности. Обычно она не съедает
        // маржу целиком: продажа ниже себестоимости бывает, но это отдельное
        // событие («уценка перед сроком годности»), а не каждый шестой чек —
        // иначе в категориях с низкой наценкой отчёт по рентабельности ушёл бы
        // в минус целиком, и настоящую проблему в нём было бы не разглядеть.
        $discount = 0.0;

        if ($rng->chance(0.17)) {
            $discount = min($rng->between(0.05, 0.30), $product['margin_ratio'] * 0.85);
        } elseif ($rng->chance(0.02)) {
            $discount = $rng->between(0.30, 0.55);
        }

        $revenue = round($price * $quantity * (1 - $discount), 2);

        if ($revenue <= 0) {
            return null;
        }

        // Себестоимость от базовой цены, а не от цены со скидкой: скидка
        // съедает маржу, и продажа в минус — нормальное явление, которое
        // отчёт по рентабельности обязан показывать.
        $baseCost = $this->priceAt($product, $day, $warehouseCode) * (1 - $product['margin_ratio']);
        $cost = round($baseCost * $quantity * $rng->between(0.97, 1.03), 2);

        return [
            'date' => $day->format('Y-m-d'),
            'sku' => $product['sku'],
            'product_name' => $product['name'],
            'category' => $product['category'],
            'department' => $product['department'],
            'department_name' => $product['department_name'],
            'warehouse' => $this->warehouseName($warehouseCode),
            'warehouse_code' => $warehouseCode,
            'quantity' => $quantity,
            'revenue' => $revenue,
            'cost' => $cost,
            'margin' => round($revenue - $cost, 2),
            'document_id' => $documentId,
        ];
    }

    /**
     * Количество в строке чека.
     *
     * @param  ProductRow  $product
     */
    private function quantityFor(Rng $rng, array $product, float $factor): float
    {
        // Множитель больше единицы — это всплеск спроса (акция, ажиотаж).
        // Он влияет именно на количество в строке, а не на частоту попадания
        // товара в чек: список позиций для выбора собирается один раз на весь
        // период, и подмешивать в него акционный товар пришлось бы пересчётом
        // всех весов на каждый день. Для «2 по цене 1» рост числа единиц
        // в чеке — и есть верная картина.
        //
        // Множитель меньше единицы отрабатывает раньше, отсевом самой строки,
        // поэтому здесь он не применяется: иначе провал учёлся бы дважды.
        $boost = max(1.0, $factor);

        if ($product['unit'] === 'кг') {
            return round(max(0.05, $rng->normal(0.75 * $boost, 0.45 * $boost, 0.05, 9.0 * $boost)), 3);
        }

        $base = $rng->chance(0.72) ? 1 : $rng->int(2, 4);

        if ($boost > 1.0) {
            $base = max(1, (int) round($base * $boost * $rng->between(0.7, 1.3)));
        }

        return (float) $base;
    }

    /**
     * Сколько позиций в чеке.
     */
    private function receiptSize(Rng $rng): int
    {
        $roll = $rng->float();

        return match (true) {
            $roll < 0.34 => $rng->int(1, 2),
            $roll < 0.74 => $rng->int(3, 5),
            $roll < 0.95 => $rng->int(6, 12),
            default => $rng->int(13, 26),
        };
    }

    /**
     * Выбрать товар: сначала категория по сезонному весу, затем позиция
     * внутри категории по популярности.
     *
     * @param  array{codes: list<string>, cumulative: list<float>, total: float}  $categoryWeights
     * @return ProductRow|null
     */
    private function pickProduct(Rng $rng, array $categoryWeights, string $warehouseCode): ?array
    {
        $target = $rng->float() * $categoryWeights['total'];
        // Последняя категория — запасной вариант: при округлении суммы весов
        // цель изредка оказывается чуть больше последней границы.
        $index = count($categoryWeights['codes']) - 1;

        foreach ($categoryWeights['cumulative'] as $position => $bound) {
            if ($target <= $bound) {
                $index = $position;
                break;
            }
        }

        $buckets = $this->categoryBuckets()[$categoryWeights['codes'][$index]] ?? [];

        if ($buckets === []) {
            return null;
        }

        $products = $this->products();

        // Три попытки найти позицию, которая есть в этом магазине. Больше
        // не нужно: ходовые товары стоят везде, а перебирать весь ассортимент
        // ради редкой позиции — это лишние миллионы итераций на выгрузку.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $product = $products[$buckets[$rng->int(0, count($buckets) - 1)]];

            if (in_array($warehouseCode, $product['warehouses'], true)) {
                return $product;
            }
        }

        return null;
    }

    /**
     * Корзины взвешенного выбора по категориям.
     *
     * Массив фиксированного размера, где индекс товара встречается тем чаще,
     * чем он популярнее. Выбор становится O(1) вместо двоичного поиска по
     * накопленным весам — на пяти миллионах строк разница ощутима.
     *
     * @return array<string, list<int>>
     */
    private function categoryBuckets(): array
    {
        if ($this->categoryBuckets !== null) {
            return $this->categoryBuckets;
        }

        $byCategory = [];

        foreach ($this->products() as $position => $product) {
            $byCategory[$product['category_code']][] = $position;
        }

        $buckets = [];

        foreach ($byCategory as $categoryCode => $positions) {
            $products = $this->products();
            $weights = [];
            $total = 0.0;

            foreach ($positions as $position) {
                $weight = $products[$position]['popularity'];
                $total += $weight;
                $weights[] = $total;
            }

            $size = min(8192, max(256, count($positions) * 6));
            $last = count($weights) - 1;
            $bucket = [];
            $cursor = 0;

            for ($b = 0; $b < $size; $b++) {
                $target = ($b + 0.5) / $size * $total;

                while ($cursor < $last && $weights[$cursor] < $target) {
                    $cursor++;
                }

                $bucket[] = $positions[$cursor];
            }

            $buckets[$categoryCode] = $bucket;
        }

        return $this->categoryBuckets = $buckets;
    }

    /**
     * Веса категорий на конкретный день с учётом сезонности.
     *
     * @return array{codes: list<string>, cumulative: list<float>, total: float}
     */
    private function categoryWeightsFor(DateTimeImmutable $day): array
    {
        $dayOfYear = (int) $day->format('z');
        $codes = [];
        $cumulative = [];
        $total = 0.0;

        foreach (StoreCatalogData::CATEGORIES as $category) {
            $peakDay = ($category['peak_month'] - 1) * 30.4 + 15;
            $season = 1 + $category['amplitude'] * cos(2 * M_PI * ($dayOfYear - $peakDay) / 365);

            $total += $category['share'] * $category['turnover'] * $season;
            $codes[] = $category['code'];
            $cumulative[] = $total;
        }

        return ['codes' => $codes, 'cumulative' => $cumulative, 'total' => $total];
    }

    /**
     * Общий множитель спроса на день: тренд сети, день недели, праздники.
     */
    private function dayFactor(DateTimeImmutable $day): float
    {
        $yearsFromStart = ((int) $this->dateFrom->diff($day)->days) / 365.25;
        $trend = (1 + self::ANNUAL_GROWTH) ** $yearsFromStart;

        $weekday = self::WEEKDAY_FACTORS[(int) $day->format('N') - 1];
        $holiday = StoreCatalogData::HOLIDAY_FACTORS[$day->format('m-d')] ?? 1.0;

        return $trend * $weekday * $holiday;
    }

    /**
     * Базовое число строк на магазин в день, подобранное так, чтобы суммарный
     * объём вышел близким к заказанному.
     */
    private function baseLinesPerStoreDay(): float
    {
        $factorSum = array_sum(array_map(
            static fn (array $w): float => $w['factor'],
            $this->sellingWarehouses(),
        ));

        // Средний множитель дня недели и тренда около единицы, поэтому
        // достаточно разделить цель на число дней и суммарный размер сети.
        $meanWeekday = array_sum(self::WEEKDAY_FACTORS) / 7;
        $meanTrend = (1 + self::ANNUAL_GROWTH) ** ($this->dayCount() / 730.5);

        return $this->targetSalesRows / max(1, $this->dayCount() * $factorSum * $meanWeekday * $meanTrend);
    }

    // ------------------------------------------------------------------
    // Заказы
    // ------------------------------------------------------------------

    /**
     * Клиентские заказы за день (доставка и самовывоз).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function orderRowsForDate(string $date): Generator
    {
        $day = new DateTimeImmutable($date);

        if ($day < $this->dateFrom || $day > $this->dateTo) {
            return;
        }

        $rng = Rng::forKey($this->seed, "orders|{$date}");
        $warehouses = $this->sellingWarehouses();
        $count = (int) round($this->ordersPerDay * $this->dayFactor($day) * $rng->between(0.85, 1.15));

        // Номера сквозные внутри магазина, а не по всей сети: иначе у каждого
        // магазина за день оказывался бы разрозненный набор номеров вроде
        // 3, 17, 42, и обратиться к заказу по номеру было бы невозможно,
        // не выгрузив сначала весь список.
        $counters = [];

        for ($n = 1; $n <= $count; $n++) {
            $warehouse = $warehouses[$rng->int(0, count($warehouses) - 1)];

            if ($this->isClosed($warehouse['code'], $day)) {
                continue;
            }

            $number = $counters[$warehouse['code']] = ($counters[$warehouse['code']] ?? 0) + 1;

            $itemsCount = $rng->int(1, 22);
            // Онлайн-корзина крупнее среднего чека в зале: доставку ради
            // одной пачки молока не заказывают.
            $amount = round($itemsCount * $rng->logUniform(120, 900), 2);

            $createdAt = $day->setTime($rng->int(7, 22), $rng->int(0, 59), $rng->int(0, 59));
            $status = $this->orderStatus($rng, $day);
            $updatedAt = $status === 'Новый'
                ? $createdAt
                : $createdAt->modify('+'.$rng->int(20, 4300).' minutes');

            yield [
                'order_id' => sprintf('З-%s-%s-%04d', $warehouse['code'], $day->format('Ymd'), $number),
                'customer_name' => $this->customerName($rng),
                'status' => $status,
                'warehouse' => $warehouse['name'],
                'warehouse_code' => $warehouse['code'],
                'total_amount' => $amount,
                'items_count' => $itemsCount,
                'created_at' => $createdAt->format('Y-m-d H:i:s'),
                'updated_at' => min($updatedAt, $this->dateTo->setTime(23, 59, 59))->format('Y-m-d H:i:s'),
            ];
        }
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function orderRowsBetween(string $dateFrom, string $dateTo): Generator
    {
        $cursor = new DateTimeImmutable($dateFrom);
        $end = new DateTimeImmutable($dateTo);

        while ($cursor <= $end) {
            yield from $this->orderRowsForDate($cursor->format('Y-m-d'));
            $cursor = $cursor->modify('+1 day');
        }
    }

    /**
     * Имя клиента с согласованной по роду фамилией.
     */
    private function customerName(Rng $rng): string
    {
        $surname = $rng->pick(StoreCatalogData::LAST_NAMES);

        if ($rng->chance(0.5)) {
            return $rng->pick(StoreCatalogData::MALE_NAMES).' '.$surname;
        }

        return $rng->pick(StoreCatalogData::FEMALE_NAMES).' '.$surname.'а';
    }

    /**
     * Свежие заказы ещё не успели доехать, поэтому у них другой набор статусов.
     */
    private function orderStatus(Rng $rng, DateTimeImmutable $day): string
    {
        $daysAgo = (int) $day->diff($this->dateTo)->days;

        if ($daysAgo <= 1) {
            return $rng->pick(['Новый', 'В обработке', 'Собран']);
        }

        if ($daysAgo <= 3) {
            return $rng->pick(['В обработке', 'Собран', 'Отгружен', 'Доставлен', 'Отменён']);
        }

        $roll = $rng->float();
        $accumulated = 0.0;

        foreach (StoreCatalogData::ORDER_STATUSES as $status => $share) {
            $accumulated += $share;

            if ($roll <= $accumulated) {
                return $status;
            }
        }

        return 'Доставлен';
    }

    // ------------------------------------------------------------------
    // Аномалии
    // ------------------------------------------------------------------

    /**
     * Заложенные в данные события.
     *
     * Без них поиск аномалий и объяснение изменений проверить нечем: на ровных
     * данных инструмент честно отвечает «ничего не найдено», и отличить
     * работающий алгоритм от сломанного невозможно.
     *
     * Смещения считаются от конца периода, поэтому события всегда попадают
     * внутрь диапазона, каким бы он ни был.
     *
     * @return list<array<string, mixed>>
     */
    public function anomalies(): array
    {
        if ($this->anomalies !== null) {
            return $this->anomalies;
        }

        $this->anomalies = [];

        $promoSku = $this->nthSkuOfCategory('DRNK', 3);
        $priceErrorSku = $this->nthSkuOfCategory('ALCO', 8);

        // Позиции заданы отступом от конца трёхлетнего периода. Для более
        // короткого набора они пересчитываются пропорционально: иначе на
        // периоде в пару месяцев все события схлопывались бы в первый день,
        // наложились друг на друга и перестали быть распознаваемыми.
        $events = [
            [
                'type' => 'demand_spike',
                'title' => 'Ажиотажный спрос на бакалею',
                'category_code' => 'GROC',
                'from_end' => 330,
                'duration' => 4,
                'factor' => 2.1,
                'description' => 'Пять дней повышенного спроса на крупы и масло по всей сети.',
            ],
            [
                'type' => 'promo',
                'title' => 'Акция «2 по цене 1»',
                'sku' => $promoSku,
                'from_end' => 200,
                'duration' => 14,
                'factor' => 5.0,
                'description' => "Продажи {$promoSku} по сети выросли впятеро на две недели.",
            ],
            [
                'type' => 'equipment',
                'title' => 'Отказ холодильного оборудования',
                'warehouse' => 'S08',
                'category_code' => 'FROZ',
                'from_end' => 140,
                'duration' => 8,
                'factor' => 0.15,
                'description' => 'В Казани девять дней почти не продавалась заморозка.',
            ],
            [
                'type' => 'closure',
                'title' => 'Магазин закрыт на ремонт',
                'warehouse' => 'S05',
                'from_end' => 95,
                'duration' => 5,
                'factor' => 0.0,
                'description' => 'Гипермаркет Подольск не работал шесть дней: продаж нет вовсе.',
            ],
            [
                'type' => 'price_error',
                'title' => 'Ошибка в ценнике',
                'warehouse' => 'S03',
                'sku' => $priceErrorSku,
                'from_end' => 45,
                'duration' => 0,
                'factor' => 3.0,
                'price_factor' => 0.1,
                'description' => "Один день {$priceErrorSku} в Москве-Восток продавался в десять раз дешевле: выручка просела, маржа ушла в минус.",
            ],
        ];

        $lastDay = max(0, $this->dayCount() - 1);
        $scale = min(1.0, $lastDay / self::REFERENCE_SPAN_DAYS);

        foreach ($events as $event) {
            $from = (int) round((1 - $event['from_end'] / self::REFERENCE_SPAN_DAYS) * $lastDay);
            $from = max(0, min($lastDay, $from));

            $event['from'] = $from;
            $event['to'] = min($lastDay, $from + max(0, (int) round($event['duration'] * $scale)));

            $this->anomalies[] = $event;
        }

        return $this->anomalies;
    }

    /**
     * Аномалии в человекочитаемом виде — для документации и для проверки того,
     * что нашёл агент.
     *
     * @return list<array{title: string, period: string, scope: string, description: string}>
     */
    public function anomalyReport(): array
    {
        $report = [];

        foreach ($this->anomalies() as $anomaly) {
            $from = $this->dateFrom->modify('+'.$anomaly['from'].' days')->format('Y-m-d');
            $to = $this->dateFrom->modify('+'.$anomaly['to'].' days')->format('Y-m-d');

            $scope = [];
            if (isset($anomaly['warehouse'])) {
                $scope[] = $this->warehouseName($anomaly['warehouse']);
            }
            if (isset($anomaly['category_code'])) {
                $scope[] = $this->categoryName($anomaly['category_code']);
            }
            if (isset($anomaly['sku'])) {
                $scope[] = $anomaly['sku'];
            }

            $report[] = [
                'title' => $anomaly['title'],
                'period' => $from === $to ? $from : "{$from} — {$to}",
                'scope' => $scope === [] ? 'вся сеть' : implode(', ', $scope),
                'description' => $anomaly['description'],
            ];
        }

        return $report;
    }

    /**
     * Как аномалии меняют конкретную строку продажи.
     *
     * @param  ProductRow  $product
     * @return array{skip: bool, factor: float, price_factor: float}
     */
    private function anomalyModifier(array $product, string $warehouseCode, int $dayOffset): array
    {
        $factor = 1.0;
        $priceFactor = 1.0;

        foreach ($this->anomalies() as $anomaly) {
            if ($dayOffset < $anomaly['from'] || $dayOffset > $anomaly['to']) {
                continue;
            }

            if (isset($anomaly['warehouse']) && $anomaly['warehouse'] !== $warehouseCode) {
                continue;
            }

            if (isset($anomaly['category_code']) && $anomaly['category_code'] !== $product['category_code']) {
                continue;
            }

            if (isset($anomaly['sku']) && $anomaly['sku'] !== $product['sku']) {
                continue;
            }

            if ($anomaly['factor'] === 0.0) {
                return ['skip' => true, 'factor' => 0.0, 'price_factor' => 1.0];
            }

            $factor *= $anomaly['factor'];
            $priceFactor *= $anomaly['price_factor'] ?? 1.0;
        }

        return ['skip' => false, 'factor' => $factor, 'price_factor' => $priceFactor];
    }

    /**
     * Закрыт ли магазин в этот день.
     */
    private function isClosed(string $warehouseCode, DateTimeImmutable $day): bool
    {
        $dayOffset = (int) $this->dateFrom->diff($day)->days;

        foreach ($this->anomalies() as $anomaly) {
            if (($anomaly['type'] ?? '') !== 'closure') {
                continue;
            }

            if (($anomaly['warehouse'] ?? '') === $warehouseCode
                && $dayOffset >= $anomaly['from']
                && $dayOffset <= $anomaly['to']) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Вспомогательное
    // ------------------------------------------------------------------

    /**
     * Цена товара на дату в конкретном магазине.
     *
     * Базовая цена задана на конец периода, в прошлое она пересчитывается
     * инфляцией: без этого выручка трёхлетней давности была бы такой же,
     * как сегодня, и любой отчёт по динамике цен оказался бы плоским.
     *
     * @param  ProductRow  $product
     */
    private function priceAt(array $product, DateTimeImmutable $day, string $warehouseCode): float
    {
        $yearsBack = ((int) $day->diff($this->dateTo)->days) / 365.25;
        $regional = 1 + (crc32($warehouseCode) % 17 - 8) / 100;

        return round($product['price'] / ((1 + self::ANNUAL_INFLATION) ** $yearsBack) * $regional, 2);
    }

    /**
     * Базовая цена товара: геометрическая интерполяция диапазона категории
     * по месту предмета в списке плюс разброс на марку и фасовку.
     *
     * @param  array<string, mixed>  $category
     */
    private function priceForItem(array $category, int $itemIndex, int $itemCount, Rng $rng): float
    {
        [$min, $max] = $category['price'];
        $position = ($itemIndex + $rng->between(0.15, 0.85)) / max(1, $itemCount);

        return $min * (($max / $min) ** $position) * $rng->between(0.85, 1.3);
    }

    private function roundPrice(float $price): float
    {
        if ($price < 100) {
            return round($price) - 0.1;
        }

        if ($price < 1000) {
            return round($price / 10) * 10 - 1;
        }

        return round($price / 50) * 50 - 1;
    }

    private function warehouseName(string $code): string
    {
        foreach (StoreCatalogData::WAREHOUSES as $warehouse) {
            if ($warehouse['code'] === $code) {
                return $warehouse['name'];
            }
        }

        return $code;
    }

    private function categoryName(string $code): string
    {
        foreach (StoreCatalogData::CATEGORIES as $category) {
            if ($category['code'] === $code) {
                return $category['name'];
            }
        }

        return $code;
    }

    private function nthSkuOfCategory(string $categoryCode, int $position): string
    {
        return sprintf('%s-%05d', $categoryCode, $position);
    }

    /**
     * Штрихкод-подобный артикул поставщика.
     */
    private function article(string $sku): string
    {
        return '46'.substr(str_pad((string) abs(crc32($sku)), 11, '0', STR_PAD_LEFT), 0, 11);
    }

    /**
     * Детерминированный GUID для ссылок 1С.
     */
    private function guid(string $key): string
    {
        $hash = md5($this->seed.'|'.$key);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }

    /**
     * Шаг перебора комбинаций, взаимно простой с размером пространства.
     */
    private function coprimeStep(int $space): int
    {
        $step = max(3, (int) ($space * 0.6180339887));

        while ($this->gcd($step, $space) !== 1) {
            $step++;
        }

        return $step;
    }

    private function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return abs($a);
    }
}
