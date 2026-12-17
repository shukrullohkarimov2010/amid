<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\SqlEscaper;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Support\WordStart;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Что из найденного по слову — сам спрошенный товар.
 *
 * Живой случай 2026-12-08: «сколько продали айфонов» отвечалось выручкой зарядников «для айфона», «телевизоров» —
 * пультами, «ананасов» — вместе с соками и йогуртами со вкусом ананаса. Цифры настоящие, а товар другой.
 *
 * Если слово начинает каждое найденное название или категорию, это сам товар, и проверка молчит. Иначе слово может быть
 * маркой («Чипсы Лейс»), вкусом или назначением, и по строке это не различить. Модели показываются категории с примерами
 * названий, и она называет те, где лежит спрошенное: ни одной — ответ «такого товара нет», часть — считаются только они.
 * Из остального называется только то, что связано с товаром: его вкус или начинка и вещи для него. Простое совпадение
 * слова («Мармелад … телевизор») не упоминается вовсе. Номера проверяет код; любой сбой оставляет расчёт прежним.
 */
final class AbsentProductCheck
{
    /** Больше стольких категорий модели не показать, и проверка не вмешивается. «Ананас» встречается в 62. */
    private const CATEGORIES_FOR_VERDICT = 120;

    /** Сколько названий показывается пользователю. */
    private const NAMES_SHOWN = 5;

    /** Сколько категорий с упоминанием слова перечисляется пользователю. */
    private const MENTIONS_SHOWN = 6;

    private const SIZE = '/^\d+(?:[.,]\d+)?\s*(?:мл|ml|л|l|кг|kg|гр|gr|г|g)$/u';

    /** Предлоги, после которых в названии категории стоит не сам товар: «Корм для кошек». */
    private const PURPOSE = ['для', 'в', 'к', 'от', 'под'];

    /** Отбор по этим колонкам уже говорит, о чём расчёт: искать в вопросе потерянный товар незачем. */
    private const SUBJECT_COLUMNS = ['product_name', 'name', 'category', 'sku', 'supplier', 'packaging'];

    public function __construct(
        private readonly ClickHouseService $clickHouse,
        private readonly AnalyticsSchema $schema,
        private readonly LLMDriver $llm,
        private readonly SubjectResolver $subjects,
    ) {}

    /**
     * @param  list<QueryPlan>  $plans
     * @return array{answer: string|null, plans: list<QueryPlan>, note: string|null} answer — готовый ответ «такого товара нет»;
     *                                                                               plans — планы, при необходимости суженные до категорий самого товара;
     *                                                                               note — где слово есть ещё и что в расчёт не вошло
     */
    public function review(string $question, array $plans): array
    {
        $unchanged = ['answer' => null, 'plans' => $plans, 'note' => null];

        if (! config('chat.absent_product_check', true)) {
            return $unchanged;
        }

        try {
            ['answer' => $dropped, 'plans' => $plans] = $this->droppedGoods($question, $plans);

            if ($dropped !== null) {
                return [...$unchanged, 'answer' => $dropped];
            }

            $narrowed = $notes = [];

            foreach ($this->productWordSets($plans) as $key => $words) {
                $answer = $this->droppedBrand($question, $words);

                if ($answer !== null) {
                    return [...$unchanged, 'answer' => $answer];
                }

                $split = $this->splitByCategory($question, $words);

                if ($split === null) {
                    continue;
                }

                if ($split['holding'] === []) {
                    return [...$unchanged, 'answer' => $this->notFoundAnswer($question, $words, $split['flavour'], $split['accessory'])];
                }

                $narrowed[$key] = array_column($split['holding'], 'category');
                $asked = $this->asAsked($question, $words);

                if ($split['flavour'] !== []) {
                    $notes[] = sprintf(
                        "*Есть ещё товары со вкусом или начинкой «%s» — это не сам товар, в расчёт они не вошли:*\n%s",
                        $asked,
                        $this->mentions($words, $split['flavour']),
                    );
                }

                if ($split['accessory'] !== []) {
                    $notes[] = sprintf(
                        "*Есть ещё вещи для этого товара («%s») — в расчёт они не вошли:*\n%s",
                        $asked,
                        $this->mentions($words, $split['accessory']),
                    );
                }
            }

            foreach ($this->categoriesOf($plans) as $category) {
                $answer = $this->categoryForSomethingElse($question, $category);

                if ($answer !== null) {
                    return [...$unchanged, 'answer' => $answer];
                }
            }

            return ['answer' => null, 'plans' => $this->narrowed($plans, $narrowed), 'note' => $notes === [] ? null : implode("\n\n", $notes)];
        } catch (Throwable $e) {
            Log::warning('Проверка наличия товара не выполнена', ['error' => mb_substr($e->getMessage(), 0, 160)]);

            return $unchanged;
        }
    }

    /**
     * Ответ о товаре, которого разбор не нашёл в справочнике: та же фраза и только то, что связано с ним по делу.
     */
    public function notFoundFor(string $question, string $word): string
    {
        $words = [$this->looseStem(mb_strtolower($word))];
        $split = $this->splitByCategory($question, $words);

        return $split === null || $split['holding'] !== []
            ? $this->noSuchGoods($word)
            : $this->notFoundAnswer($question, $words, $split['flavour'], $split['accessory']);
    }

    /**
     * Товар, которого разбор не взял в отбор, и расчёт идёт по всему ассортименту: «продажи ноутбуков».
     *
     * Слово, которого нет в названиях или которое есть лишь в одном-двух, отбором не становится, и вопрос отвечался
     * итогом по всей сети под названием этого товара. Таких слов много и в обычной речи («составила», «упали»), поэтому
     * товар среди них узнаёт модель. Нет ни одного названия — ответ «такого товара нет»; есть одно-два — отбор по
     * ним добавляется, а сам ли это товар, решает обычная проверка по категориям.
     *
     * @param  list<QueryPlan>  $plans
     * @return array{answer: string|null, plans: list<QueryPlan>}
     */
    private function droppedGoods(string $question, array $plans): array
    {
        $unchanged = ['answer' => null, 'plans' => $plans];
        $stores = [];

        foreach ($plans as $plan) {
            if (! in_array($plan->tool, ['run_pivot_query', 'analyze_trend'], true)
                || array_intersect_key($plan->arguments, array_flip(self::SUBJECT_COLUMNS)) !== []) {
                return $unchanged;
            }

            foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                if (in_array($filter['column'] ?? null, self::SUBJECT_COLUMNS, true)) {
                    return $unchanged;
                }

                foreach ((array) ($filter['value'] ?? []) as $value) {
                    $stores[] = mb_strtolower((string) $value);
                }
            }
        }

        // Слова названного магазина товаром не считаются.
        $words = array_values(array_filter(
            // «Категории», «чеков», «магазинов» — слова самого вопроса, а не товар.
            $this->subjects->questionWords(mb_strtolower($question), QueryPlanner::structuralWords()),
            fn (string $word): bool => mb_strlen($word) >= 4 && ! str_contains(implode(' ', $stores), $this->looseStem($word)),
        ));

        if ($plans === [] || $words === []) {
            return $unchanged;
        }

        $counted = [];

        foreach ($words as $index => $word) {
            $counted[] = sprintf(
                'countIf(match(lowerUTF8(name), %s)) AS named_%d, countIf(positionCaseInsensitiveUTF8(category, %s) > 0) AS grouped_%d',
                SqlEscaper::literal(WordStart::pattern($this->looseStem($word))),
                $index,
                SqlEscaper::literal($this->looseStem($word)),
                $index,
            );
        }

        // Без ограничения по категориям пользователя: проверяется только, есть ли такое слово вообще.
        $found = $this->clickHouse->readQuery(sprintf(
            'SELECT %s FROM %s',
            implode(', ', $counted),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
        ));

        $rare = [];

        foreach ($words as $index => $word) {
            $named = $found[0]['named_'.$index] ?? null;

            if ($named !== null && (int) $named < SubjectResolver::MIN_PRODUCT_MATCHES && (int) ($found[0]['grouped_'.$index] ?? 0) === 0) {
                $rare[$word] = (int) $named;
            }
        }

        $goods = $rare === [] ? [] : $this->goodsAmong($question, array_keys($rare));

        if ($goods === []) {
            return $unchanged;
        }

        $absent = array_values(array_filter($goods, static fn (string $word): bool => $rare[$word] === 0));

        if (count($absent) === count($goods)) {
            return [
                'answer' => $this->noSuchGoods(implode('», «', array_unique(array_map(fn (string $word): string => $this->asAsked($question, [$word]), $absent)))),
                'plans' => $plans,
            ];
        }

        $stem = $this->looseStem(array_values(array_diff($goods, $absent))[0]);

        return ['answer' => null, 'plans' => array_map(static fn (QueryPlan $plan): QueryPlan => new QueryPlan(
            $plan->tool,
            [...$plan->arguments, 'filters' => [
                ...(array) ($plan->arguments['filters'] ?? []),
                ['column' => 'product_name', 'operator' => 'word_starts', 'value' => $stem],
            ]],
            $plan->stage,
            $plan->rationale,
            $plan->focus,
            $plan->focusRow,
            $plan->focusRows,
            $plan->periodIsDeliberate,
        ), $plans)];
    }

    /**
     * @param  list<string>  $words  слова вопроса, которых почти нет в названиях
     * @return list<string> те из них, что модель назвала товаром
     */
    private function goodsAmong(string $question, array $words): array
    {
        $key = 'unknown_goods:'.md5(mb_strtolower($question).'|'.implode('|', $words));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $system = 'Сотрудник сети магазинов спрашивает о данных своих магазинов. Ниже слова из вопроса, которых почти нет в названиях товаров. '
            .'Назови те из них, что обозначают товар, группу товаров или марку, о которых спрашивают. '
            .'НЕ называй: глаголы и обороты речи, оценки, показатели, периоды, магазины, города, поставщиков, людей, валюту. '
            .'Ответ — только JSON без пояснений: {"goods": ["слово"]}; если таких нет — {"goods": []}.';
        $response = $this->llm->chat(
            [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => 'Вопрос: «'.$question."»\nСлова: ".implode(', ', $words)]],
            [],
            ['max_tokens' => 800, 'temperature' => 0],
        );

        if (preg_match('/\{.*\}/su', (string) $response->content, $json) !== 1) {
            return [];
        }

        $named = json_decode($json[0], true)['goods'] ?? null;

        if (! is_array($named)) {
            return [];
        }

        $goods = array_values(array_intersect($words, array_map(
            static fn (mixed $word): string => is_string($word) ? mb_strtolower(trim($word)) : '',
            $named,
        )));

        Cache::put($key, $goods, now()->addDay());

        return $goods;
    }

    /**
     * Начало слова без окончания, не короче четырёх букв: ищется им, чтобы падеж не делал товар «отсутствующим».
     */
    private function looseStem(string $word): string
    {
        return mb_substr($word, 0, max(4, mb_strlen($word) - 3));
    }

    /**
     * Категории с этим словом: где лежит сам товар, где это его вкус и где вещи для него. Прочие — совпадение слова.
     *
     * @param  list<string>  $words
     * @return array{holding: list<array<string, mixed>>, flavour: list<array<string, mixed>>, accessory: list<array<string, mixed>>}|null
     *                                                                                                                                     null — делить нечего
     */
    private function splitByCategory(string $question, array $words): ?array
    {
        $rows = array_values($this->clickHouse->readQuery(sprintf(
            "SELECT category, count() AS matched, countIf(%s) AS direct, arrayStringConcat(groupArray(3)(name), ' | ') AS samples "
            .'FROM %s WHERE %s%s GROUP BY category ORDER BY matched DESC, category LIMIT %d',
            $this->headCondition($words),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            $this->wordsCondition($words),
            AccessScope::andCondition(AnalyticsSchema::TABLE_NOMENCLATURE),
            self::CATEGORIES_FOR_VERDICT + 1,
        )));

        $matched = $direct = 0;

        foreach ($rows as $row) {
            if (! isset($row['category'], $row['matched'], $row['direct'], $row['samples'])) {
                return null;
            }

            $matched += (int) $row['matched'];
            $direct += (int) $row['direct'];
        }

        // Ничего не найдено — обычный путь сам скажет об этом; слово в начале каждого названия — это и есть товар.
        if ($matched === 0 || $matched === $direct || count($rows) > self::CATEGORIES_FOR_VERDICT) {
            return null;
        }

        $chosen = $this->chosenRows($this->asAsked($question, $words), $rows);

        if ($chosen === null || count($chosen['holding']) === count($rows)) {
            return null;
        }

        return array_map(static fn (array $numbers): array => array_values(array_filter(
            $rows,
            static fn (int $index): bool => in_array($index + 1, $numbers, true),
            ARRAY_FILTER_USE_KEY,
        )), $chosen);
    }

    /**
     * Где слово встречается, не будучи самим товаром: категория и самые продаваемые названия в ней.
     *
     * @param  list<string>  $words
     * @param  list<array<string, mixed>>  $rows  категории упоминания из справочника
     */
    private function mentions(array $words, array $rows): string
    {
        $categories = array_map(static fn (array $row): string => SqlEscaper::literal((string) $row['category']), $rows);

        $sold = $this->clickHouse->readQuery(sprintf(
            "SELECT category, arrayStringConcat(arraySlice(groupArray(name), 1, 2), '; ') AS samples, sum(total) AS revenue FROM ("
            .'SELECT category, product_name AS name, sum(revenue) AS total FROM %s WHERE %s AND category IN (%s)%s '
            .'GROUP BY category, product_name ORDER BY total DESC, product_name) GROUP BY category ORDER BY revenue DESC, category',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            str_replace('lowerUTF8(name)', 'lowerUTF8(product_name)', $this->wordsCondition($words)),
            implode(', ', $categories),
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
        ));

        $listed = [];

        // Сначала то, что продаётся; категории без продаж — следом, примерами из справочника.
        foreach ([...$sold, ...$rows] as $row) {
            $category = (string) ($row['category'] ?? '');

            $listed[$category] ??= sprintf(
                '• %s — %s',
                $category === '' ? 'Без категории' : $category,
                str_replace(' | ', '; ', (string) ($row['samples'] ?? '')),
            );
        }

        $rest = count($listed) - self::MENTIONS_SHOWN;

        return implode("\n", array_slice($listed, 0, self::MENTIONS_SHOWN))
            .($rest > 0 ? "\n• и ещё категорий: ".$rest : '');
    }

    /**
     * «Такого товара нет» и, только если есть что назвать по делу, вкус или вещи для этого товара.
     *
     * @param  list<string>  $words
     * @param  list<array<string, mixed>>  $flavour  категории, где это вкус или начинка
     * @param  list<array<string, mixed>>  $accessory  категории вещей для этого товара
     */
    private function notFoundAnswer(string $question, array $words, array $flavour, array $accessory): string
    {
        $answer = $this->noSuchGoods($this->asAsked($question, $words));
        $related = $accessory !== [] ? $accessory : $flavour;

        if ($related === []) {
            return $answer;
        }

        if ($flavour !== []) {
            $answer .= "\n\nНо есть такой вкус или начинка:\n".$this->mentions($words, $flavour);
        }

        $names = $this->bestSellers($words, array_map(static fn (array $row): string => (string) $row['category'], $related));

        return $answer."\n\nИх цифры вместо спрошенного не показываю."
            .($names === [] ? '' : sprintf(' Если нужны именно они, напишите название, например «%s».', $names[0]));
    }

    private function noSuchGoods(string $asked): string
    {
        return sprintf('Такого товара нет: по запросу «%s» самого товара в данных не найдено.', $asked);
    }

    /**
     * @param  list<QueryPlan>  $plans
     * @param  array<string, list<string>>  $narrowed  категории по набору слов отбора
     * @return list<QueryPlan>
     */
    private function narrowed(array $plans, array $narrowed): array
    {
        if ($narrowed === []) {
            return $plans;
        }

        return array_map(function (QueryPlan $plan) use ($narrowed): QueryPlan {
            $filters = (array) ($plan->arguments['filters'] ?? []);

            if (in_array('category', array_column($filters, 'column'), true)) {
                return $plan;
            }

            foreach ($this->productWordSets([$plan]) as $key => $words) {
                if (! isset($narrowed[$key])) {
                    continue;
                }

                $filters = $this->withDerivedForms($filters, $words, $narrowed[$key]);
                $filters[] = ['column' => 'category', 'operator' => 'in', 'value' => $narrowed[$key]];

                return new QueryPlan(
                    $plan->tool,
                    [...$plan->arguments, 'filters' => $filters],
                    $plan->stage,
                    $plan->rationale,
                    $plan->focus,
                    $plan->focusRow,
                    $plan->focusRows,
                    $plan->periodIsDeliberate,
                );
            }

            return $plan;
        }, $plans);
    }

    /**
     * «Крабы» — это и «Крабовые палочки»: внутри категорий самого товара производные слова тоже он.
     *
     * Отбор по началу слова допускает лишь две буквы после основы (чтобы «молок» не находил «Молочный»), и из крабовых
     * палочек в сумму попадала только марка «Крабия» — 8 111 из 23 600. Расширяется отбор только тогда, когда каждая
     * выбранная категория сама названа этим словом: тогда и производное в названии — тот же товар.
     *
     * @param  list<array<string, mixed>>  $filters
     * @param  list<string>  $words
     * @param  list<string>  $categories
     * @return list<array<string, mixed>>
     */
    private function withDerivedForms(array $filters, array $words, array $categories): array
    {
        if (count($words) !== 1 || mb_strlen($words[0]) < 4 || preg_match(self::SIZE, $words[0]) === 1) {
            return $filters;
        }

        $word = str_replace('ё', 'е', $words[0]);

        foreach ($categories as $category) {
            if (preg_match('/(?<![\p{L}])'.preg_quote($word, '/').'/u', str_replace('ё', 'е', mb_strtolower($category))) !== 1) {
                return $filters;
            }
        }

        $found = $this->clickHouse->readQuery(sprintf(
            'SELECT countIf(%s) AS strict, countIf(positionCaseInsensitiveUTF8(name, %s) > 0) AS wide FROM %s WHERE category IN (%s)%s',
            $this->wordsCondition($words),
            SqlEscaper::literal($words[0]),
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
            implode(', ', array_map(static fn (string $category): string => SqlEscaper::literal($category), $categories)),
            AccessScope::andCondition(AnalyticsSchema::TABLE_NOMENCLATURE),
        ));

        if ((int) ($found[0]['wide'] ?? 0) <= (int) ($found[0]['strict'] ?? 0)) {
            return $filters;
        }

        return array_map(static function (array $filter) use ($words): array {
            $byName = in_array($filter['column'] ?? null, ['product_name', 'name'], true)
                && in_array($filter['operator'] ?? null, ['word_starts', 'words_start'], true)
                && array_map(static fn (mixed $value): string => mb_strtolower(trim((string) $value)), (array) ($filter['value'] ?? [])) === $words;

            return $byName ? ['column' => $filter['column'], 'operator' => 'contains', 'value' => $words[0]] : $filter;
        }, $filters);
    }

    /**
     * Марка, названная рядом с товаром и не попавшая в отбор: «пицца пепперони Додо».
     *
     * @param  list<string>  $words
     */
    private function droppedBrand(string $question, array $words): ?string
    {
        preg_match_all('/\p{L}+(?:-\p{L}+)*/u', $question, $matches);
        $tokens = $matches[0];

        $inFilter = array_keys(array_filter($tokens, fn (string $token): bool => $this->matchesAny($token, $words)));

        if ($inFilter === []) {
            return null;
        }

        $significant = $this->subjects->questionWords(mb_strtolower($question));

        foreach ([min($inFilter) - 1, max($inFilter) + 1] as $edge) {
            $token = $tokens[$edge] ?? null;

            // Марку отличает заглавная буква не в начале вопроса.
            if ($token === null || $edge === 0 || mb_strlen($token) < 4
                || preg_match('/^\p{Lu}\p{Ll}/u', $token) !== 1
                || preg_match('/^(?:амид|магазин|сом)/iu', $token) === 1
                || $this->matchesAny($token, $words)
                || ! in_array(mb_strtolower($token), $significant, true)) {
                continue;
            }

            $brand = mb_strtolower($token);
            $stem = mb_strlen($brand) > 4 ? mb_substr($brand, 0, -1) : $brand;
            $found = $this->clickHouse->readQuery(sprintf(
                'SELECT count() AS matched, countIf(positionCaseInsensitiveUTF8(name, %s) > 0) AS branded FROM %s WHERE %s%s',
                SqlEscaper::literal($stem),
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                $this->wordsCondition($words),
                AccessScope::andCondition(AnalyticsSchema::TABLE_NOMENCLATURE),
            ));

            if (! isset($found[0]['matched'], $found[0]['branded']) || (int) $found[0]['matched'] === 0 || (int) $found[0]['branded'] > 0) {
                continue;
            }

            $split = $this->splitByCategory($question, $words);
            $names = match (true) {
                $split === null => $this->bestSellers($words),
                $split['holding'] === [] => [],
                default => $this->bestSellers($words, array_map(static fn (array $row): string => (string) $row['category'], $split['holding'])),
            };

            return $this->noSuchGoods($this->asAsked($question, $words).' '.$token)
                .($names === [] ? '' : sprintf("\n\nБез «%s» есть другое. Если нужно оно, напишите название, например «%s».", $token, $names[0]));
        }

        return null;
    }

    /**
     * Категория, где спрошенное слово — назначение: «кошки» → «Корм для кошек».
     */
    private function categoryForSomethingElse(string $question, string $category): ?string
    {
        preg_match_all('/\p{L}+/u', mb_strtolower($category), $matches);
        $parts = $matches[0];
        preg_match_all('/\p{L}+/u', mb_strtolower($question), $matches);
        $asked = $matches[0];

        $purpose = null;

        foreach ($parts as $index => $part) {
            if (in_array($part, self::PURPOSE, true)) {
                $purpose = $index;

                break;
            }
        }

        if ($purpose === null || $purpose === 0) {
            return null;
        }

        // Назван сам предмет категории («корм», «корзины») — спрашивают именно о нём.
        foreach (array_slice($parts, 0, $purpose) as $head) {
            foreach ($asked as $token) {
                if ($this->related($head, $token)) {
                    return null;
                }
            }
        }

        foreach (array_slice($parts, $purpose + 1) as $part) {
            if (mb_strlen($part) < 4) {
                continue;
            }

            foreach ($asked as $position => $token) {
                // «товары для кошек» — назначение назвал сам пользователь.
                if (! $this->related($part, $token) || in_array($asked[$position - 1] ?? '', ['для', 'от', 'под'], true)) {
                    continue;
                }

                return $this->noSuchGoods($token)
                    ."\n\nИх цифры вместо спрошенного не показываю. Если нужны именно они, напишите, например «продажи {$category}».";
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows  категории с примерами названий
     * @return array{holding: list<int>, flavour: list<int>, accessory: list<int>}|null номера категорий; null — вердикт не вынесен
     */
    private function chosenRows(string $asked, array $rows): ?array
    {
        $lines = [];

        foreach ($rows as $index => $row) {
            $lines[] = ($index + 1).'. '.$row['category'].': '.$row['samples'];
        }

        $key = 'product_kinds:'.md5($asked.'|'.implode('|', $lines));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $system = 'Сотрудник сети магазинов спрашивает про товар. Ниже категории и примеры названий, в которых встретилось это слово. '
            .'Разложи номера категорий по трём спискам. '
            .'"categories" — где лежит САМ спрошенный товар: он, его разновидности, тот же продукт замороженный, сушёный или '
            .'консервированный, либо товары спрошенной марки. '
            .'"flavor" — где спрошенное служит вкусом, ароматом или начинкой напитка, десерта, снека или косметики. '
            .'"accessory" — где вещи ДЛЯ спрошенного: аксессуар, запчасть, зарядник, пульт, корм, средство для ухода за ним. '
            .'Всё остальное не включай никуда: игрушка или украшение в его виде (если спрашивали не игрушку), рисунок, форма или '
            .'название упаковки, часть имени марки, случайное совпадение слова. '
            .'Ответ — только JSON без пояснений: {"categories": [номера], "flavor": [номера], "accessory": [номера]}.';
        $user = 'Спрашивают: «'.$asked."»\nКатегории:\n".implode("\n", $lines);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->llm->chat(
                [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                [],
                ['max_tokens' => 1500, 'temperature' => 0],
            );

            if (preg_match('/\{[^{}]*\}/u', (string) $response->content, $json) !== 1) {
                continue;
            }

            $verdict = json_decode($json[0], true);

            if (! is_array($verdict) || ! is_array($verdict['categories'] ?? null)) {
                continue;
            }

            $existing = static fn (mixed $numbers): array => array_values(array_unique(array_filter(
                array_map('intval', is_array($numbers) ? $numbers : []),
                static fn (int $number): bool => $number >= 1 && $number <= count($rows),
            )));

            $holding = $existing($verdict['categories']);

            // Названы только несуществующие номера — это не «товара нет», а негодный ответ.
            if ($holding === [] && $verdict['categories'] !== []) {
                continue;
            }

            $chosen = [
                'holding' => $holding,
                'flavour' => array_values(array_diff($existing($verdict['flavor'] ?? []), $holding)),
                'accessory' => array_values(array_diff($existing($verdict['accessory'] ?? []), $holding)),
            ];

            Cache::put($key, $chosen, now()->addDay());
            Log::info('product_categories_check', ['categories' => count($rows), 'chosen' => count($holding)]);

            return $chosen;
        }

        return null;
    }

    /**
     * Названия с этим словом, начиная с самых продаваемых.
     *
     * @param  list<string>  $words
     * @param  list<string>  $categories  пусто — по всем категориям
     * @return list<string>
     */
    private function bestSellers(array $words, array $categories = []): array
    {
        $within = $categories === [] ? '' : ' AND category IN ('.implode(', ', array_map(
            static fn (string $category): string => SqlEscaper::literal($category),
            $categories,
        )).')';
        $rows = $this->clickHouse->readQuery(sprintf(
            'SELECT product_name AS name FROM %s WHERE %s%s%s GROUP BY product_name ORDER BY sum(revenue) DESC, product_name LIMIT %d',
            $this->schema->qualifiedName(AnalyticsSchema::TABLE_SALES),
            str_replace('lowerUTF8(name)', 'lowerUTF8(product_name)', $this->wordsCondition($words)),
            $within,
            AccessScope::andCondition(AnalyticsSchema::TABLE_SALES),
            self::NAMES_SHOWN,
        ));

        if ($rows === []) {
            $rows = $this->clickHouse->readQuery(sprintf(
                'SELECT name FROM %s WHERE %s%s%s GROUP BY name ORDER BY name LIMIT %d',
                $this->schema->qualifiedName(AnalyticsSchema::TABLE_NOMENCLATURE),
                $this->wordsCondition($words),
                $within,
                AccessScope::andCondition(AnalyticsSchema::TABLE_NOMENCLATURE),
                self::NAMES_SHOWN,
            ));
        }

        return array_values(array_filter(array_map(static fn (array $row): string => (string) ($row['name'] ?? ''), $rows)));
    }

    /**
     * @param  list<string>  $words
     */
    private function wordsCondition(array $words): string
    {
        return implode(' AND ', array_map(
            static fn (string $word): string => 'match(lowerUTF8(name), '.SqlEscaper::literal(WordStart::pattern($word)).')',
            $words,
        ));
    }

    /**
     * Слово стоит в начале названия или категории.
     *
     * @param  list<string>  $words
     */
    private function headCondition(array $words): string
    {
        $conditions = [];

        foreach ($words as $word) {
            if (preg_match(self::SIZE, $word) === 1) {
                continue;
            }

            $head = SqlEscaper::literal(str_replace('(^|[^0-9a-zа-яё])', '^[^0-9a-zа-яё]*', WordStart::pattern($word)));
            $conditions[] = 'match(lowerUTF8(name), '.$head.') OR match(lowerUTF8(category), '.$head.')';
        }

        return implode(' OR ', $conditions);
    }

    /**
     * Слова вопроса, из которых собран отбор, — так, как их написал пользователь.
     *
     * @param  list<string>  $words
     */
    private function asAsked(string $question, array $words): string
    {
        preg_match_all('/\p{L}+(?:-\p{L}+)*/u', $question, $matches);
        $asked = array_values(array_filter($matches[0], fn (string $token): bool => $this->matchesAny($token, $words)));

        return implode(' ', $asked === [] ? $words : $asked);
    }

    /**
     * @param  list<string>  $words
     */
    private function matchesAny(string $token, array $words): bool
    {
        $token = str_replace('ё', 'е', mb_strtolower($token));

        foreach ($words as $word) {
            $word = str_replace('ё', 'е', mb_strtolower($word));

            if (mb_strlen($word) >= 3 && (str_starts_with($token, $word) || (mb_strlen($token) >= 4 && str_starts_with($word, $token)))) {
                return true;
            }
        }

        return false;
    }

    private function related(string $a, string $b): bool
    {
        $a = str_replace('ё', 'е', $a);
        $b = str_replace('ё', 'е', $b);
        $limit = min(mb_strlen($a), mb_strlen($b));
        $common = 0;

        while ($common < $limit && mb_substr($a, $common, 1) === mb_substr($b, $common, 1)) {
            $common++;
        }

        // «кошек» и «кошка»: беглая гласная оставляет общими только три буквы.
        return $common >= 3 && $common >= $limit - 2;
    }

    /**
     * Наборы слов отбора по названию товара, по одному на каждый различный отбор.
     *
     * @param  list<QueryPlan>  $plans
     * @return array<string, list<string>>
     */
    private function productWordSets(array $plans): array
    {
        $sets = [];

        foreach ($plans as $plan) {
            foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                if (! in_array($filter['column'] ?? null, ['product_name', 'name'], true)
                    || ! in_array($filter['operator'] ?? null, ['word_starts', 'words_start'], true)) {
                    continue;
                }

                $words = array_values(array_filter(
                    array_map(static fn (mixed $value): string => mb_strtolower(trim((string) $value)), (array) ($filter['value'] ?? [])),
                    static fn (string $word): bool => $word !== '',
                ));

                if (array_filter($words, static fn (string $word): bool => preg_match('/\p{L}{3,}/u', $word) === 1 && preg_match(self::SIZE, $word) !== 1) !== []) {
                    $sets[implode(' ', $words)] = $words;
                }
            }
        }

        return $sets;
    }

    /**
     * @param  list<QueryPlan>  $plans
     * @return list<string>
     */
    private function categoriesOf(array $plans): array
    {
        $categories = [];

        foreach ($plans as $plan) {
            if (is_string($plan->arguments['category'] ?? null)) {
                $categories[] = $plan->arguments['category'];
            }

            foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                if (($filter['column'] ?? null) === 'category' && ($filter['operator'] ?? null) === 'eq' && is_string($filter['value'] ?? null)) {
                    $categories[] = $filter['value'];
                }
            }
        }

        return array_values(array_unique($categories));
    }
}
