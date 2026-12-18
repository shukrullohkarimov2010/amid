<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Contracts\KnowsTheAssortment;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Authorization\StoreScope;
use App\Services\Data\ClickHouseService;
use App\Support\WordStart;
use Illuminate\Support\Facades\Cache;

/**
 * Словарь товарной группы, читаемый из витрины.
 *
 * Спрашивается справочник номенклатуры, а не таблица продаж: справочник
 * на три порядка меньше, а вопрос «есть ли в ассортименте такое слово»
 * относится именно к нему. Отсутствие продаж у найденного товара —
 * содержательный ответ, и обнаруживать его должен инструмент анализа,
 * а не разбор вопроса.
 */
final class ClickHouseAssortment implements KnowsTheAssortment
{
    /**
     * Основы приходят из вопроса пользователя, поэтому набор запросов
     * ограничен: иначе длинная фраза превращалась бы в скан справочника
     * с сотней выражений.
     */
    private const MAX_STEMS = 40;

    /**
     * Справочник меняется выгрузкой из 1С, то есть раз в сутки. Часа
     * достаточно, чтобы повторный вопрос не ходил в витрину заново
     * и при этом новая номенклатура не ждала перезапуска приложения.
     */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * Версия правила совпадения слова (WordStart). Счётчики лежат в кэше час; без версии в ключе
     * после смены правила они ещё час отвечали бы по старому — например, не видели бренд в другом алфавите.
     */
    private const MATCH_RULE = 'm2';

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
    ) {}

    /**
     * Справочник под областью доступа вошедшего пользователя.
     *
     * Названия товаров и категорий — тоже данные: подсказка «похожие категории» или число позиций с таким
     * словом, посчитанные по всему ассортименту, показывают ограниченному пользователю то, чего он видеть не должен
     * (NLP-001, QA-003). Поэтому справочник строится в области доступа: условие по категории ставит сам запрос, а
     * ключ кэша включает отпечаток области — результат одного пользователя другому не достаётся.
     *
     * Область берётся из действующей `CategoryScope::run` либо из вошедшего пользователя запроса: на стадии
     * планирования области ещё нет, а справочник уже читается. Без пользователя (консоль, очередь) ограничения нет.
     *
     * @template T
     *
     * @param  callable(): T  $load
     * @return T
     */
    private function remember(string $key, callable $load): mixed
    {
        $access = AccessScope::forCurrentRequest();

        // Отпечаток области — категории и магазины вместе (`AccessScope::hash`): справочник одного пользователя другому не достаётся.
        return Cache::remember(
            $key.':scope:'.$access->hash,
            self::CACHE_TTL_SECONDS,
            fn (): mixed => $access->isRestricted() ? AccessScope::run($access, $load) : CategoryScope::withoutScope($load),
        );
    }

    /**
     * @param  list<string>  $stems
     * @return array<string, int>
     */
    public function countInProductNames(array $stems): array
    {
        $stems = array_values(array_slice(array_unique($stems), 0, self::MAX_STEMS));

        if ($stems === []) {
            return [];
        }

        $key = 'analytics:assortment:stems:'.self::MATCH_RULE.':'.md5(implode('|', $stems));

        /** @var array<string, int> */
        return $this->remember($key, function () use ($stems): array {
            $selects = [];

            foreach ($stems as $i => $stem) {
                $selects[] = sprintf(
                    'countIf(match(lowerUTF8(name), %s)) AS s%d',
                    SqlEscaper::literal($this->wordStartPattern($stem)),
                    $i,
                );
            }

            $sql = sprintf(
                'SELECT %s FROM %s WHERE is_active = 1%s',
                implode(', ', $selects),
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                CategoryScope::andCondition('category'),
            );

            $row = $this->clickHouse->readQuery($sql)[0] ?? [];
            $counts = [];

            foreach ($stems as $i => $stem) {
                $counts[$stem] = (int) ($row['s'.$i] ?? 0);
            }

            return $counts;
        });
    }

    public function countNamesInCategories(array $categories, array $stems): int
    {
        $categories = array_values(array_filter(array_unique($categories), static fn (mixed $category): bool => is_string($category) && $category !== ''));
        $stems = array_values(array_slice(array_unique($stems), 0, self::MAX_STEMS));

        if ($categories === [] || $stems === []) {
            return 0;
        }

        $key = 'analytics:assortment:in-categories:'.self::MATCH_RULE.':'.md5(implode('|', $categories).'#'.implode('|', $stems));

        return $this->remember($key, function () use ($categories, $stems): int {
            $conditions = array_map(
                fn (string $stem): string => sprintf('match(lowerUTF8(name), %s)', SqlEscaper::literal($this->wordStartPattern($stem))),
                $stems,
            );

            $sql = sprintf(
                'SELECT count() AS n FROM %s WHERE is_active = 1 AND category IN (%s) AND %s%s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                implode(', ', array_map(SqlEscaper::literal(...), $categories)),
                implode(' AND ', $conditions),
                CategoryScope::andCondition('category'),
            );

            return (int) ($this->clickHouse->readQuery($sql)[0]['n'] ?? 0);
        });
    }

    /**
     * @param  list<string>  $stems
     */
    public function countNamesWithAllStems(array $stems): int
    {
        $stems = array_values(array_slice(array_unique($stems), 0, self::MAX_STEMS));

        if (count($stems) < 2) {
            return 0;
        }

        $key = 'analytics:assortment:all-stems:'.self::MATCH_RULE.':'.md5(implode('|', $stems));

        return $this->remember($key, function () use ($stems): int {
            $conditions = [];

            foreach ($stems as $stem) {
                $conditions[] = sprintf(
                    'match(lowerUTF8(name), %s)',
                    SqlEscaper::literal($this->wordStartPattern($stem)),
                );
            }

            $sql = sprintf(
                'SELECT count() AS n FROM %s WHERE is_active = 1 AND %s%s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                implode(' AND ', $conditions),
                CategoryScope::andCondition('category'),
            );

            return (int) ($this->clickHouse->readQuery($sql)[0]['n'] ?? 0);
        });
    }

    /**
     * @param  list<string>  $stems
     * @return list<string>
     */
    public function namesMatching(string $quoted, array $stems, ?string $suffix): array
    {
        $stems = array_values(array_slice(array_unique($stems), 0, self::MAX_STEMS));
        $key = 'analytics:assortment:names:'.self::MATCH_RULE.':'.md5($quoted.'|'.implode('|', $stems).'|'.$suffix);

        /** @var list<string> */
        return $this->remember($key, function () use ($quoted, $stems, $suffix): array {
            $conditions = [sprintf('positionCaseInsensitiveUTF8(name, %s) > 0', SqlEscaper::literal('«'.$quoted.'»'))];

            foreach ($stems as $stem) {
                $conditions[] = sprintf('match(lowerUTF8(name), %s)', SqlEscaper::literal($this->wordStartPattern($stem)));
            }

            if ($suffix !== null && $suffix !== '') {
                $conditions[] = sprintf('endsWith(lowerUTF8(name), %s)', SqlEscaper::literal(mb_strtolower($suffix)));
            }

            $sql = sprintf(
                'SELECT name FROM %s WHERE is_active = 1 AND %s%s ORDER BY name LIMIT 5',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                implode(' AND ', $conditions),
                CategoryScope::andCondition('category'),
            );

            return array_values(array_map(static fn (array $row): string => (string) $row['name'], $this->clickHouse->readQuery($sql)));
        });
    }

    /**
     * @param  list<string>  $suffixes
     * @return array<string, int>
     */
    public function countNamesEndingWith(array $suffixes): array
    {
        $suffixes = array_values(array_slice(array_unique($suffixes), 0, self::MAX_STEMS));

        if ($suffixes === []) {
            return [];
        }

        $key = 'analytics:assortment:endings:'.md5(implode('|', $suffixes));

        /** @var array<string, int> */
        return $this->remember($key, function () use ($suffixes): array {
            $selects = [];

            foreach ($suffixes as $i => $suffix) {
                // Та же форма условия, что и в компиляторе запросов
                // (QueryCompiler::filterCondition, оператор ends_with):
                // справочник обязан отвечать по тому же правилу, по которому
                // потом пойдёт отбор, иначе он подтвердит написание, которого
                // отбор не найдёт.
                $selects[] = sprintf(
                    'countIf(endsWith(lowerUTF8(name), lowerUTF8(%s))) AS s%d',
                    SqlEscaper::literal($suffix),
                    $i,
                );
            }

            $sql = sprintf(
                'SELECT %s FROM %s WHERE is_active = 1%s',
                implode(', ', $selects),
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                CategoryScope::andCondition('category'),
            );

            $row = $this->clickHouse->readQuery($sql)[0] ?? [];
            $counts = [];

            foreach ($suffixes as $i => $suffix) {
                $counts[$suffix] = (int) ($row['s'.$i] ?? 0);
            }

            return $counts;
        });
    }

    /**
     * Основа ищется с начала слова и почти до его конца.
     *
     * Граница слева: поиск по вхождению куда попало находит «дел» внутри
     * «изделия», и вопрос «как дела с продажами» молча сужался до
     * кондитерских изделий. Он же находит «сок» внутри «высокий»: на живой
     * номенклатуре это 378 совпадений против 294 настоящих.
     *
     * Граница справа появилась по живому прогону. Одной левой границы мало:
     * «Составь план на следующий квартал» находил слово «план» в начале
     * «Плантации», и весь квартальный план строился на кофе — 33 позиции
     * из 9348, три десятых процента оборота. Настоящее совпадение отличается
     * от такого длиной остатка: у слова вопроса и слова в справочнике
     * расходятся только окончания, а «план» и «Плантация» расходятся корнем.
     *
     * Два знака — это ровно окончание («напитк|и», «молочн|ые»); третий уже
     * позволяет «заморожен|ные» совпасть с деепричастием из вопроса
     * «на какую сумму заморожены деньги».
     *
     * В основе только буквы (её собирает SubjectResolver из слов вопроса),
     * но лишнее срезается и здесь: строка уходит в регулярное выражение,
     * и полагаться на дисциплину вызывающего в таком месте не стоит.
     */
    public function categoryOfNameStem(string $stem): ?string
    {
        $stem = trim($stem);

        if ($stem === '') {
            return null;
        }

        $key = 'analytics:assortment:category-of:'.self::MATCH_RULE.':'.md5(mb_strtolower($stem));

        /** @var string|null */
        return $this->remember($key, function () use ($stem): ?string {
            $sql = sprintf(
                'SELECT category, count() AS n FROM %s WHERE is_active = 1 '
                    .'AND match(lowerUTF8(name), %s)%s GROUP BY category ORDER BY n DESC LIMIT 2',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                SqlEscaper::literal($this->wordStartPattern($stem)),
                CategoryScope::andCondition('category'),
            );

            $rows = $this->clickHouse->readQuery($sql);

            if ($rows === []) {
                return null;
            }

            // Одна категория с большим отрывом — это она и есть. Две
            // сопоставимые означают, что основа принадлежит и марке,
            // и товару, и выбрать между ними нельзя.
            $first = (int) ($rows[0]['n'] ?? 0);
            $second = (int) ($rows[1]['n'] ?? 0);

            return $second * 2 > $first
                ? null
                : (string) $rows[0]['category'];
        });
    }

    private function wordStartPattern(string $stem): string
    {
        return WordStart::pattern($stem);
    }

    /**
     * Код артикула распознаётся формой: буквы, затем — через дефис, пробел
     * или без разделителя — число. Именно так устроены настоящие артикулы
     * («CHEM-00001»), и именно так их печатают в вопросе — без дефиса
     * и без ведущих нулей («CHEM001», «chem 1»).
     */
    private const SKU_CODE_PATTERN = '/^([A-Za-z]{2,8})[\s\-]?0*(\d{1,6})$/u';

    public function matchingSku(string $code): ?string
    {
        if (preg_match(self::SKU_CODE_PATTERN, trim($code), $m) !== 1) {
            return null;
        }

        $prefix = mb_strtoupper($m[1]);
        $number = (int) $m[2];

        if ($number === 0) {
            return null;
        }

        foreach ($this->skusWithPrefix($prefix) as $sku) {
            if (preg_match(self::SKU_CODE_PATTERN, $sku, $sm) === 1
                && mb_strtoupper($sm[1]) === $prefix
                && (int) $sm[2] === $number) {
                return $sku;
            }
        }

        return null;
    }

    /**
     * Артикулы, начинающиеся на данный буквенный код.
     *
     * Отбор идёт по префиксу, а не по точному числу: числа сравниваются
     * в PHP без учёта ведущих нулей, а такое сравнение SQL не выразить
     * одним условием LIKE. Префиксов в витрине около двадцати, и выборка
     * по одному из них — это сотни строк, не вся номенклатура.
     *
     * @return list<string>
     */
    private function skusWithPrefix(string $prefix): array
    {
        $key = 'analytics:assortment:sku-prefix:'.$prefix;

        /** @var list<string> */
        return $this->remember($key, function () use ($prefix): array {
            $sql = sprintf(
                'SELECT DISTINCT sku AS value FROM %s WHERE is_active = 1 AND upper(sku) LIKE %s%s',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                SqlEscaper::literal($prefix.'%'),
                CategoryScope::andCondition('category'),
            );

            $skus = [];

            foreach ($this->clickHouse->readQuery($sql) as $row) {
                $value = (string) ($row['value'] ?? '');

                if ($value !== '') {
                    $skus[] = $value;
                }
            }

            return $skus;
        });
    }

    /**
     * Склады из остатков и из продаж: у распределительного центра остатки
     * есть, а продаж нет, и перечень только по продажам его не знал бы.
     *
     * @return list<string>
     */
    public function warehouses(): array
    {
        // Названия чужих магазинов — тоже данные: перечень по области пользователя, и ключ кэша несёт её отпечаток.
        $allowed = AccessScope::forCurrentRequest()->stores;

        /** @var list<string> */
        return Cache::remember(
            'analytics:assortment:warehouses:stores:'.StoreScope::fingerprint($allowed),
            self::CACHE_TTL_SECONDS,
            fn (): array => CategoryScope::withoutScope(function () use ($allowed): array {
                $sql = sprintf(
                    'SELECT DISTINCT warehouse AS value FROM ('
                        .'SELECT warehouse FROM %s UNION ALL SELECT warehouse FROM %s'
                        .') WHERE warehouse != %s ORDER BY value',
                    $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
                    $this->schema->qualifiedName(AnalyticsSchema::TABLE_STOCK),
                    SqlEscaper::literal(''),
                );

                $warehouses = [];

                foreach ($this->clickHouse->readQuery($sql) as $row) {
                    $value = (string) ($row['value'] ?? '');

                    if ($value !== '' && ($allowed === null || in_array($value, $allowed, true))) {
                        $warehouses[] = $value;
                    }
                }

                return $warehouses;
            }),
        );
    }

    /**
     * @return list<string>
     */
    public function categories(): array
    {
        /** @var list<string> */
        return $this->remember(
            'analytics:assortment:categories',
            function (): array {
                $sql = sprintf(
                    'SELECT DISTINCT category AS value FROM %s WHERE category != %s%s ORDER BY value',
                    $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
                    SqlEscaper::literal(''),
                    AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
                );

                $categories = [];

                foreach ($this->clickHouse->readQuery($sql) as $row) {
                    $value = (string) ($row['value'] ?? '');

                    if ($value !== '') {
                        $categories[] = $value;
                    }
                }

                return $categories;
            },
        );
    }
}
