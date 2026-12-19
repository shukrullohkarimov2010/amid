<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\LLMDriver;
use App\DTO\Agent\QueryPlan;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Уточняющий вопрос с вариантами ответа — вместо заглушки «я не понял, переформулируйте».
 *
 * Варианты по смыслу вопроса предлагает модель, а оставляет код: шаблоны давали одни и те же четыре кнопки на любой
 * непонятный вопрос. Маршрут вопроса к инструменту детерминирован, и вариант, до которого маршрут не доходит, оказался
 * бы кнопкой, ведущей в новое «не понял», — поэтому КАЖДЫЙ вариант прогоняется через планировщик и выбрасывается,
 * если плана нет, названа несуществующая сущность или товар и магазин, которых человек не называл.
 *
 * Когда модель недоступна или предложила меньше четырёх годных, добирают шаблоны из слов, которые человек уже сказал:
 * названия магазинов — из справочника витрины, показатели и разрезы — из словаря планировщика.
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
        'week' => 'по неделям',
        'day' => 'по дням',
        'sku' => 'по артикулам',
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
        'Маржа по категориям за прошлый месяц',
        'Средний чек по магазинам за прошлый месяц',
        'Динамика выручки по неделям за прошлый месяц',
        'Списания по магазинам за прошлый месяц',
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
        private readonly ?LLMDriver $llm = null,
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
        } elseif ($known['measure'] === null && isset(self::DIMENSION_PHRASES[$known['dimension'] ?? ''])) {
            $breakdown = self::DIMENSION_PHRASES[$known['dimension']];
            $question = "Какой показатель показать {$breakdown}".($known['period_phrase'] === null ? '' : " {$period}").'?';
            foreach (self::MEASURE_WORDS as $word) {
                $candidates[] = "{$word} {$breakdown} {$period}";
            }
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

        // Сначала варианты по смыслу самого вопроса, шаблоны добирают до четырёх.
        $options = $this->workable([...$this->proposed($query, $previousQuery), ...$candidates], $query);

        // Меньше двух вариантов выбором не назвать: добираем общими, чтобы человеку было
        // от чего оттолкнуться, и тогда вопрос тоже общий.
        if (count($options) < 2) {
            $starters = $this->workable($this->starters($query), $query);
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
     * Варианты по словам самого вопроса: предлагает модель, оставляет код.
     *
     * Модель получает только вопрос пользователя и прошлый вопрос — данных сети в запросе нет.
     *
     * @return list<string>
     */
    private function proposed(string $query, ?string $previousQuery): array
    {
        if ($this->llm === null || trim($query) === '') {
            return [];
        }

        $system = 'Сотрудник сети магазинов написал сообщение, и неясно, что именно ему показать. Предложи 6 разных коротких вопросов '
            .'к данным сети — те, что он вероятнее всего имел в виду, по смыслу его слов. Система умеет: выручка, маржа, рентабельность, '
            .'количество, чеки, средний чек, средняя цена; разрезы по магазинам, категориям, товарам, дням недели, неделям, месяцам; '
            .'лучшие и худшие; сравнение двух периодов, что выросло и что упало; остатки, чего не хватает, неликвид; закупки, '
            .'поставщики, возвраты, списания, перемещения. Не придумывай названий товаров, категорий, поставщиков и магазинов: только '
            .'названные им. Период — названный им, иначе «за прошлый месяц». Каждый вопрос законченный, на русском, до 12 слов. '
            .'Ответ — только JSON без пояснений: {"questions": ["..."]}.';
        $user = 'Сообщение: «'.$query.'»'.($previousQuery === null || trim($previousQuery) === '' ? '' : "\nПрошлый вопрос: «".$previousQuery.'»');

        try {
            $response = $this->llm->chat(
                [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                [],
                ['max_tokens' => 1500, 'temperature' => 0.3],
            );
        } catch (Throwable $e) {
            Log::info('clarification_proposals', ['error' => mb_substr($e->getMessage(), 0, 120)]);

            return [];
        }

        if (preg_match('/\{.*\}/su', (string) $response->content, $json) !== 1) {
            return [];
        }

        $questions = json_decode($json[0], true)['questions'] ?? null;
        $said = trim($query.' '.$previousQuery);

        return array_values(array_filter(
            is_array($questions) ? $questions : [],
            fn (mixed $question): bool => is_string($question) && mb_strlen($question) >= 8 && mb_strlen($question) <= 120
                && $this->namesOnlyWhatWasSaid($question, $said),
        ));
    }

    /**
     * Вариант не вводит товара, категории, поставщика или магазина, которых человек не называл.
     */
    private function namesOnlyWhatWasSaid(string $question, string $said): bool
    {
        $stores = $this->planner->recognized($said)['stores'];
        preg_match_all('/\p{L}{3,}/u', mb_strtolower($said), $words);

        foreach ($this->planner->planAll($question) as $plan) {
            $named = (array) ($plan->arguments['warehouse'] ?? []);

            foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                $column = $filter['column'] ?? null;
                $values = array_map('strval', (array) ($filter['value'] ?? []));

                if ($column === 'warehouse' && in_array($filter['operator'] ?? null, ['eq', 'in'], true)) {
                    array_push($named, ...$values);
                }

                if (in_array($column, ['product_name', 'name', 'category', 'sku', 'supplier'], true) && ! $this->sharesWord($values, $words[0])) {
                    return false;
                }
            }

            if (array_diff($named, $stores) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Есть ли у названий отбора слово, однокоренное сказанному.
     *
     * @param  list<string>  $values
     * @param  list<string>  $said
     */
    private function sharesWord(array $values, array $said): bool
    {
        foreach ($values as $value) {
            preg_match_all('/\p{L}{3,}/u', mb_strtolower($value), $parts);

            foreach ($parts[0] as $part) {
                foreach ($said as $word) {
                    $need = max(3, min(mb_strlen($part), mb_strlen($word)) - 2);

                    if (mb_substr($part, 0, $need) === mb_substr($word, 0, $need)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Общие вопросы: первый всегда на месте, остальные начинаются с разного — на разные сообщения разные кнопки.
     *
     * @return list<string>
     */
    private function starters(string $query): array
    {
        $rest = array_slice(self::STARTERS, 1);
        $from = crc32(mb_strtolower(trim($query))) % count($rest);

        return [self::STARTERS[0], ...array_slice($rest, $from), ...array_slice($rest, 0, $from)];
    }

    /**
     * Магазин назван неточно или неоднозначно: предложить настоящие.
     *
     * @return array{question: string, options: list<string>}|null null — похожих магазинов нет
     */
    public function forUnknownStore(string $phrase, string $query): ?array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Первое слово названия — формат («Гипермаркета Луна»), и по нему магазины не различаются. Название из одного слова
        // («Спутник») формата не содержит: его первое слово и есть имя.
        if (count($words) > 1) {
            array_shift($words);
        }

        try {
            $stores = array_values(array_filter(
                $this->assortment->warehouses(),
                static fn (string $store): bool => ! str_starts_with($store, 'РЦ'),
            ));
        } catch (Throwable) {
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
     * Исключение («кроме …», «без …») названо так, что выполнить его точно нельзя: тот же вопрос с вариантами хвоста.
     *
     * Вариант строится только из того, что есть в данных: номер магазина, магазины с похожим названием, категории, на которые
     * слово похоже, то, что из названного опознано. Каждый вариант проходит планировщик и принимается, лишь когда исключение
     * в нём выполняется целиком: кнопка, ведущая в тот же отказ, не нужна.
     *
     * @param  array{phrase?: string, reason?: string, tail?: string, doubtful?: list<string>, leftover?: list<string>, numbers?: list<string>}  $unmet  запись `unmetExclusions()`
     * @return list<string>
     */
    public function exclusionOptions(array $unmet, string $query): array
    {
        $tail = trim((string) ($unmet['tail'] ?? ''));

        if ($tail === '') {
            return [];
        }

        $replace = static fn (string $with): string => (string) preg_replace('/'.preg_quote($tail, '/').'/iu', $with, $query, 1);
        $candidates = [];

        switch ($unmet['reason'] ?? ConstraintLedger::UNKNOWN) {
            case ConstraintLedger::AMBIGUOUS_NUMBER:
                $numbers = array_values((array) ($unmet['numbers'] ?? []));
                $candidates[] = $replace(implode(' и ', array_map(static fn (string $number): string => 'магазина '.$number, $numbers)));

                break;

            case ConstraintLedger::UNKNOWN_NUMBER:
                $number = (string) (($unmet['numbers'] ?? [])[0] ?? '');
                $unknown = $number === '' ? null : $this->planner->unknownStoreNumber('магазин '.$number);

                if ($unknown !== null) {
                    foreach ($unknown['similar'] as $store) {
                        $candidates[] = $replace((string) preg_replace(['/\s*\(.*$/u', '/^(?:магазин|склад)\s+/iu', '/-\s+/u'], ['', '', '-'], $store));
                    }
                }

                break;

            case ConstraintLedger::DOUBTFUL:
                $named = array_slice(array_values((array) ($unmet['doubtful'] ?? [])), 0, 3);

                foreach ($named as $category) {
                    $candidates[] = $replace("«{$category}»");
                }

                if (count($named) > 1) {
                    $candidates[] = $replace(implode(' и ', array_map(static fn (string $category): string => "«{$category}»", $named)));
                }

                break;

            case ConstraintLedger::PARTIAL:
                // Только опознанное: из хвоста убираются неопознанные слова вместе с повисшими словом о месте и союзом.
                $unknownWords = array_map(static fn (string $word): string => preg_quote($word, '/'), array_values((array) ($unmet['leftover'] ?? [])));

                if ($unknownWords !== []) {
                    $kept = (string) preg_replace('/(?:(?<![\p{L}])(?:магазин|склад|точк|филиал)\p{L}*\s+)?(?<![\p{L}])(?:'.implode('|', $unknownWords).')(?![\p{L}])/iu', ' ', str_replace('ё', 'е', $tail));
                    $kept = trim((string) preg_replace('/^(?:и|или|а\s+также)\s+|\s+(?:и|или|а\s+также)$|\s*,\s*$/iu', '', trim((string) preg_replace('/\s+/u', ' ', $kept))));

                    if ($kept !== '') {
                        $candidates[] = $replace($kept);
                    }
                }

                // Опознанное по названиям: число без слова «магазин» после такой чистки теряет смысл, а название — нет.
                $recognized = array_values((array) ($unmet['recognized'] ?? []));

                if ($recognized !== []) {
                    $candidates[] = $replace(implode(' и ', array_map(static fn (string $name): string => preg_match('/^(?:Магазин|Гипермаркет|Супермаркет|Склад|РЦ)/u', $name) === 1 ? $name : "«{$name}»", $recognized)));
                }

                break;

            case ConstraintLedger::INAPPLICABLE:
                // Расчёт без отбора исключать не умеет: тот же вопрос в разрезе, который считается сводной таблицей с отбором.
                $phrase = trim((string) ($unmet['phrase'] ?? ''));

                foreach (['по магазинам', 'по категориям'] as $axis) {
                    // Разрез ставится перед условием: в конце вопроса он читался бы частью названия исключаемого.
                    $candidates[] = $phrase !== '' && preg_match('/'.preg_quote($phrase, '/').'/iu', $query) === 1
                        ? (string) preg_replace('/'.preg_quote($phrase, '/').'/iu', "{$axis} {$phrase}", $query, 1)
                        : rtrim($query, " ?!.\t\n").' '.$axis;
                }

                break;

            default:
                try {
                    $all = $this->assortment->categories();
                    $similar = self::similarCategories($tail, $all);
                } catch (Throwable) {
                    $all = [];
                    $similar = [];
                }

                // Сначала категории, в которых слово — первое слово названия («мяса» → «Мясо говядина СП»): так спрошенное и называют.
                $tailWords = preg_split('/[^\p{L}\d]+/u', mb_strtolower($tail), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                $heads = array_values(array_filter($all, static function (string $category) use ($tailWords): bool {
                    $first = preg_split('/[^\p{L}\d]+/u', mb_strtolower($category), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';

                    foreach ($tailWords as $word) {
                        if (mb_strlen($word) >= 4 && ConstraintLedger::sameStem($first, $word)) {
                            return true;
                        }
                    }

                    return false;
                }));

                // Ближе к названному слову по длине — раньше: «мяса» ближе к «Мясо говядина СП», чем к «Мясной рулет».
                $wordLength = mb_strlen((string) (array_values(array_filter($tailWords, static fn (string $word): bool => mb_strlen($word) >= 4))[0] ?? ''));
                usort($heads, static function (string $left, string $right) use ($wordLength): int {
                    $length = static fn (string $category): int => mb_strlen(preg_split('/[^\p{L}\d]+/u', mb_strtolower($category), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');

                    return [abs($length($left) - $wordLength), mb_strlen($left)] <=> [abs($length($right) - $wordLength), mb_strlen($right)];
                });

                if (count($heads) >= 2 && count($heads) <= 6) {
                    $candidates[] = $replace(implode(' и ', array_map(static fn (string $category): string => "«{$category}»", $heads)));
                }

                foreach (array_slice([...$heads, ...$similar], 0, 4) as $category) {
                    $candidates[] = $replace("«{$category}»");
                }

                foreach (preg_split('/[^\p{L}\d]+/u', mb_strtolower($tail), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    foreach (array_slice($this->planner->storesNicknamed($word), 0, 2) as $store) {
                        $candidates[] = $replace($store);
                    }
                }
        }

        $options = [];
        $needsFilter = ($unmet['reason'] ?? null) === ConstraintLedger::INAPPLICABLE;

        foreach ($candidates as $candidate) {
            $plans = in_array($candidate, $options, true) ? [] : $this->planner->planAll($candidate);

            if ($plans === []) {
                continue;
            }

            $unresolved = array_filter($this->planner->unmetExclusions($candidate), static fn (array $item): bool => $item['kind'] === 'unresolved');

            // Вариант годится, когда исключение в нём выполняется: отбор «не входит» есть в самом расчёте.
            $excludes = array_filter($plans, static function (QueryPlan $plan): bool {
                foreach ((array) ($plan->arguments['filters'] ?? []) as $filter) {
                    if (is_array($filter) && in_array($filter['operator'] ?? null, ['not_in', 'ne'], true)) {
                        return true;
                    }
                }

                return false;
            }) !== [];

            if ($unresolved === [] && (! $needsFilter || $excludes)) {
                $options[] = $candidate;
            }
        }

        return array_slice($options, 0, self::LIMIT);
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
        } catch (Throwable) {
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
