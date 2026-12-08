<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\KnowsTheAssortment;

/**
 * Уточняющий вопрос с вариантами ответа — вместо заглушки «я не понял, переформулируйте».
 *
 * Варианты составляет код, а не модель, по той же причине, что и подсказки под ответом
 * (FollowUpSuggester): маршрут вопроса к инструменту детерминирован, и вариант, до которого
 * маршрут не доходит, оказался бы кнопкой, ведущей в новое «не понял». Поэтому КАЖДЫЙ
 * вариант прогоняется через планировщик и выбрасывается, если плана нет или названа
 * несуществующая сущность.
 *
 * Названия магазинов берутся из справочника витрины, показатели и разрезы — из словаря
 * планировщика. Ничего не сочиняется: вариант — это вопрос, который система заведомо
 * умеет отвечать, собранный из слов, которые человек уже сказал.
 *
 * Кнопка отправляет вариант дословно, поэтому он написан законченным вопросом,
 * а не обрывком.
 */
final class ClarificationBuilder
{
    /** Сколько вариантов показывать. */
    private const LIMIT = 4;

    /**
     * Показатель → как назвать его в новом вопросе.
     *
     * @var array<string, string>
     */
    private const MEASURE_WORDS = [
        'revenue' => 'Выручка',
        'margin' => 'Маржа',
        'average_check' => 'Средний чек',
        'quantity' => 'Количество продаж',
        'orders_count' => 'Количество чеков',
    ];

    /**
     * Разрез → оборот «по …» для нового вопроса.
     *
     * @var array<string, string>
     */
    private const DIMENSION_PHRASES = [
        'warehouse' => 'по магазинам',
        'category' => 'по категориям',
        'product_name' => 'по товарам',
        'month' => 'по месяцам',
    ];

    /**
     * С чего можно начать, когда в вопросе не узнано ничего. Каждый вопрос всё равно
     * проходит планировщик: список не обещание, а кандидаты.
     *
     * @var list<string>
     */
    private const STARTERS = [
        'Выручка за прошлый месяц',
        'Топ 10 товаров по выручке за прошлый месяц',
        'Чего не хватает на складах',
        'Какие категории выросли за последний месяц',
        'Выручка по магазинам за прошлый месяц',
    ];

    /**
     * Показатель в родительном падеже — для «динамика …».
     *
     * @var array<string, string>
     */
    private const MEASURE_GENITIVE = [
        'revenue' => 'выручки',
        'margin' => 'маржи',
        'average_check' => 'среднего чека',
        'quantity' => 'количества продаж',
        'orders_count' => 'количества чеков',
    ];

    /** Период по умолчанию в вариантах, если человек его не назвал. */
    private const DEFAULT_PERIOD = 'за прошлый месяц';

    public function __construct(
        private readonly QueryPlanner $planner,
        private readonly KnowsTheAssortment $assortment,
    ) {}

    /**
     * Вопрос не понят: предложить то, что можно спросить, исходя из узнанных слов.
     *
     * @return array{question: string, options: list<string>}|null null — предложить нечего
     */
    public function forMisunderstood(string $query, ?string $previousQuery = null): ?array
    {
        $known = $this->planner->recognized($query);
        $period = $known['period_phrase'] ?? self::DEFAULT_PERIOD;
        $measure = self::MEASURE_WORDS[$known['measure'] ?? ''] ?? null;
        $subject = $known['subject'];
        $store = $known['stores'][0] ?? null;

        $candidates = [];
        $question = 'Не совсем понял вопрос. Что показать?';

        // Предмет, найденный лишь частью слова («кока-кола» → «кола»), предметом вопроса не считается:
        // варианты про «кола» показывали бы продажи чужих марок под видом той, о которой спросили.
        if ($subject !== null && preg_match('/[\p{L}\d]-'.preg_quote($subject->term, '/').'|'.preg_quote($subject->term, '/').'-[\p{L}\d]/ui', $query) === 1) {
            $subject = null;
        }

        if ($store !== null) {
            $question = "Что показать по магазину «{$store}»?";
            $word = $measure ?? 'Выручка';
            $candidates = [
                "{$word} магазина {$store} {$period}",
                "Топ 10 товаров по выручке в магазине {$store} {$period}",
                "Остатки на складе {$store}",
                "Средний чек магазина {$store} {$period}",
            ];
        } elseif ($subject !== null) {
            $isCategory = $subject->isCategory();
            $name = $isCategory ? (string) $subject->filterValue() : $this->wordAsWritten($subject->term, $query);
            $question = "Что именно показать по «{$name}»?";
            $candidates = $isCategory
                ? [
                    "Выручка категории {$name} {$period}",
                    "Остатки категории {$name} по складам",
                    "Динамика выручки категории {$name} по месяцам",
                    "Цены в категории {$name}",
                ]
                : [
                    "Выручка по товару {$name} {$period}",
                    "Остаток товара {$name} по складам",
                    "Динамика продаж товара {$name} по месяцам",
                    "Цена товара {$name}",
                ];
        } elseif ($measure !== null || ($known['dimension'] ?? null) !== null) {
            $question = 'Уточните, в каком разрезе показать данные?';
            $word = $measure ?? 'Выручка';

            foreach (['warehouse', 'category', 'product_name'] as $dimension) {
                $candidates[] = "{$word} ".self::DIMENSION_PHRASES[$dimension]." {$period}";
            }

            $candidates[] = 'Динамика '.(self::MEASURE_GENITIVE[$known['measure'] ?? ''] ?? 'выручки').' по месяцам';
        } elseif ($known['period_phrase'] !== null) {
            $question = "Что показать {$period}?";
            $candidates = [
                "Выручка и маржа {$period}",
                "Топ 10 товаров по выручке {$period}",
                "Выручка по магазинам {$period}",
                "Выручка по категориям {$period}",
            ];
        }

        // Короткая реплика после вопроса («почему так», «а подробнее»): варианты — тот же
        // вопрос, развёрнутый по разрезам. Собственных слов у реплики нет, и брать
        // их неоткуда, кроме прошлого вопроса.
        // Длинная фраза продолжением прошлого вопроса не бывает: «помоги с отчётом» к «сводке за
        // сентябрь» не относится, и «сводка по месяцам» была бы натяжкой.
        $words = preg_split('/\s+/u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $looksLikeFollowUp = count($words) <= 2 || preg_match('/^(?:а|и|ну|так)\s/u', mb_strtolower(trim($query))) === 1;

        if ($candidates === [] && $looksLikeFollowUp && $previousQuery !== null && trim($previousQuery) !== '') {
            $question = 'К чему относится вопрос? Могу показать прошлый вопрос подробнее:';
            $base = rtrim(trim($previousQuery), " ?.!\t\n");

            foreach (self::DIMENSION_PHRASES as $phrase) {
                $candidates[] = "{$base} {$phrase}";
            }
        }

        $options = $this->workable($candidates, $query);

        // Меньше двух вариантов выбором не назвать: добираем общими, чтобы человеку было
        // от чего оттолкнуться, и тогда вопрос тоже общий.
        if (count($options) < 2) {
            $starters = $this->workable(self::STARTERS, $query);
            $options = array_values(array_unique([...$options, ...$starters]));
            $options = array_slice($options, 0, self::LIMIT);

            if (count($options) > 0 && count($options) === count($starters)) {
                $question = 'Не совсем понял вопрос. Что показать?';
            }
        }

        if ($options === []) {
            return null;
        }

        return ['question' => $question, 'options' => $options];
    }

    /**
     * Магазин назван неточно или неоднозначно: предложить настоящие.
     *
     * @return array{question: string, options: list<string>}|null null — похожих магазинов нет
     */
    public function forUnknownStore(string $phrase, string $query): ?array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        array_shift($words);

        try {
            $stores = array_values(array_filter(
                $this->assortment->warehouses(),
                static fn (string $store): bool => ! str_starts_with($store, 'РЦ'),
            ));
        } catch (\Throwable) {
            return null;
        }

        $similar = array_values(array_filter($stores, static function (string $store) use ($words): bool {
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($store), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                foreach ($words as $word) {
                    if (mb_strlen($word) >= 3 && (str_starts_with($token, $word) || (mb_strlen($token) >= 4 && str_starts_with($word, $token)))) {
                        return true;
                    }
                }
            }

            return false;
        }));

        // Без похожих вариантов предлагать нечего: подсовывать случайные магазины значило бы
        // делать то, чего отказ как раз не делает, — подбирать «что-нибудь похожее».
        if ($similar === []) {
            return null;
        }

        $known = $this->planner->recognized($query);
        $word = self::MEASURE_WORDS[$known['measure'] ?? ''] ?? 'Выручка';
        $period = $known['period_phrase'] ?? self::DEFAULT_PERIOD;

        $candidates = array_map(static fn (string $store): string => "{$word} магазина {$store} {$period}", $similar);
        $options = $this->workable($candidates, $query);

        return $options === [] ? null : ['question' => 'Какой магазин вы имеете в виду?', 'options' => $options];
    }

    /**
     * Назван номер магазина, которого нет: тот же вопрос с похожими магазинами и по всей сети.
     *
     * @param  array{phrase: string, number: string, similar: list<string>}  $unknown
     * @return array{question: string, options: list<string>}|null null — ни один вариант не разбирается
     */
    public function forUnknownStoreNumber(array $unknown, string $query): ?array
    {
        $phrase = preg_quote($unknown['phrase'], '/');
        $candidates = [];

        foreach ($unknown['similar'] as $store) {
            $label = preg_replace(['/\s*\(.*$/u', '/^(?:магазин|склад)\s+/iu', '/-\s+/u'], ['', '', '-'], $store);
            $candidates[] = (string) preg_replace('/'.$phrase.'/iu', (string) $label, $query, 1);
        }

        $candidates[] = (string) preg_replace('/(?:(?<![\p{L}])(?:в|во|по|у|на)\s+)?'.$phrase.'/iu', 'по всей сети', $query, 1);

        $options = $this->workable($candidates, $query);

        return $options === [] ? null : ['question' => 'Какой магазин вы имеете в виду?', 'options' => $options];
    }

    /**
     * Названа категория, которой нет: тот же вопрос с похожими категориями.
     *
     * @return array{question: string, options: list<string>}|null null — похожих категорий нет
     */
    public function forUnknownCategory(string $name, string $query): ?array
    {
        try {
            $similar = self::similarCategories($name, $this->assortment->categories());
        } catch (\Throwable) {
            return null;
        }

        $options = $this->workable(array_map(
            static fn (string $category): string => (string) preg_replace('/[«"]?'.preg_quote($name, '/').'[»"]?/iu', "«{$category}»", $query, 1),
            $similar,
        ), $query);

        return $options === [] ? null : ['question' => 'Какую категорию показать?', 'options' => $options];
    }

    /**
     * Категории, в названии которых есть основа слова из названного: «напитки» → «Чайный напиток».
     *
     * Сначала те, где слово стоит как названо («Минеральная вода» раньше «Водяных фильтров»), затем те, что
     * начинаются с основы, затем более короткие названия.
     *
     * @param  list<string>  $categories
     * @return list<string> не больше восьми
     */
    public static function similarCategories(string $name, array $categories): array
    {
        $stems = [];

        foreach (preg_split('/[^\p{L}\d]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $length = mb_strlen($word);

            if ($length >= 3) {
                $stems[] = $length >= 6 ? mb_substr($word, 0, $length - 2) : ($length >= 4 ? mb_substr($word, 0, $length - 1) : $word);
            }
        }

        $ranked = [];
        $written = preg_split('/[^\p{L}\d]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($categories as $category) {
            $lower = mb_strtolower($category);

            foreach ($stems as $stem) {
                if (preg_match('/(?<![\p{L}])'.preg_quote($stem, '/').'/u', $lower) === 1) {
                    $asWritten = array_intersect($written, preg_split('/[^\p{L}\d]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: []) !== [];
                    $ranked[$category] = [$asWritten ? 0 : 1, str_starts_with($lower, $stem) ? 0 : 1, mb_strlen($category), $category];

                    break;
                }
            }
        }

        uasort($ranked, static fn (array $a, array $b): int => $a <=> $b);

        return array_slice(array_map(strval(...), array_keys($ranked)), 0, 8);
    }

    /**
     * Слово предмета так, как его написал человек: основа поиска («молок») словом не является.
     */
    private function wordAsWritten(string $term, string $query): string
    {
        if (preg_match('/[\p{L}\d]*'.preg_quote($term, '/').'[\p{L}\d]*/ui', $query, $match) === 1) {
            return mb_strtolower($match[0]);
        }

        return $term;
    }

    /**
     * Оставить варианты, до которых дойдёт маршрут.
     *
     * Вариант, совпадающий с исходным вопросом, выбрасывается: предлагать человеку
     * то, что он только что написал, — не уточнение.
     *
     * @param  list<string>  $candidates
     * @return list<string>
     */
    private function workable(array $candidates, string $original): array
    {
        $options = [];
        $seen = [mb_strtolower(trim($original))];

        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            $key = mb_strtolower($candidate);

            if ($candidate === '' || in_array($key, $seen, true)) {
                continue;
            }

            if ($this->planner->planAll($candidate) === [] || $this->planner->missingEntity($candidate) !== null) {
                continue;
            }

            $seen[] = $key;
            $options[] = $candidate;

            if (count($options) === self::LIMIT) {
                break;
            }
        }

        return $options;
    }
}
