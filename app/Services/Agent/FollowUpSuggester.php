<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;

/**
 * Три следующих вопроса, предлагаемых под ответом.
 *
 * Составляет их код, а не модель, и на то есть причина, а не предпочтение:
 * маршрут вопроса к инструменту здесь детерминирован, и вопрос, для которого
 * маршрута нет, получает «я не понял, что именно посчитать». Модель, сочиняя
 * продолжение, предложила бы правдоподобные формулировки, часть из которых
 * никуда не ведёт, — и пользователь получал бы отказ, нажав кнопку,
 * предложенную самим приложением. Это хуже, чем отсутствие подсказок.
 *
 * Поэтому здесь стоит рубеж: КАЖДЫЙ кандидат прогоняется через планировщик
 * и выбрасывается, если плана нет. Предложить можно только то, на что
 * система заведомо ответит.
 *
 * Подсказки строятся из того, что УЖЕ посчитано: какой инструмент отработал,
 * с каким показателем, разрезом и периодом. Ни одно значение отсюда
 * в ответ не попадает — это вопросы, а не числа.
 */
final class FollowUpSuggester
{
    /** Сколько подсказок показывать. Три — столько, сколько просили. */
    private const LIMIT = 3;

    /**
     * Показатель → слово вопроса и согласованные с ним глаголы.
     *
     * Берётся не метка схемы, а именительный падеж обиходной речи:
     * «Количество чеков» в вопросе звучит как «сколько чеков», и подсказка
     * должна читаться как вопрос человека, а не как заголовок столбца.
     *
     * Глаголы записаны рядом со словом, а не выводятся правилом: род здесь
     * разный — «выручка менялась», «количество менялось», «средний чек
     * менялся», — и первая же редакция выдала «как менялась количество
     * продаж». Подсказка с ошибкой в согласовании читается как сбой,
     * даже когда вопрос за ней верный.
     *
     * @var array<string, array{word: string, changed: string, altered: string, by: string}>
     */
    private const MEASURE_WORDS = [
        'revenue' => ['word' => 'выручка', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'выручке'],
        'margin' => ['word' => 'маржа', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'марже'],
        'cost' => ['word' => 'себестоимость', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'себестоимости'],
        'quantity' => ['word' => 'количество продаж', 'changed' => 'менялось', 'altered' => 'изменилось', 'by' => 'количеству продаж'],
        'average_check' => ['word' => 'средний чек', 'changed' => 'менялся', 'altered' => 'изменился', 'by' => 'среднему чеку'],
        'orders_count' => ['word' => 'количество чеков', 'changed' => 'менялось', 'altered' => 'изменилось', 'by' => 'количеству чеков'],
        'margin_percent' => ['word' => 'рентабельность', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'рентабельности'],
        'markup_percent' => ['word' => 'наценка', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'наценке'],
        'average_price' => ['word' => 'средняя цена', 'changed' => 'менялась', 'altered' => 'изменилась', 'by' => 'средней цене'],
    ];

    /**
     * Разрез → как о нём спрашивают.
     *
     * @var array<string, string>
     */
    private const DIMENSION_WORDS = [
        'category' => 'по категориям',
        'warehouse' => 'по складам',
        'product_name' => 'по товарам',
        'name' => 'по товарам',
        'status' => 'по статусам',
    ];

    /**
     * Запасные вопросы — на случай, когда своих кандидатов не хватило.
     *
     * Каждый всё равно проходит рубеж маршрута: список не даёт права
     * обойти проверку, он только пополняет очередь.
     *
     * @var list<string>
     */
    private const FALLBACKS = [
        'выручка по категориям',
        'как менялась выручка по месяцам',
        'за счёт чего изменилась выручка',
        'какой средний чек',
        'что не хватает на складах',
    ];

    public function __construct(private readonly QueryPlanner $planner) {}

    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  list<string>  $askedBefore  вопросы, уже заданные в этом диалоге: их повторять незачем
     * @return list<string>
     */
    public function for(string $question, array $toolCalls, array $askedBefore = []): array
    {
        $call = $this->lastCallWithData($toolCalls);

        if ($call === null) {
            return [];
        }

        $skip = array_map($this->normalized(...), [$question, ...$askedBefore]);
        $suggestions = [];

        // Запас в конце: часть кандидатов отсеивается рубежом маршрута
        // или как повтор заданного вопроса, и без него под ответом
        // осталась бы одна кнопка вместо трёх.
        $groups = [...$this->groupsFor($call, $question), ...array_map(static fn (string $fallback): array => [$fallback], self::FALLBACKS)];

        // По одному вопросу из каждого направления: «по категориям», «по месяцам» и «за счёт чего» — три разных
        // вопроса, а не три формулировки одного. Что нашлось не с первого прохода, добирается вторым.
        foreach ([0, 1] as $pass) {
            foreach ($groups as $group) {
                if (count($suggestions) >= self::LIMIT) {
                    break 2;
                }

                $this->takeFrom($group, $pass, $skip, $suggestions);
            }
        }

        return $suggestions;
    }

    /**
     * Первый подходящий вопрос направления (на втором проходе — любой из оставшихся).
     *
     * @param  list<string>  $group
     * @param  list<string>  $skip  нормализованные вопросы, которые предлагать не нужно
     * @param  list<string>  $suggestions
     */
    private function takeFrom(array $group, int $pass, array $skip, array &$suggestions): void
    {
        foreach ($group as $candidate) {
            $candidate = trim($candidate);

            // Повтор уже заданного вопроса подсказкой не является.
            if ($candidate === '' || in_array($this->normalized($candidate), $skip, true)
                || in_array($candidate, $suggestions, true)) {
                continue;
            }

            // Рубеж: без маршрута кнопка приведёт к «я не понял».
            if ($this->planner->plan($candidate) === null) {
                continue;
            }

            $suggestions[] = $candidate;

            if ($pass === 0 || count($suggestions) >= self::LIMIT) {
                return;
            }
        }
    }

    private function normalized(string $text): string
    {
        return rtrim(mb_strtolower(trim($text)), ' 	
?!.');
    }

    /**
     * Последний вызов, принёсший данные.
     *
     * Составной вопрос отвечается несколькими вызовами, и продолжать
     * разговор естественнее от последнего: именно его числа читатель
     * видит перед собой.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    private function lastCallWithData(array $toolCalls): ?ToolCall
    {
        foreach (array_reverse($toolCalls) as $call) {
            if (is_array($call->result) && ($call->result['success'] ?? false) === true) {
                return $call;
            }
        }

        return null;
    }

    /**
     * Направления вопросов, каждое — список кандидатов по убыванию уместности.
     *
     * Для продаж направления собираются из того, что показал ответ: лидер списка, предмет вопроса, период,
     * разрез, который уже был. Для остальных инструментов — выверенные списки, по вопросу на направление.
     *
     * @return list<list<string>>
     */
    private function groupsFor(ToolCall $call, string $question): array
    {
        if (($call->arguments['table'] ?? null) !== 'stock' && in_array($call->name, ['run_pivot_query', 'get_sales', 'get_sales_analytics', 'analyze_trend', 'explain_change'], true)) {
            return $this->salesGroups($call, $question);
        }

        return array_map(static fn (string $candidate): array => [$candidate], $this->candidates($call));
    }

    /**
     * Кандидаты по трём направлениям: разрез, период, причина.
     *
     * Порядок важен: первым идёт разрез — он чаще всего и есть следующий
     * вопрос владельца («а по каким магазинам?»), — затем сравнение
     * во времени, затем разбор причины.
     *
     * @return list<string>
     */
    private function candidates(ToolCall $call): array
    {
        $words = $this->measureWords($call);
        $measure = $words['word'];
        $changed = $words['changed'];
        $altered = $words['altered'];
        $subject = $this->subjectPhrase($call);
        $tail = $subject === '' ? '' : ' '.$subject;

        // Отбор по таблице остатков — вопрос о запасе, а не о продажах.
        //
        // Без этой ветки «сколько молока на складе» получало подсказки
        // про выручку по категориям и динамику продаж: показатель там
        // «Остаток», и разговор идёт о складе. Разрез, время и причина
        // для остатков означают не то же самое, что для продаж: истории
        // остатков витрина не хранит вовсе, поэтому «как менялось»
        // здесь не предлагается.
        if (($call->arguments['table'] ?? null) === 'stock') {
            return [
                'топ 5 складов по остаткам',
                'каких товаров скоро не хватит',
                'какие товары залежались',
                'сколько денег заморожено в неликвиде',
            ];
        }

        return match ($call->name) {
            // Три направления идут по одному, а не подряд одного вида.
            //
            // Сперва здесь стояли все разрезы разом, и под «выручкой
            // за прошлый месяц» выходило «по категориям», «по складам»,
            // «по товарам» — три кнопки об одном и том же. Разрез, время
            // и причина отвечают на разные вопросы, и первым делом
            // предлагается по одному из каждого; оставшиеся разрезы
            // дописываются следом, если что-то из трёх не прошло рубеж.
            'run_pivot_query', 'get_sales', 'get_sales_analytics' => [
                $this->breakdowns($call, $measure, $tail)[0] ?? '',
                "как {$changed} {$measure}{$tail} по месяцам",
                "за счёт чего {$altered} {$measure}{$tail}",
                ...array_slice($this->breakdowns($call, $measure, $tail), 1),
            ],
            'analyze_trend' => [
                "{$measure}{$tail} по категориям",
                "{$measure}{$tail} по складам",
                "за счёт чего {$altered} {$measure}{$tail}",
            ],
            'explain_change' => [
                "{$measure}{$tail} по категориям",
                "как {$changed} {$measure}{$tail} по месяцам",
                'какие товары недобирают выручку',
            ],
            'get_inventory', 'inventory_analytics' => [
                'каких товаров скоро не хватит',
                'какие товары залежались',
                'топ 5 складов по остаткам',
            ],
            'abc_xyz_analysis' => [
                'какие товары в группе A',
                'какие товары стабильно продаются',
                'сколько денег заморожено в неликвиде',
            ],
            'analyze_average_check' => [
                'сравни склады по среднему чеку',
                'что покупают вместе с хлебом',
                'как менялся средний чек по месяцам',
            ],
            'basket_analysis' => [
                'какой средний чек',
                'выручка по категориям',
                'из скольких позиций состоит средний чек',
            ],
            'customer_retention' => [
                'какой отток покупателей',
                'сколько новых клиентов за месяц',
                'как распределяются заказы по статусам',
            ],
            'order_analytics' => [
                'сколько заказов отменили',
                'какая сумма среднего заказа',
                'как менялась выручка по месяцам',
            ],
            'analyze_price_change' => [
                'что подешевело',
                'какая средняя цена в напитках',
                'выручка по категориям',
            ],
            'detect_anomalies' => [
                "как {$changed} {$measure} по месяцам",
                "за счёт чего {$altered} {$measure}",
                'выручка по категориям',
            ],
            'analyze_underperformance' => [
                'выручка по складам',
                'какие категории проседают против среднего',
                'за счёт чего изменилась выручка',
            ],
            'product_profile', 'search_nomenclature' => [
                "выручка{$tail} по месяцам",
                'сколько всего товаров в каталоге',
                'какие товары в группе A',
            ],
            default => [
                'выручка по категориям',
                'как менялась выручка по месяцам',
                'за счёт чего изменилась выручка',
            ],
        };
    }

    /**
     * Показатели, по которым есть смысл просить рейтинг товаров и магазинов: суммы и доли, а не средние.
     *
     * @var list<string>
     */
    private const RANKABLE = ['revenue', 'margin', 'cost', 'quantity', 'margin_percent', 'orders_count'];

    /**
     * Другой период вместо того, что только что показали: «за последние 7 дней» после «за 30» — это новый вопрос.
     *
     * @var array<string, list<string>>
     */
    private const OTHER_PERIODS = [
        'last_7_days' => ['за последние 30 дней', 'за прошлый месяц'],
        'last_30_days' => ['за последние 7 дней', 'за прошлый месяц'],
        'last_90_days' => ['за последние 7 дней', 'за прошлый месяц'],
        'last_month' => ['за этот месяц', 'за последние 7 дней'],
        'this_month' => ['за прошлый месяц', 'за последние 7 дней'],
    ];

    /**
     * Направления для продаж, собранные из самого ответа.
     *
     * Первым идёт то, что видно только по этому ответу: лидер списка («а как выглядит самая крупная категория
     * по товарам»). Остальные направления — разрез, время, рейтинг, период, причина — меняют порядок от вопроса
     * к вопросу: одинаковая тройка под каждым ответом читается как заглушка, а не как продолжение разговора.
     * Что уже спрашивали в диалоге и что уже показано, сюда не попадает.
     *
     * @return list<list<string>>
     */
    private function salesGroups(ToolCall $call, string $question): array
    {
        $measureKey = $this->measureKey($call);
        $words = $this->measureWords($call);
        $measure = $words['word'];
        $by = $words['by'];
        $subject = $this->subjectPhrase($call);
        $tail = $subject === '' ? '' : ' '.$subject;
        $used = $this->usedDimensions($call);
        $rankable = in_array($measureKey, self::RANKABLE, true);
        $seed = crc32(mb_strtolower(trim($question)));

        $leader = [];
        $label = $this->leaderLabel($call, $used);

        if ($label !== null && $used === ['category']) {
            $leader[] = "{$measure} в категории «{$label}» по товарам";

            if ($rankable) {
                $leader[] = "топ 10 товаров по {$by} в категории «{$label}»";
            }
        }

        if ($label !== null && $used === ['product_name']) {
            $leader[] = 'в каких магазинах продаётся '.$label;

            if (in_array($measureKey, ['revenue', 'margin'], true)) {
                $leader[] = "как {$words['changed']} {$measure} {$label} по месяцам";
            }
        }

        $time = [];

        if (! ($call->name === 'analyze_trend' && ($call->arguments['grain'] ?? null) === 'month')) {
            $time[] = "как {$words['changed']} {$measure}{$tail} по месяцам";
        }

        if (! in_array('weekday', $used, true)) {
            $time[] = "{$measure}{$tail} по дням недели";
        }

        if (! ($call->name === 'analyze_trend' && ($call->arguments['grain'] ?? null) === 'week')) {
            $time[] = "как {$words['changed']} {$measure}{$tail} по неделям";
        }

        $ranking = [];

        if ($rankable) {
            if (! in_array('product_name', $used, true)) {
                $ranking[] = "топ 10 товаров по {$by}{$tail}";
            } elseif (($call->arguments['order_direction'] ?? 'desc') !== 'asc') {
                $ranking[] = "худшие 10 товаров по {$by}{$tail}";
            }

            if (! in_array('warehouse', $used, true)) {
                $ranking[] = "топ 5 магазинов по {$by}{$tail}";
            }
        }

        $named = is_string($call->arguments['period'] ?? null) ? $call->arguments['period'] : '';
        $periods = [];

        if (! isset($call->arguments['period_start'])) {
            foreach (self::OTHER_PERIODS[$named] ?? ['за прошлый месяц', 'за последние 7 дней'] as $period) {
                $periods[] = "{$measure}{$tail} {$period}";
            }
        }

        $others = [
            $this->rotated($this->breakdowns($call, $measure, $tail), $seed),
            $this->rotated($time, $seed),
            $this->rotated($ranking, $seed),
            $periods,
            ["за счёт чего {$words['altered']} {$measure}{$tail}"],
        ];

        return [$leader, ...$this->rotated(array_values(array_filter($others, static fn (array $group): bool => $group !== [])), $seed)];
    }

    /**
     * Список, начатый с места, которое задаёт зерно: тот же вопрос даёт тот же порядок, другой — другой.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    private function rotated(array $items, int $seed): array
    {
        if (count($items) < 2) {
            return $items;
        }

        $shift = $seed % count($items);

        return [...array_slice($items, $shift), ...array_slice($items, 0, $shift)];
    }

    /**
     * Разрезы, уже бывшие в запросе.
     *
     * @return list<string>
     */
    private function usedDimensions(ToolCall $call): array
    {
        return array_values(array_filter(
            (array) ($call->arguments['dimensions'] ?? []),
            static fn (mixed $dimension): bool => is_string($dimension),
        ));
    }

    /**
     * Название первой строки результата, когда ответ — список по одному разрезу и в нём есть из чего выбирать.
     *
     * @param  list<string>  $used
     */
    private function leaderLabel(ToolCall $call, array $used): ?string
    {
        $rows = $call->result['data']['rows'] ?? null;

        if (count($used) !== 1 || ! is_array($rows) || count($rows) < 2 || ! is_array($rows[0])) {
            return null;
        }

        $label = $rows[0][$used[0]] ?? null;

        // Кавычки и переводы строк в названии ломают формулировку вопроса; длинное название не читается кнопкой.
        if (! is_string($label) || $label === '' || mb_strlen($label) > 80 || preg_match('/[«»\n\r]/u', $label) === 1) {
            return null;
        }

        return $label;
    }

    private function measureKey(ToolCall $call): string
    {
        $measures = (array) ($call->arguments['measures'] ?? []);
        $measure = is_string($call->arguments['measure'] ?? null)
            ? $call->arguments['measure']
            : (is_string($measures[0] ?? null) ? $measures[0] : 'revenue');

        return isset(self::MEASURE_WORDS[$measure]) ? $measure : 'revenue';
    }

    /**
     * Разрезы, которых в отработавшем запросе ещё не было.
     *
     * Предлагать разрез, который только что показали, бессмысленно: ответ
     * придёт тот же самый, и подсказка окажется кнопкой «повтори».
     *
     * @return list<string>
     */
    private function breakdowns(ToolCall $call, string $measure, string $tail): array
    {
        $used = array_values(array_filter(
            (array) ($call->arguments['dimensions'] ?? []),
            static fn (mixed $dimension): bool => is_string($dimension),
        ));

        $offers = [];

        foreach (['category' => 'по категориям', 'warehouse' => 'по складам', 'product_name' => 'по товарам'] as $dimension => $words) {
            if (in_array($dimension, $used, true)) {
                continue;
            }

            // Внутри одной категории «по категориям» — это та же категория одной строкой.
            if ($dimension === 'category' && $this->subjectPhrase($call) !== '') {
                continue;
            }

            $offers[] = "{$measure}{$tail} {$words}";
        }

        return $offers;
    }

    /**
     * Слово показателя из аргументов вызова.
     *
     * Умолчание — выручка: это показатель, которым отвечает обзор продаж,
     * и подсказка о нём будет верной, даже если в аргументах показателя
     * не названо вовсе.
     */
    /**
     * @return array{word: string, changed: string, altered: string, by: string}
     */
    private function measureWords(ToolCall $call): array
    {
        return self::MEASURE_WORDS[$this->measureKey($call)];
    }

    /**
     * Предмет вопроса — так, как его можно дописать к подсказке.
     *
     * Берётся из аргументов вызова, а не из текста вопроса: там он уже
     * найден в витрине, и подсказка не предложит товар, которого нет.
     */
    private function subjectPhrase(ToolCall $call): string
    {
        $category = $call->arguments['category'] ?? null;

        if (is_string($category) && $category !== '') {
            return 'в категории «'.$category.'»';
        }

        foreach ((array) ($call->arguments['filters'] ?? []) as $filter) {
            if (! is_array($filter) || ($filter['column'] ?? null) !== 'category') {
                continue;
            }

            $value = $filter['value'] ?? null;

            if (is_string($value) && $value !== '') {
                return 'в категории «'.$value.'»';
            }
        }

        return '';
    }
}
