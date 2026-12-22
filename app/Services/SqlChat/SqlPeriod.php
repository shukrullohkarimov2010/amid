<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Сверка периода, который назвала модель, с датами в её запросе.
 *
 * Период в ответе — обещание человеку: «посчитано за ноябрь». Модель могла назвать ноябрь, а написать октябрь, и
 * это не проверить, не сверив даты запроса с названным периодом. Сверяются литералы дат в кавычках.
 */
final class SqlPeriod
{
    /**
     * Даты ГГГГ-ММ-ДД в кавычках запроса, по возрастанию, без повторов.
     *
     * @return list<string>
     */
    public static function datesIn(string $sql): array
    {
        preg_match_all("/'(\d{4}-\d{2}-\d{2})'/", $sql, $found);
        $dates = [];

        foreach ($found[1] ?? [] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

            if ($parsed !== false && $parsed->format('Y-m-d') === $date) {
                $dates[$date] = $date;
            }
        }

        sort($dates);

        return array_values($dates);
    }

    /**
     * Период, который запрос реально покрывает по своим датам: от самой ранней до самой поздней (без правой границы,
     * если она записана строгим «<»).
     *
     * @return array{start: string, end: string, named: null}|null
     */
    public static function derivedFrom(string $sql): ?array
    {
        $dates = self::datesIn($sql);

        if ($dates === []) {
            return null;
        }

        $first = $dates[0];
        $last = $dates[count($dates) - 1];

        if (preg_match("/<\s*'".preg_quote($last, '/')."'/", $sql) === 1 && $last > $first) {
            $last = self::shift($last, -1);
        }

        return ['start' => $first, 'end' => max($first, $last), 'named' => null];
    }

    /**
     * Что не так с периодом плана; null — всё сходится.
     *
     * `hard` — расхождение с периодом, выбранным человеком на панели: его нельзя смягчить. Иначе расхождение мягкое:
     * после исчерпания исправлений ответ строится по датам самого запроса, и период в нём называется по ним.
     *
     * @param  array{start: string, end: string}|null  $override
     * @return array{message: string, hard: bool}|null
     */
    public static function mismatch(SqlPlan $plan, ?array $override): ?array
    {
        $sql = (string) $plan->sql;
        $dates = self::datesIn($sql);

        if ($override !== null) {
            $period = $plan->period;

            if ($period === null || $period['start'] !== $override['start'] || $period['end'] !== $override['end']) {
                return ['message' => "Человек выбрал на панели период {$override['start']} — {$override['end']}. Поставь period.start и period.end ровно такими и считай за этот период.", 'hard' => true];
            }
        }

        $period = $plan->period;

        if ($period === null) {
            return $dates === []
                ? null
                : ['message' => 'В SQL есть даты ('.implode(', ', $dates).'), а period=null. Укажи period с теми же датами (или убери условие по дате, если нужно «за всё время»).', 'hard' => $override !== null];
        }

        if ($dates === []) {
            return ['message' => "Период задан ({$period['start']} — {$period['end']}), а в SQL нет явных дат. Запиши условие по колонке даты литералами: date >= '{$period['start']}' AND date < '".self::shift($period['end'], 1)."'.", 'hard' => $override !== null];
        }

        $first = $dates[0];
        $last = $dates[count($dates) - 1];
        $endInclusive = $period['end'];
        $endExclusive = self::shift($period['end'], 1);

        $exclusive = preg_match("/<\s*'".preg_quote($last, '/')."'/", $sql) === 1;
        if ($first !== $period['start'] || $last !== ($exclusive ? $endExclusive : $endInclusive)) {
            return ['message' => 'Даты в SQL ('.implode(', ', $dates)."), а period = {$period['start']} — {$period['end']}. Они должны совпадать: начало — {$period['start']}, конец — {$period['end']} включительно (или {$endExclusive} при строгом «<»).", 'hard' => $override !== null];
        }

        return null;
    }

    /**
     * Относительные периоды, названные в вопросе словами: «вчера», «на этой неделе», «в прошлом месяце», «за последние 14 дней».
     * Каждому нужна своя величина в ответе; одно и то же слово дважды считается один раз.
     *
     * @return list<string>
     */
    public static function relativePhrases(string $question): array
    {
        $text = str_replace('ё', 'е', mb_strtolower($question));
        $patterns = [
            'позавчера' => '/(?<![\p{L}])позавчера/u',
            'вчера' => '/(?<![\p{L}])(?<!по)вчера/u',
            'сегодня' => '/(?<![\p{L}])сегодня/u',
            'эта неделя' => '/(?:на|за|в)\s+(?:эт\p{L}+|текущ\p{L}+)\s+недел/u',
            'прошлая неделя' => '/(?:на|за|в)\s+прошл\p{L}+\s+недел/u',
            'этот месяц' => '/(?:на|за|в)\s+(?:эт\p{L}+|текущ\p{L}+)\s+месяц/u',
            'прошлый месяц' => '/(?:на|за|в)\s+прошл\p{L}+\s+месяц/u',
            'этот год' => '/(?:на|за|в)\s+(?:эт\p{L}+|текущ\p{L}+)\s+год/u',
            'прошлый год' => '/(?:на|за|в)\s+прошл\p{L}+\s+год/u',
        ];
        $found = [];

        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = $name;
            }
        }

        preg_match_all('/последн\p{L}+\s+(\d+)\s+(?:дн|недел|месяц)/u', $text, $sliding);

        foreach (array_unique($sliding[0]) as $phrase) {
            $found[] = $phrase;
        }

        return $found;
    }

    /** @param array{last_date?: ?string, last_day_complete?: bool} $window */
    public static function lastCompleteDate(array $window, string $today): string
    {
        $through = min($window['last_date'] ?? $today, $today);

        return $through === $today || ! ($window['last_day_complete'] ?? true) ? self::shift($through, -1) : $through;
    }

    public static function shift(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    /**
     * «1–22 декабря» в тексте модели, когда данные есть по 10 декабря, читается как посчитанный период. Конец такого
     * диапазона в последнем месяце данных заменяется на последний день; другие даты не трогаются.
     */
    public static function clampDays(string $text, ?string $last): string
    {
        if ($last === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $last, $end) !== 1) {
            return $text;
        }

        $months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
        $pattern = '/(?<![\d.])(\d{1,2}\s*[–—-]\s*|с\s+\d{1,2}\s+по\s+|по\s+)(\d{1,2})(\s+('.implode('|', $months).')(?:\s+(\d{4}))?)/iu';

        return (string) preg_replace_callback($pattern, static function (array $match) use ($months, $end): string {
            $month = array_search(mb_strtolower($match[4]), $months, true) + 1;
            $year = isset($match[5]) && $match[5] !== '' ? (int) $match[5] : (int) $end[1];

            if ($year !== (int) $end[1] || $month !== (int) $end[2] || (int) $match[2] <= (int) $end[3]) {
                return $match[0];
            }

            return $match[1].(int) $end[3].$match[3];
        }, $text);
    }
}
