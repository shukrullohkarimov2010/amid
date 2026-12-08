<?php

declare(strict_types=1);

namespace App\Services\Data;

use App\Contracts\KnowsTheDepartments;
use App\Exceptions\DataSourceUnavailableException;
use App\Services\Analytics\AnalyticsSchema;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Состав отдела, собранный из двух источников по артикулу.
 *
 * Ни один источник не знает пару «отдел — категория» целиком. 1С отдаёт
 * отдел у каждого артикула, но не категорию: строка остатков устроена как
 * «магазин=…;отдел=…;товар=…», и категории в ней нет. Витрина отдаёт
 * категорию у каждого артикула, но не отдел: колонки отдела в ней нет
 * вовсе. Общий ключ — артикул, по нему таблицы и сводятся.
 *
 * Направление сведения выбрано намеренно: перечень артикулов отдела
 * берётся у 1С, потому что отделы заведены там и она о них
 * первоисточник; категория берётся у витрины, потому что отбирать
 * продажи всё равно придётся её же значениями, и написание обязано
 * совпасть с ними до буквы.
 *
 * Отдел, у которого не нашлось ни одной категории, в карту не попадает:
 * пустой перечень превратился бы в отбор без условий, то есть в ответ
 * по всему магазину под именем отдела.
 */
final class OneCDepartments implements KnowsTheDepartments
{
    /**
     * Состав отделов меняется вместе с номенклатурой, то есть выгрузкой
     * раз в сутки. Час — тот же срок, что и у словаря ассортимента:
     * повторный вопрос не ходит в 1С заново, а новый товар не ждёт
     * перезапуска приложения.
     */
    private const CACHE_TTL_SECONDS = 3600;

    private const CACHE_KEY = 'analytics:departments:categories';

    public function __construct(
        private readonly OneCService $oneC,
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->map());
    }

    public function departmentOfCategory(string $category): ?string
    {
        $needle = mb_strtolower(trim($category));

        if ($needle === '') {
            return null;
        }

        $found = [];

        foreach ($this->map() as $department => $categories) {
            foreach ($categories as $name) {
                if (mb_strtolower(trim($name)) === $needle) {
                    $found[] = $department;
                    break;
                }
            }
        }

        // Одна категория в двух отделах — не отдел. Выбрать за пользователя
        // значило бы назвать чужой отдел так же уверенно, как верный.
        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @return array{department: string, categories: list<string>}|null
     */
    public function categoriesOf(string $name): ?array
    {
        $map = $this->map();
        $needle = $this->normalize($name);

        if ($needle === '') {
            return null;
        }

        $partial = [];

        foreach ($map as $department => $categories) {
            $normalized = $this->normalize($department);

            // Точное совпадение решает исход сразу: отдел, чьё название
            // целиком вложено в другое, не должен становиться
            // неоднозначностью из-за этого.
            if ($normalized === $needle) {
                return ['department' => $department, 'categories' => $categories];
            }

            if (str_contains($normalized, $needle) || str_contains($needle, $normalized)) {
                $partial[$department] = $categories;
            }
        }

        // Название, подходящее более чем одному отделу, отдела не называет.
        if (count($partial) !== 1) {
            return null;
        }

        $department = array_key_first($partial);

        return ['department' => $department, 'categories' => $partial[$department]];
    }

    /**
     * Отдел → его категории в написании витрины.
     *
     * @return array<string, list<string>>
     *
     * @throws DataSourceUnavailableException
     */
    private function map(): array
    {
        /** @var array<string, list<string>> */
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function (): array {
            // Готовая карта из витрины — если выгрузка её собрала.
            //
            // Свести отдел с категорией можно только по артикулу, а отдел
            // 1С публикует единственным способом: методом stock/all,
            // отдающим весь склад разом — 80 342 строки и 37,4 МБ ради
            // одного поля. Делать это на каждый вопрос незачем: состав
            // отделов меняется вместе с номенклатурой, то есть раз в сутки.
            // Выгрузка складывает карту в витрину, здесь она только читается.
            $stored = $this->storedMap();

            if ($stored !== []) {
                return $stored;
            }

            $departmentBySku = $this->departmentBySku();
            $categoryBySku = $this->categoryBySku();

            $map = [];

            foreach ($departmentBySku as $sku => $department) {
                $category = $categoryBySku[$sku] ?? null;

                if ($category === null) {
                    continue;
                }

                $map[$department][$category] = true;
            }

            $result = [];

            foreach ($map as $department => $categories) {
                $names = array_keys($categories);
                sort($names);
                $result[$department] = $names;
            }

            ksort($result);

            return $result;
        });
    }

    /**
     * Карта, собранная выгрузкой, — либо пустой массив, если её нет.
     *
     * Пустая карта означает «выгрузка ещё не собирала», а не «отделов нет»,
     * и потому возвращает разбор к 1С. Различать эти два случая обязательно:
     * приняв пустоту за справочник, агент отвечал бы «такого отдела
     * не существует» на любой отдел подряд.
     *
     * @return array<string, list<string>>
     */
    private function storedMap(): array
    {
        try {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT department, category FROM %s.departments ORDER BY department, category',
                config('services.clickhouse.database', 'analytics'),
            ));
        } catch (Throwable) {
            return [];
        }

        $map = [];

        foreach ($rows as $row) {
            $department = trim((string) ($row['department'] ?? ''));
            $category = trim((string) ($row['category'] ?? ''));

            if ($department === '' || $category === '') {
                continue;
            }

            $map[$department][] = $category;
        }

        return $map;
    }

    /**
     * Артикул → отдел, по данным 1С.
     *
     * @return array<string, string>
     *
     * @throws DataSourceUnavailableException
     */
    private function departmentBySku(): array
    {
        try {
            $all = $this->oneC->getStockAll();
        } catch (Throwable $e) {
            throw DataSourceUnavailableException::oneC($e->getMessage());
        }

        if (($all['success'] ?? false) !== true) {
            throw DataSourceUnavailableException::oneC();
        }

        $bySku = [];

        foreach ($all['data']['items'] ?? [] as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            $department = trim((string) ($item['department'] ?? ''));

            if ($sku === '' || $department === '') {
                continue;
            }

            $bySku[$sku] = $department;
        }

        if ($bySku === []) {
            // Пустой ответ источника — это не «отделов нет», а несостоявшаяся
            // выгрузка. Считать его за пустой справочник значило бы отвечать
            // «такого отдела не существует» на любой отдел подряд.
            throw DataSourceUnavailableException::oneC();
        }

        return $bySku;
    }

    /**
     * Артикул → категория, по данным витрины.
     *
     * @return array<string, string>
     *
     * @throws DataSourceUnavailableException
     */
    private function categoryBySku(): array
    {
        // Псевдоним агрегата НЕ повторяет имя колонки.
        //
        // «any(category) AS category» вместе с условием по той же колонке
        // ClickHouse разбирает так, что второе упоминание разрешается уже
        // в агрегат, и запрос падает с ILLEGAL_AGGREGATION. Ошибка эта
        // в проекте уже случалась и стоила трёх неработающих инструментов
        // при полностью зелёных тестах: подставная витрина принимает
        // такой запрос как ни в чём не бывало.
        $sql = sprintf(
            "SELECT sku, any(category) AS category_name FROM %s WHERE category != '' GROUP BY sku",
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
        );

        try {
            $rows = $this->clickHouse->readQuery($sql);
        } catch (Throwable $e) {
            throw DataSourceUnavailableException::clickHouse($e->getMessage());
        }

        $bySku = [];

        foreach ($rows as $row) {
            $sku = trim((string) ($row['sku'] ?? ''));
            $category = trim((string) ($row['category_name'] ?? ''));

            if ($sku !== '' && $category !== '') {
                $bySku[$sku] = $category;
            }
        }

        if ($bySku === []) {
            throw DataSourceUnavailableException::clickHouse();
        }

        return $bySku;
    }

    private function normalize(string $value): string
    {
        return (string) preg_replace(
            '/\s+/u',
            ' ',
            str_replace('ё', 'е', mb_strtolower(trim($value))),
        );
    }
}
