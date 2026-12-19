<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Разбор периодов анализа.
 *
 * Вынесен из инструментов, чтобы «прошлый квартал» означал одно и то же
 * в отчёте о выручке, в сравнении периодов и в поиске аномалий.
 * Расхождение границ между инструментами — источник противоречивых цифр
 * в одном ответе, а значит и недоверия к агенту.
 */
final class PeriodResolver
{
    public const MAX_RANGE_DAYS = 1830; // ~5 лет

    /**
     * Скользящие окна: их можно подвинуть за данными, сохранив длину.
     *
     * «Последние 30 дней» — это про свежесть и про длину окна, а не про
     * конкретные тридцать дат. При отставании выгрузки правильный ответ —
     * тридцать последних дней, по которым есть данные, а не восемнадцать
     * уцелевших: восемнадцать дней выручки под заголовком «за 30 дней»
     * занижают итог и ломают сравнение с прошлым периодом.
     *
     * Календарные периоды сюда не входят. «Текущий месяц» и «прошлый месяц»
     * названы по границам календаря, и сдвинутый на двенадцать дней август
     * августом быть перестанет — такие окна только обрезаются по хвосту.
     */
    private const SHIFTABLE = [
        'today', 'yesterday', 'last_7_days', 'last_30_days', 'last_90_days', 'last_12_months',
    ];

    /**
     * Актуальность витрины — необязательная зависимость.
     *
     * Без неё резольвер остаётся тем же чистым календарём, что и раньше:
     * подгонять окно не к чему, и оно возвращается как есть. Именно это
     * и нужно там, где резольвер создают напрямую, без контейнера.
     */
    public function __construct(
        private readonly ?DataFreshnessProbe $freshness = null,
    ) {}

    /** Чьи границы считать «загруженными»: продаж или заказов. */
    private string $dataset = 'sales';

    /**
     * Резольвер, подгоняющий окна под границы другой таблицы.
     *
     * Заказы лежат в витрине со своим ходом: их последний день — 13 августа, продаж — 28 сентября.
     * Окно «последние 30 дней» по границам продаж попадало в пустоту, и вопрос о заказах отвечался
     * «заказов за период нет — это достоверный результат», при 176 796 заказах в таблице.
     */
    public function forDataset(string $dataset): self
    {
        $copy = clone $this;
        $copy->dataset = $dataset === 'orders' ? 'orders' : 'sales';

        return $copy;
    }

    /**
     * Границы данных таблицы со своим календарём: от первой до последней даты в ней.
     *
     * Без доступной витрины — null, и вызывающий берёт обычный «всё загруженное».
     *
     * @return array{start: string, end: string}|null
     */
    public function loadedRange(string $table): ?array
    {
        if ($this->freshness === null) {
            return null;
        }

        try {
            $range = $this->freshness->tableRange($table);
        } catch (\Throwable $e) {
            $this->reportUnavailable('loaded range of '.$table, $e);

            return null;
        }

        return $range['first'] !== null && $range['last'] !== null ? ['start' => $range['first'], 'end' => $range['last']] : null;
    }

    /**
     * @return array<int, string>
     */
    public function availablePeriods(): array
    {
        return [
            'today', 'yesterday', 'last_7_days', 'last_30_days', 'last_90_days',
            'this_week', 'last_week', 'this_month', 'last_month',
            'this_quarter', 'last_quarter', 'this_year', 'last_year', 'last_12_months', 'all_time',
        ];
    }

    /**
     * Определить границы периода.
     *
     * Именованный период имеет приоритет над явными датами. Если не указано
     * ничего — берётся последний месяц, и это отражается в поле label,
     * чтобы агент сообщил пользователю, за какой период на самом деле ответ.
     *
     * @return array{start: string, end: string, label: string, days: int}
     */
    public function resolve(?string $period, ?string $start = null, ?string $end = null): array
    {
        if ($period !== null && $period !== '') {
            return $this->alignToData($this->named($period), $period);
        }

        $hasStart = $start !== null && $start !== '';
        $hasEnd = $end !== null && $end !== '';

        // Явные даты не подгоняются: их назвал спрашивающий, и сдвигать
        // чужой отрезок под выгрузку — значит отвечать не о том, о чём
        // спросили. О неполноте такого периода сообщает periodWarning().
        if ($hasStart && $hasEnd) {
            return $this->explicit($start, $end);
        }

        if ($hasStart || $hasEnd) {
            throw InvalidAnalyticsQueryException::invalidPeriod(
                'нужно указать обе границы: period_start и period_end',
            );
        }

        $range = $this->named('last_30_days');
        $range['label'] = 'последние 30 дней (период не был указан)';

        return $this->alignToData($range, null);
    }

    /**
     * Окно ровно таким, каким его назвал спрашивающий, без подгонки под загруженные данные.
     *
     * Нужно, чтобы сказать «запрошено вот это, а в данных вот это» и не подменять одно другим молча: `resolve()` сдвигает
     * скользящие окна к последнему загруженному дню, а о том, что запрошенного дня в данных нет, узнать после этого нельзя.
     *
     * @return array{start: string, end: string, label: string, days: int}|null null — период не читается
     */
    public function requestedWindow(?string $period, ?string $start = null, ?string $end = null): ?array
    {
        try {
            if ($period !== null && $period !== '') {
                return $this->named($period);
            }

            if ($start !== null && $start !== '' && $end !== null && $end !== '') {
                return $this->explicit($start, $end);
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Названия месяцев — основами, чтобы падеж не имел значения.
     */
    private const MONTH_STEMS = [
        'январ' => 1, 'феврал' => 2, 'март' => 3, 'апрел' => 4, 'ма' => 5, 'июн' => 6,
        'июл' => 7, 'август' => 8, 'сентябр' => 9, 'октябр' => 10, 'ноябр' => 11, 'декабр' => 12,
    ];

    /**
     * Месяцы, названные в вопросе, — готовыми диапазонами.
     *
     * «Сравни июль и август» прежде не распознавалось вовсе: планировщик брал
     * окно по умолчанию в тридцать дней, август в выборку не попадал, и ответ
     * выходил «данных по августу нет» — при загруженном августе.
     *
     * Назван год — берётся он: «февраль 2025» — это февраль 2025-го. Год
     * прежде отбрасывался молча, и вопрос про февраль 2025 отвечался цифрами
     * февраля 2026 под подписью «2025» — верное на вид число за другой период.
     * Не назван — берётся последнее вхождение месяца, не позже последней
     * загруженной даты: спросить про июль в августе означает спросить про
     * июль этого года, а не про июль следующего.
     *
     * «Ма» намеренно проверяется последним и целым словом: основа из двух
     * букв совпадает с началом слишком многого — «маржа», «магазин»,
     * «маленький».
     *
     * @return list<array{start: string, end: string, label: string, days: int}>
     */
    public function monthsNamedIn(string $question): array
    {
        [$spans, $rest] = $this->scanExplicitSpans($question);

        // Месяцы с названным годом уже разобраны точно, а их слова из текста
        // убраны: иначе тот же месяц нашёлся бы второй раз — с чужим годом.
        $explicit = array_values(array_filter(
            $spans,
            static fn (array $span): bool => $span['kind'] === 'month',
        ));

        $q = mb_strtolower($rest);
        $anchorDate = $this->anchorDate();

        $found = [];

        foreach (self::MONTH_STEMS as $stem => $number) {
            $pattern = $stem === 'ма'
                ? '/(?<![\p{L}])ма[йея](?![\p{L}])/u'
                : '/(?<![\p{L}])'.$stem.'/u';

            if (preg_match($pattern, $q) !== 1) {
                continue;
            }

            $year = (int) $anchorDate->format('Y');

            if ($number > (int) $anchorDate->format('n')) {
                $year--;
            }

            $start = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $number)));
            $end = $start->modify('last day of this month');

            $found[$number] = $this->alignToData(
                $this->build($start->format('Y-m-d'), $end->format('Y-m-d'), $this->monthLabel($number, $year)),
                'named_month',
            );
        }

        ksort($found);

        $months = [...array_values($found), ...$explicit];
        usort($months, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $months;
    }

    /**
     * Дата, которой не существует, если она названа в вопросе.
     *
     * «Выручка за 30 февраля» иначе превращалась в выручку за начало марта:
     * календарь молча переносит несуществующий день, и число выходит верным
     * для другой даты. Возвращается то, что написал спрашивающий.
     */
    public static function impossibleDateIn(string $question): ?string
    {
        $q = (string) preg_replace('/\s+/u', ' ', mb_strtolower($question));
        $genitive = implode('|', array_keys(self::MONTH_GENITIVE));

        if (preg_match('/(?<![\p{L}\d])(\d{1,2})\s+('.$genitive.')(?:\s+((?:19|20)\d{2}))?/u', $q, $m) === 1) {
            $day = (int) $m[1];
            $month = self::MONTH_GENITIVE[$m[2]];
            $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;

            // Без года 29 февраля возможно — в високосном. Невозможно всегда
            // только то, что больше 29 у февраля и больше числа дней у прочих.
            $limit = $year === null
                ? ($month === 2 ? 29 : cal_days_in_month(CAL_GREGORIAN, $month, 2024))
                : cal_days_in_month(CAL_GREGORIAN, $month, $year);

            if ($day < 1 || $day > $limit) {
                return trim($m[0]);
            }
        }

        if (preg_match('/(?<![\d.])(\d{1,2})\.(\d{1,2})\.((?:19|20)\d{2})(?![\d])/u', $q, $m) === 1
            && ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return $m[0];
        }

        return null;
    }

    /**
     * Календарные отрезки, которые спрашивающий назвал явно.
     *
     * Год, квартал, месяц с годом, один день и диапазон дат. Прежде их не
     * понимал никто: «за 2025 год» превращалось в скользящие двенадцать
     * месяцев, «первый квартал» — в отбор товаров, название которых
     * начинается на «первый», а «с 1 по 15 июня» — в весь июнь. Все три
     * ответа выглядели уверенно и относились к другому периоду.
     *
     * Год у дня, диапазона и квартала не назван — берётся последнее
     * вхождение не позже последней загруженной даты, как у месяцев.
     *
     * @return list<array{kind: string, start: string, end: string, label: string, days: int, pos: int}>
     */
    public function explicitSpansIn(string $question): array
    {
        return $this->scanExplicitSpans($question)[0];
    }

    /**
     * Все периоды, названные в вопросе, одним списком: календарные отрезки, месяцы, половины месяца и относительные дни.
     *
     * Единственное место, где складываются четыре источника. Половина месяца забирает свой месяц себе: целый месяц
     * рядом с ней склеил бы две половины обратно в одно число. Результат отсортирован по началу; у каждого отрезка
     * есть `kind` (`year`, `quarter`, `month`, `range`, `day`, `half`) и подпись для ответа.
     *
     * `explicitSpansIn` и `monthsNamedIn` остаются прежними: их вызывают в десятках мест как «период назван?», и
     * половины месяца с относительными днями меняли бы ответ там, где раньше они разбирались отдельно.
     *
     * @return list<array<string, mixed>>
     */
    public function namedSpansIn(string $question): array
    {
        $halves = $this->monthHalvesIn($question);
        $consumedMonths = array_column($halves, 'parent_month');

        $spans = array_values(array_filter(
            $this->explicitSpansIn($question),
            static fn (array $span): bool => $span['kind'] !== 'month',
        ));

        foreach ($this->monthsNamedIn($question) as $month) {
            $month = ['kind' => 'month'] + $month;

            if (in_array(substr($month['start'], 0, 7), $consumedMonths, true)) {
                continue;
            }

            $spans[] = $month;
        }

        $spans = [...$spans, ...$halves, ...$this->relativeDaysIn($question)];

        usort($spans, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);

        return $spans;
    }

    /**
     * Какая половина месяца названа: «первая половина октября», «первую и вторую половину октября», «первая
     * половина октября и вторая» (месяц у второй не повторён — он тот же), «1-я половина октября 2025».
     *
     * Первая половина — с 1-го по 15-е, вторая — с 16-го до конца месяца. Год не назван — последнее вхождение месяца не
     * позже загруженной даты, как у `monthsNamedIn`. Подгонка под загруженные данные — общая с остальными названными
     * отрезками: половина, целиком лежащая за данными, возвращается как есть (пустота и есть ответ), а не пропадает.
     * Порядковое слово без «половины» («первый квартал», «вторая неделя», «первого октября» — дата) половиной не
     * считается; без названного месяца половина не определена.
     *
     * @return list<array{kind: string, start: string, end: string, label: string, days: int, shifted: bool, pos: int, parent_month: string}>
     */
    public function monthHalvesIn(string $question): array
    {
        $q = (string) preg_replace('/\s+/u', ' ', mb_strtolower($question));
        $q = (string) preg_replace_callback(
            '/(?<![\p{L}\d.,\-])([12])\s*-?\s*(?:я|ая|ую|й|ой|ю|е|ое)?\s+(?=половин\p{L}*)/u',
            static fn (array $m): string => $m[1] === '1' ? 'перв ' : 'втор ',
            $q,
        );

        $ending = '(?:ая|ую|ой|ое|ые|ых|ым|ого|ому|ом|ый)?';
        $monthWord = '(?:(?:январ|феврал|март|апрел|июн|июл|август|сентябр|октябр|ноябр|декабр)\p{L}*|ма[йея](?![\p{L}]))';
        $pattern = '/(?<![\p{L}\d])(перв|втор)('.$ending.')(?![\p{L}])(\s+половин\p{L}*)?(?:\s+(?:за\s+)?(?:месяца\s+)?('.$monthWord.')(?:\s+((?:19|20)\d{2}))?)?/u';

        if (preg_match_all($pattern, $q, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $mentions = [];
        $previousEnd = null;

        foreach ($found as $set) {
            $named = ($set[3][0] ?? '') !== '';
            $monthText = ($set[4][0] ?? '') !== '' ? $set[4][0].(($set[5][0] ?? '') !== '' ? ' '.$set[5][0] : '') : null;
            $offset = $set[0][1];
            $after = substr($q, $offset + strlen($set[0][0]));
            $between = $previousEnd === null ? null : substr($q, $previousEnd, $offset - $previousEnd);
            $connected = $between !== null && preg_match('/^\s*(?:,|и|а|или|со|с|к|против|vs)?\s*(?:за\s+)?$/u', $between) === 1;
            $introducesNamedHalf = preg_match('/^\s*(?:,|и|а|или)\s*(?:за\s+)?(?:перв|втор)\p{L}*\s+половин/u', $after) === 1;
            $endsCleanly = preg_match('/^\s*(?:$|[,.;:?!)]|(?:и|а|или|за|по|в|во|на|к|с|со|против|vs|для|от|до)(?![\p{L}]))/u', $after) === 1;
            $feminine = in_array($set[2][0] ?? '', ['', 'ая', 'ую', 'ой'], true);

            $accepted = match (true) {
                $named => true,
                $monthText === null => $introducesNamedHalf || ($connected && $endsCleanly),
                default => $connected && $feminine,
            };

            if (! $accepted) {
                continue;
            }

            $mentions[] = ['which' => $set[1][0] === 'перв' ? 1 : 2, 'month' => $monthText, 'pos' => $offset];
            $previousEnd = $offset + strlen($set[0][0]);
        }

        if ($mentions === [] || array_filter($mentions, static fn (array $mention): bool => $mention['month'] !== null) === []) {
            return [];
        }

        // Месяц у половины без названия — месяц ближайшей названной: следующей, а если следующей нет, предыдущей.
        foreach ($mentions as $index => $mention) {
            if ($mention['month'] !== null) {
                continue;
            }

            for ($next = $index + 1; $next < count($mentions); $next++) {
                if ($mentions[$next]['month'] !== null) {
                    $mentions[$index]['month'] = $mentions[$next]['month'];

                    continue 2;
                }
            }

            for ($previous = $index - 1; $previous >= 0; $previous--) {
                if ($mentions[$previous]['month'] !== null) {
                    $mentions[$index]['month'] = $mentions[$previous]['month'];

                    continue 2;
                }
            }
        }

        $anchor = $this->anchorDate();
        $genitive = array_flip(self::MONTH_GENITIVE);
        $halves = [];
        $seen = [];

        foreach ($mentions as $mention) {
            if (preg_match('/^(\p{L}+)(?:\s+((?:19|20)\d{2}))?$/u', (string) $mention['month'], $parts) !== 1) {
                continue;
            }

            $month = $this->monthOfWord($parts[1]);

            if ($month === null) {
                continue;
            }

            $year = ($parts[2] ?? '') !== '' ? (int) $parts[2] : $this->latestYearFor($month, 1, $anchor);
            $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
            $last = $first->modify('last day of this month');
            [$start, $end] = $mention['which'] === 1
                ? [$first, $first->modify('+14 days')]
                : [$first->modify('+15 days'), $last];

            if (isset($seen[$start->format('Y-m-d')])) {
                continue;
            }

            $seen[$start->format('Y-m-d')] = true;
            $span = $this->calendarSpan(
                'half',
                $start->format('Y-m-d'),
                $end->format('Y-m-d'),
                sprintf('%d–%d %s %d', (int) $start->format('j'), (int) $end->format('j'), $genitive[$month], $year),
            );

            $halves[] = $span + ['pos' => $mention['pos'], 'parent_month' => $first->format('Y-m')];
        }

        return $halves;
    }

    /**
     * Относительные дни, названные в вопросе: «вчера и позавчера», «сегодня и вчера», «позавчера, вчера и сегодня»
     * (по одному окну на день) и «последние 3 дня без сегодня» (одно окно, кончающееся вчера).
     *
     * Один названный день сюда не попадает: «вчера» — именованный период `yesterday`. Дни считаются от одного
     * основания, а не каждый от своего сдвига: при отставании выгрузки «сегодня» и «вчера» оба сдвинулись бы на
     * последний загруженный день и стали одним числом. Основание — самый поздний из названных дней, подогнанный под
     * данные, остальные лежат от него на столько же дней, на сколько в календаре. Окно «без сегодня» подгоняется под
     * данные как любое скользящее: длина сохраняется, подмена названа в подписи.
     *
     * @return list<array<string, mixed>>
     */
    public function relativeDaysIn(string $question): array
    {
        $q = (string) preg_replace('/\s+/u', ' ', mb_strtolower($question));
        $spans = [];

        $numbers = ['один' => 1, 'одну' => 1, 'два' => 2, 'две' => 2, 'три' => 3, 'четыре' => 4, 'пять' => 5, 'шесть' => 6,
            'семь' => 7, 'восемь' => 8, 'девять' => 9, 'десять' => 10, 'четырнадцать' => 14, 'тридцать' => 30];
        $number = '(\d{1,3}|'.implode('|', array_keys($numbers)).')';
        $excluding = '(?:без|кроме|исключая|не\s+считая|не\s+включая|не\s+учитывая)\s+(?:сегодня\p{L}*(?:\s+дн\p{L}*)?|текущ\p{L}*\s+дн\p{L}*|этого\s+дня)';

        // «Последние 3 дня без сегодня»: окно из N полных дней, кончающееся вчера.
        $pattern = '/(?<![\p{L}])(?:за\s+)?последн\p{L}*\s+(?:'.$number.'\s+)?(дн\p{L}*|день|недел\p{L}*)\s*,?\s*'.$excluding.'/u';

        if (preg_match_all($pattern, $q, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($all as $set) {
                $isWeeks = str_starts_with($set[2][0], 'недел');
                $count = ($set[1][0] ?? '') === '' ? null : (ctype_digit($set[1][0]) ? (int) $set[1][0] : ($numbers[$set[1][0]] ?? null));

                if ($count === null && ! $isWeeks) {
                    continue;
                }

                $length = ($count ?? 1) * ($isWeeks ? 7 : 1);

                if ($length < 1 || $length > 366) {
                    continue;
                }

                $end = Carbon::now()->copy()->subDay()->format('Y-m-d');
                $start = (new DateTimeImmutable($end))->modify('-'.($length - 1).' days')->format('Y-m-d');
                $label = sprintf('последние %d %s без сегодня', $length, $this->daysWord($length));
                $range = $this->alignToData($this->build($start, $end, $label), null);

                $spans[] = ['kind' => 'range'] + $range + ['pos' => $set[0][1]];
                $q = substr_replace($q, str_repeat(' ', strlen($set[0][0])), $set[0][1], strlen($set[0][0]));
            }
        }

        // Несколько относительных дней: по окну на каждый.
        $offsets = ['today' => 0, 'yesterday' => -1, 'before' => -2];
        $words = ['today' => 'сегодня', 'yesterday' => 'вчера', 'before' => 'позавчера'];
        $kinds = [];

        foreach (['today' => 'сегодня\p{L}*', 'yesterday' => 'вчера\p{L}*', 'before' => 'позавчера\p{L}*'] as $kind => $stem) {
            if (preg_match('/(?<![\p{L}])'.$stem.'/u', $q, $m, PREG_OFFSET_CAPTURE) === 1) {
                $kinds[$kind] = $m[0][1];
            }
        }

        if (count($kinds) >= 2) {
            $latest = array_key_exists('today', $kinds) ? 'today' : 'yesterday';
            $base = $this->resolve($latest);
            $carried = array_intersect_key($base, array_flip(['shifted', 'requested_label', 'shift_days', 'partial_days_excluded']));

            foreach ($kinds as $kind => $position) {
                $date = (new DateTimeImmutable($base['start']))->modify(($offsets[$kind] - $offsets[$latest]).' days')->format('Y-m-d');
                $day = $kind === $latest ? $base : [...$this->build($date, $date, $words[$kind]), ...$carried];
                $day['label'] = $words[$kind].($day['shifted'] ? ' (по загруженным данным: '.$date.')' : '');

                $spans[] = ['kind' => 'day'] + $day + ['pos' => $position];
            }
        }

        usort($spans, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $spans;
    }

    private function daysWord(int $count): string
    {
        if ($count % 10 === 1 && $count % 100 !== 11) {
            return 'день';
        }

        return in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true) ? 'дня' : 'дней';
    }

    private const MONTH_GENITIVE = [
        'января' => 1, 'февраля' => 2, 'марта' => 3, 'апреля' => 4, 'мая' => 5, 'июня' => 6,
        'июля' => 7, 'августа' => 8, 'сентября' => 9, 'октября' => 10, 'ноября' => 11, 'декабря' => 12,
    ];

    private const QUARTER_STEMS = ['перв' => 1, 'втор' => 2, 'трет' => 3, 'четвёрт' => 4, 'четверт' => 4];

    private const ROMAN_QUARTERS = ['i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4];

    /**
     * Слова, после которых четырёхзначное число — не год, а величина.
     */
    private const NOT_A_YEAR_AFTER = 'руб|₽|р\b|шт|штук|единиц|кг|л\b|мл|грамм|товар|позиц|человек|клиент|заказ|чек|%|процент|тыс|млн|евро|долл|дней|день|мес|недел|минут|час';

    /**
     * @return array{0: list<array{kind: string, start: string, end: string, label: string, days: int, pos: int}>, 1: string}
     *                                                                                                                        найденные отрезки и текст вопроса без них
     */
    private function scanExplicitSpans(string $question): array
    {
        $q = (string) preg_replace('/\s+/u', ' ', mb_strtolower($question));
        $anchor = $this->anchorDate();
        $spans = [];

        $genitive = implode('|', array_keys(self::MONTH_GENITIVE));
        $monthWord = '(?:(?:январ|феврал|март|апрел|июн|июл|август|сентябр|октябр|ноябр|декабр)\p{L}*|ма[йея](?![\p{L}]))';

        $group = static fn (array $g, int $i): ?string => isset($g[$i]) && $g[$i] !== '' ? $g[$i] : null;

        /**
         * Найти все вхождения шаблона, превратить каждое в отрезок и вырезать
         * из текста: следующий шаблон не должен разобрать то же место заново.
         */
        $take = function (string $pattern, callable $make) use (&$q, &$spans): void {
            if (preg_match_all($pattern, $q, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
                return;
            }

            foreach ($all as $set) {
                $groups = array_map(static fn (array $g): string => $g[0], $set);
                $span = $make($groups);

                if ($span === null) {
                    continue;
                }

                [$whole, $offset] = $set[0];
                $spans[] = $span + ['pos' => $offset];
                $q = substr_replace($q, str_repeat(' ', strlen($whole)), $offset, strlen($whole));
            }
        };

        $year2 = static fn (string $y): int => strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
        $dayLabel = fn (string $date): string => $this->humanDay($date);

        // Диапазон дат: ISO, числовой, словами.
        $take('/(?<!\d)(\d{4})-(\d{2})-(\d{2})\s*(?:по|до|—|–|-)\s*(\d{4})-(\d{2})-(\d{2})(?!\d)/u', function (array $g) use ($dayLabel): ?array {
            if (! checkdate((int) $g[2], (int) $g[3], (int) $g[1]) || ! checkdate((int) $g[5], (int) $g[6], (int) $g[4])) {
                return null;
            }

            $start = sprintf('%04d-%02d-%02d', $g[1], $g[2], $g[3]);
            $end = sprintf('%04d-%02d-%02d', $g[4], $g[5], $g[6]);

            return $start <= $end ? $this->calendarSpan('range', $start, $end, 'с '.$dayLabel($start).' по '.$dayLabel($end)) : null;
        });

        $take('/(?<![\d.])(\d{1,2})[.\/](\d{1,2})[.\/](\d{4}|\d{2})\s*(?:по|до|—|–|-)\s*(\d{1,2})[.\/](\d{1,2})[.\/](\d{4}|\d{2})(?![\d])/u', function (array $g) use ($year2, $dayLabel): ?array {
            [$y1, $y2] = [$year2($g[3]), $year2($g[6])];

            if (! checkdate((int) $g[2], (int) $g[1], $y1) || ! checkdate((int) $g[5], (int) $g[4], $y2)) {
                return null;
            }

            $start = sprintf('%04d-%02d-%02d', $y1, $g[2], $g[1]);
            $end = sprintf('%04d-%02d-%02d', $y2, $g[5], $g[4]);

            return $start <= $end ? $this->calendarSpan('range', $start, $end, 'с '.$dayLabel($start).' по '.$dayLabel($end)) : null;
        });

        // Тире между днями — тот же диапазон, что «по»: «1–7 августа».
        $take('/(?<![\p{L}\d])(\d{1,2})(?:\s+('.$genitive.'))?(?:\s+(?:по|до)\s+|\s*[—–-]\s*)(\d{1,2})\s+('.$genitive.')(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor, $dayLabel): ?array {
            $toMonth = self::MONTH_GENITIVE[$g[4]];
            $fromMonth = ($group($g, 2) !== null) ? self::MONTH_GENITIVE[$g[2]] : $toMonth;
            $year = $group($g, 5) !== null ? (int) $g[5] : $this->latestYearFor($toMonth, (int) $g[3], $anchor, true);

            if (! checkdate($toMonth, (int) $g[3], $year) || ! checkdate($fromMonth, (int) $g[1], $year)) {
                return null;
            }

            $start = sprintf('%04d-%02d-%02d', $year, $fromMonth, $g[1]);
            $end = sprintf('%04d-%02d-%02d', $year, $toMonth, $g[3]);

            return $start <= $end ? $this->calendarSpan('range', $start, $end, 'с '.$dayLabel($start).' по '.$dayLabel($end)) : null;
        });

        $take('/(?<![\p{L}])(?:с|со)\s+('.$monthWord.')\s+по\s+('.$monthWord.')(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor): ?array {
            $from = $this->monthOfWord($g[1]);
            $to = $this->monthOfWord($g[2]);

            if ($from === null || $to === null) {
                return null;
            }

            $year = $group($g, 3) !== null ? (int) $g[3] : $this->latestYearFor($to, null, $anchor);
            $startYear = $from > $to ? $year - 1 : $year;

            $start = sprintf('%04d-%02d-01', $startYear, $from);
            $end = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $to)))->modify('last day of this month')->format('Y-m-d');

            return $this->calendarSpan('range', $start, $end, $this->monthLabel($from, $startYear).' — '.$this->monthLabel($to, $year));
        });

        // «С октября» без конца — от начала месяца до последней загруженной даты. Месяц в родительном падеже: «с ноябрём»
        // («сравни с ноябрём») — предлог другого смысла, он сюда не относится.
        $take('/(?<![\p{L}])(?:с|со)\s+(?:начала\s+)?('.$genitive.')(?![\p{L}])(?!\s+по(?![\p{L}]))(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor, $dayLabel): ?array {
            $month = self::MONTH_GENITIVE[$g[1]];
            $year = $group($g, 2) !== null ? (int) $g[2] : $this->latestYearFor($month, null, $anchor);
            $start = sprintf('%04d-%02d-01', $year, $month);
            $end = $anchor->format('Y-m-d');

            return $start <= $end ? $this->calendarSpan('range', $start, $end, 'с '.$dayLabel($start).' по '.$dayLabel($end)) : null;
        });

        // «За квартал по 28 сентября»: от начала квартала, в котором стоит названная дата, по неё саму. Без
        // этого правила «28 сентября» разбиралось как один день, и ответ был выручкой за день вместо квартала.
        $take('/(?<![\p{L}])(?:за\s+)?(?:текущ\p{L}*\s+|этот\s+|последн\p{L}*\s+)?квартал\s+по\s+(\d{1,2})\s+('.$genitive.')(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor, $dayLabel): ?array {
            $month = self::MONTH_GENITIVE[$g[2]];
            $year = $group($g, 3) !== null ? (int) $g[3] : $this->latestYearFor($month, (int) $g[1], $anchor, true);

            if (! checkdate($month, (int) $g[1], $year)) {
                return null;
            }

            $end = sprintf('%04d-%02d-%02d', $year, $month, $g[1]);
            $start = sprintf('%04d-%02d-01', $year, intdiv($month - 1, 3) * 3 + 1);

            return $this->calendarSpan('range', $start, $end, 'с '.$dayLabel($start).' по '.$dayLabel($end));
        });

        // Один день.
        $take('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/u', function (array $g) use ($dayLabel): ?array {
            if (! checkdate((int) $g[2], (int) $g[3], (int) $g[1])) {
                return null;
            }

            $date = sprintf('%04d-%02d-%02d', $g[1], $g[2], $g[3]);

            return $this->calendarSpan('day', $date, $date, $dayLabel($date));
        });

        $take('/(?<![\d.])(\d{1,2})\.(\d{1,2})\.(\d{4})(?![\d])/u', function (array $g) use ($dayLabel): ?array {
            if (! checkdate((int) $g[2], (int) $g[1], (int) $g[3])) {
                return null;
            }

            $date = sprintf('%04d-%02d-%02d', $g[3], $g[2], $g[1]);

            return $this->calendarSpan('day', $date, $date, $dayLabel($date));
        });

        $take('/(?<![\d.])(0?[1-9]|1[0-2])\.((?:19|20)\d{2})(?![\d.])/u', function (array $g): ?array {
            $start = sprintf('%04d-%02d-01', $g[2], $g[1]);
            $end = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');

            return $this->calendarSpan('month', $start, $end, $this->monthLabel((int) $g[1], (int) $g[2]));
        });

        $take('/(?<![\p{L}\d])(\d{1,2})\s+('.$genitive.')(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor, $dayLabel): ?array {
            $month = self::MONTH_GENITIVE[$g[2]];
            $year = $group($g, 3) !== null ? (int) $g[3] : $this->latestYearFor($month, (int) $g[1], $anchor, true);

            if (! checkdate($month, (int) $g[1], $year)) {
                return null;
            }

            $date = sprintf('%04d-%02d-%02d', $year, $month, $g[1]);

            return $this->calendarSpan('day', $date, $date, $dayLabel($date));
        });

        // Квартал: словом, цифрой, римской цифрой и латиницей.
        $quarter = function (int $number, ?string $yearText) use ($anchor): array {
            $year = $yearText !== null ? (int) $yearText : $this->latestQuarterYear($number, $anchor);
            $startMonth = ($number - 1) * 3 + 1;
            $start = sprintf('%04d-%02d-01', $year, $startMonth);
            $end = (new DateTimeImmutable($start))->modify('+2 months')->modify('last day of this month')->format('Y-m-d');

            return $this->calendarSpan('quarter', $start, $end, $number.' квартал '.$year);
        };

        // Перечень кварталов: «первого и второго квартала», «1 и 2 кварталы», «первого, второго и третьего квартала».
        // Разбирался только тот, что стоит рядом со словом «квартал», и сравнение двух кварталов получало один.
        $ordinal = '(?:(?:перв|втор|трет|четв[её]рт)\p{L}*|[1-4](?:\s*-?\s*(?:й|го|ых|ом))?)';
        $take('/(?<![\p{L}\d])'.$ordinal.'(?:\s*(?:,|и|или|против|vs)\s*'.$ordinal.')+\s+квартал\p{L}*(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use (&$spans, $quarter): ?array {
            $numbers = [];
            $list = preg_replace('/\s+квартал.*$/u', '', $g[0]);

            if (preg_match_all('/(перв|втор|трет|четв[её]рт)|(?<![\d])([1-4])(?![\d])/u', (string) $list, $found, PREG_SET_ORDER) < 2) {
                return null;
            }

            foreach ($found as $item) {
                $number = ($item[2] ?? '') !== '' ? (int) $item[2] : null;

                if ($number === null) {
                    foreach (self::QUARTER_STEMS as $stem => $value) {
                        if (str_starts_with($item[1], $stem)) {
                            $number = $value;
                        }
                    }
                }

                if ($number !== null && ! in_array($number, $numbers, true)) {
                    $numbers[] = $number;
                }
            }

            if (count($numbers) < 2) {
                return null;
            }

            $year = isset($g[1]) && $g[1] !== '' ? $g[1] : null;
            $first = null;

            foreach ($numbers as $number) {
                $span = $quarter($number, $year);

                if ($first === null) {
                    $first = $span;

                    continue;
                }

                $spans[] = $span + ['pos' => 0];
            }

            return $first;
        });

        // Полугодие: «первое полугодие 2026», «за 2 полугодие 2025». Прежде слово не разбиралось вовсе, и вопрос
        // получал окно по умолчанию — за второе полугодие 2025 приходила выручка с 2 апреля по 28 сентября 2026.
        $take('/(?<![\p{L}\d])(перв|втор|[12])\p{L}*\s*-?\s*(?:й|е|го|ое|ом)?\s*полугоди\p{L}*(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $anchor): ?array {
            $half = in_array($g[1], ['перв', '1'], true) ? 1 : 2;
            $startMonth = $half === 1 ? 1 : 7;
            $year = $group($g, 2) !== null ? (int) $g[2] : $this->latestYearFor($startMonth, 1, $anchor);
            $start = sprintf('%04d-%02d-01', $year, $startMonth);
            $end = $half === 1 ? sprintf('%04d-06-30', $year) : sprintf('%04d-12-31', $year);

            return $this->calendarSpan('range', $start, $end, $half.' полугодие '.$year);
        });

        $take('/(?<![\p{L}])(перв|втор|трет|четв[её]рт)\p{L}*\s+квартал\p{L}*(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $quarter): ?array {
            foreach (self::QUARTER_STEMS as $stem => $number) {
                if (str_starts_with($g[1], $stem)) {
                    return $quarter($number, $group($g, 2));
                }
            }

            return null;
        });

        // «3 квартала» — длина в три квартала, а не третий квартал: множественное
        // число не разбирается, разбор длины окна остаётся за планировщиком.
        $take('/(?<![\p{L}\d])([1-4]|iv|i{1,3})\s*-?\s*(?:й|го|ом)?\s*(?:квартал(?:е|у|ом)?(?![\p{L}])|кв\.)(?:\s+((?:19|20)\d{2}))?/u', function (array $g) use ($group, $quarter): ?array {
            $number = ctype_digit($g[1]) ? (int) $g[1] : (self::ROMAN_QUARTERS[$g[1]] ?? null);

            return $number === null ? null : $quarter($number, $group($g, 2));
        });

        $take('/(?<![\p{L}])q\s*([1-4])(?:\s+((?:19|20)\d{2}))?(?![\d])/u', fn (array $g): array => $quarter((int) $g[1], $group($g, 2)));

        // Месяц с названным годом.
        $take('/(?<![\p{L}])('.$monthWord.')\s+((?:19|20)\d{2})(?!\d)/u', function (array $g): ?array {
            $month = $this->monthOfWord($g[1]);

            return $month === null ? null : $this->monthSpan($month, (int) $g[2]);
        });

        $take('/(?<![\p{L}])('.$monthWord.')\s+(\d{2})\s*(?:г\b|года|году)/u', function (array $g): ?array {
            $month = $this->monthOfWord($g[1]);

            return $month === null ? null : $this->monthSpan($month, 2000 + (int) $g[2]);
        });

        // Годы: диапазон, перечисление, одиночный.
        $take('/(?<![\d.,])(?:с|со)\s+((?:19|20)\d{2})\s+по\s+((?:19|20)\d{2})(?!\d)(?:\s*(?:год\p{L}*|г\b\.?))?/u', function (array $g): ?array {
            return (int) $g[1] <= (int) $g[2]
                ? $this->calendarSpan('range', $g[1].'-01-01', $g[2].'-12-31', $g[1].'–'.$g[2].' годы')
                : null;
        });

        $take('/(?<![\d.,])((?:19|20)\d{2})((?:\s*(?:,|и|или|против|vs|к)\s*(?:19|20)\d{2})+)(?!\d)(?:\s*(?:год\p{L}*|г\b\.?))?/u', function (array $g) use (&$spans): ?array {
            preg_match_all('/(?:19|20)\d{2}/', $g[0], $years);
            $first = null;

            foreach ($years[0] as $year) {
                $span = $this->calendarSpan('year', $year.'-01-01', $year.'-12-31', $year.' год');

                if ($first === null) {
                    $first = $span;

                    continue;
                }

                $spans[] = $span + ['pos' => 0];
            }

            return $first;
        });

        $take('/(?<![\p{L}\d.,])((?:за|в|во|по|на|с|со|от|до|для|к)\s+)?((?:19|20)\d{2})(?!\d)(\s*(?:год\p{L}*|г\b\.?))?(?!\s*(?:'.self::NOT_A_YEAR_AFTER.'))/u', function (array $g) use ($group): ?array {
            $year = (int) $g[2];
            $preposition = $group($g, 1) !== null;
            $yearWord = $group($g, 3) !== null;

            if (! $yearWord && ! ($preposition && $year >= 2015 && $year <= 2035)) {
                return null;
            }

            return $this->calendarSpan('year', $year.'-01-01', $year.'-12-31', $year.' год');
        });

        usort($spans, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return [$spans, $q];
    }

    private function anchorDate(): DateTimeImmutable
    {
        $anchor = $this->lastAvailableDate();

        return new DateTimeImmutable($anchor === null ? Carbon::now()->format('Y-m-d') : substr($anchor, 0, 10));
    }

    /**
     * Последний год, в котором названные месяц и число ещё не позже якоря.
     *
     * Названное число («8 декабря») — вчерашний день, даже если выгрузка дошла только до 4 декабря: это тот же год, а не прошлый.
     * Прошлый год подставлял вопрос о дне, которого в выгрузке просто ещё нет, и ответ звучал «данные начинаются с сентября».
     * Месяц без числа по-прежнему меряется по выгрузке.
     */
    private function latestYearFor(int $month, ?int $day, DateTimeImmutable $anchor, bool $dayNamed = false): int
    {
        $year = (int) $anchor->format('Y');
        $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day ?? 1);
        $bound = $anchor->format('Y-m-d');

        if ($dayNamed) {
            $bound = max($bound, Carbon::now()->format('Y-m-d'));
            $year = max($year, (int) substr($bound, 0, 4));
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day ?? 1);
        }

        return $candidate > $bound ? $year - 1 : $year;
    }

    private function latestQuarterYear(int $quarter, DateTimeImmutable $anchor): int
    {
        return $this->latestYearFor(($quarter - 1) * 3 + 1, 1, $anchor);
    }

    private function monthOfWord(string $word): ?int
    {
        foreach (self::MONTH_STEMS as $stem => $number) {
            if ($stem === 'ма') {
                if (preg_match('/^ма[йея]$/u', $word) === 1) {
                    return $number;
                }

                continue;
            }

            if (str_starts_with($word, $stem)) {
                return $number;
            }
        }

        return null;
    }

    /**
     * @return array{kind: string, start: string, end: string, label: string, days: int}
     */
    private function monthSpan(int $month, int $year): array
    {
        $start = sprintf('%04d-%02d-01', $year, $month);
        $end = (new DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');

        return $this->calendarSpan('month', $start, $end, $this->monthLabel($month, $year));
    }

    private function humanDay(string $date): string
    {
        $genitive = array_flip(self::MONTH_GENITIVE);
        $d = new DateTimeImmutable($date);

        return sprintf('%d %s %d', (int) $d->format('j'), $genitive[(int) $d->format('n')], (int) $d->format('Y'));
    }

    /**
     * Отрезок календаря, приведённый к загруженным данным.
     *
     * Слишком длинный отрезок не отвергается, а обрезается с начала: вопрос
     * «за все годы» должен получить ответ, а не исключение. Обрезка названа
     * в подписи.
     *
     * @return array{kind: string, start: string, end: string, label: string, days: int}
     */
    private function calendarSpan(string $kind, string $start, string $end, string $label): array
    {
        $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;

        if ($days > self::MAX_RANGE_DAYS) {
            $start = (new DateTimeImmutable($end))->modify('-'.(self::MAX_RANGE_DAYS - 1).' days')->format('Y-m-d');
            $label .= ' (последние '.self::MAX_RANGE_DAYS.' дней отрезка)';
        }

        return ['kind' => $kind] + $this->alignToData($this->build($start, $end, $label), 'named_span');
    }

    private function monthLabel(int $number, int $year): string
    {
        $names = [1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
            'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

        return $names[$number].' '.$year;
    }

    /**
     * Подогнать окно под то, что реально загружено в витрину.
     *
     * Витрина наполняется выгрузкой и отстаёт от календаря. Без этой подгонки
     * окно уходит в будущее относительно данных, и получаются два разных
     * вранья. Первое — отказ: «последние 7 дней» при отставании в 12 дней
     * не пересекаются с данными вовсе, и агент отвечает «продаж нет» при
     * полной витрине. Второе тише и хуже: «последние 90 дней» пересекаются
     * частично, пустой хвост считается настоящими нулями, и ABC/XYZ объявляет
     * нерегулярным весь ассортимент до единой позиции — включая те, что
     * продаются каждую неделю.
     *
     * Скользящее окно едет назад целиком, сохраняя длину, — сравнение
     * с предыдущим периодом остаётся сопоставимым. Календарное только
     * обрезается по хвосту: сдвинутый «прошлый месяц» перестал бы быть
     * месяцем. В обоих случаях подмена названа в label: окно, изменённое
     * молча, — ровно та ошибка, от которой это лечит.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $range
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function alignToData(array $range, ?string $period): array
    {
        $lastAvailable = $this->lastAvailableDate();

        if ($lastAvailable === null || $lastAvailable === '') {
            return $range;
        }

        $last = substr($lastAvailable, 0, 10);
        $complete = $this->completeThroughDate($last);
        $shiftable = $period === null || $period === '' || in_array($period, self::SHIFTABLE, true);

        if ($shiftable) {
            // Окно из одного дня («сегодня», «вчера») на неполный день не подменяется предыдущим:
            // день остаётся тем, о котором спросили, а его неполнота называется в ответе.
            $target = $range['days'] === 1 ? $last : $complete;

            if ($range['end'] <= $target) {
                return $range;
            }

            $end = new DateTimeImmutable($target);
            $start = $end->modify('-'.($range['days'] - 1).' days');
            $skipped = $this->daysAfter($target, $last);

            return $this->withSkippedDays($this->markShifted(
                $this->build(
                    $start->format('Y-m-d'),
                    $target,
                    $skipped === []
                        ? sprintf('%s по загруженным данным (по %s)', $range['label'], $target)
                        : sprintf('%s по загруженным полным дням (по %s; неполный день %s не учтён)', $range['label'], $target, implode(', ', $skipped)),
                ),
                $range['label'],
                $range['end'],
                $range['start'],
            ), $skipped);
        }

        // Явно названное окно внутри загруженного не трогается; если оно захватило неполный день,
        // это видно по `provenance.checks` результата и называется в ответе.
        if ($range['end'] <= $last) {
            return $range;
        }

        if ($range['start'] > $last) {
            // Календарное окно целиком за пределами данных: пустота — это
            // и есть ответ, и подменять его соседним месяцем нельзя.
            return $range;
        }

        $cut = $range['start'] <= $complete ? $complete : $last;
        $skipped = $this->daysAfter($cut, $last);

        return $this->withSkippedDays($this->markShifted(
            $this->build(
                $range['start'],
                $cut,
                $skipped === []
                    ? sprintf('%s, урезано до загруженных данных (по %s)', $range['label'], $cut)
                    : sprintf('%s, урезано до загруженных полных дней (по %s; неполный день %s не учтён)', $range['label'], $cut, implode(', ', $skipped)),
            ),
            $range['label'],
            $range['end'],
            $range['start'],
        ), $skipped);
    }

    /**
     * Пометить окно днями, которые не вошли в него как неполные.
     *
     * @param  array<string, mixed>  $range
     * @param  list<string>  $skipped
     * @return array<string, mixed>
     */
    private function withSkippedDays(array $range, array $skipped): array
    {
        return $skipped === [] ? $range : $range + ['partial_days_excluded' => $skipped];
    }

    /**
     * Последняя дата с данными, либо null, если её негде взять.
     *
     * Недоступная витрина не должна ронять разбор периода: без даты окно
     * остаётся календарным, а о недоступности источника скажет сам инструмент.
     */
    private function firstAvailableDate(): ?string
    {
        if ($this->freshness === null) {
            return null;
        }

        try {
            $first = $this->dataset === 'orders' ? ($this->freshness->ordersRange()['first'] ?? null) : $this->freshness->probe()['sales_first_date'];

            return is_string($first) && $first !== '' ? substr($first, 0, 10) : null;
        } catch (\Throwable $e) {
            $this->reportUnavailable('first available date', $e);

            return null;
        }
    }

    private function lastAvailableDate(): ?string
    {
        if ($this->freshness === null) {
            return null;
        }

        try {
            return $this->dataset === 'orders' ? ($this->freshness->ordersRange()['last'] ?? null) : $this->freshness->probe()['sales_last_date'];
        } catch (\Throwable $e) {
            $this->reportUnavailable('last available date', $e);

            return null;
        }
    }

    /**
     * Последний ПОЛНЫЙ день продаж: не позже последней загруженной даты.
     *
     * Крайний день выгрузки нередко загружен наполовину; окно, закончившееся на нём, занижает итог
     * и даёт ложный минус в сравнении с предыдущим периодом. Определить полноту не удалось —
     * берётся последняя загруженная дата, как и прежде (сбой записан в журнал).
     */
    private function completeThroughDate(string $last): string
    {
        if ($this->dataset !== 'sales' || $this->freshness === null) {
            return $last;
        }

        try {
            $through = $this->freshness->completeThrough();
        } catch (\Throwable $e) {
            $this->reportUnavailable('complete-through date', $e);

            return $last;
        }

        return is_string($through) && $through !== '' && substr($through, 0, 10) <= $last ? substr($through, 0, 10) : $last;
    }

    /**
     * Даты после последнего полного дня и по последний загруженный включительно.
     *
     * @return list<string>
     */
    private function daysAfter(string $complete, string $last): array
    {
        $days = [];
        $day = new DateTimeImmutable($complete);

        while (count($days) < 31) {
            $day = $day->modify('+1 day');

            if ($day->format('Y-m-d') > $last) {
                break;
            }

            $days[] = $day->format('Y-m-d');
        }

        return $days;
    }

    private function reportUnavailable(string $what, \Throwable $e): void
    {
        // Окно без границ данных остаётся календарным (это сознательное поведение), но молча оно не подменяется.
        Log::warning('Period resolver: '.$what.' unavailable, falling back to the calendar window', [
            'reason' => $e instanceof DataSourceUnavailableException ? $e->reason() : 'unknown',
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * Предыдущий период той же длины, вплотную к началу заданного.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $range
     * @return array{start: string, end: string, label: string, days: int}
     */
    public function previousPeriod(array $range): array
    {
        $previous = self::previousRange($range['start'], $range['end']);

        return $this->build($previous['start'], $previous['end'], 'предыдущий период');
    }

    /**
     * Предыдущий период по календарю: для целых месяцев — предыдущие целые
     * месяцы, для остального — отрезок той же длины вплотную к началу.
     *
     * Равная длина для июля даёт «31 мая — 30 июня», и «июль к июню»
     * сравнивался с другим месяцем: рост 7,2 % выходил 3,6 %. Правило здесь
     * одно на всех — тремя копиями оно уже разошлось.
     *
     * @return array{start: string, end: string}
     */
    public static function previousRange(string $start, string $end): array
    {
        $from = new DateTimeImmutable($start);
        $to = new DateTimeImmutable($end);

        $wholeMonths = $from->format('j') === '1'
            && $to->format('Y-m-d') === $to->modify('last day of this month')->format('Y-m-d');

        if ($wholeMonths) {
            $months = ((int) $to->format('Y') - (int) $from->format('Y')) * 12
                + (int) $to->format('n') - (int) $from->format('n') + 1;

            return [
                'start' => $from->modify("-{$months} months")->format('Y-m-d'),
                'end' => $from->modify('-1 day')->format('Y-m-d'),
            ];
        }

        $days = (int) $from->diff($to)->days + 1;
        $newEnd = $from->modify('-1 day');

        return [
            'start' => $newEnd->modify('-'.($days - 1).' days')->format('Y-m-d'),
            'end' => $newEnd->format('Y-m-d'),
        ];
    }

    /**
     * Тот же период годом ранее.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $range
     * @return array{start: string, end: string, label: string, days: int}
     */
    public function samePeriodLastYear(array $range): array
    {
        $start = (new DateTimeImmutable($range['start']))->modify('-1 year');
        $end = (new DateTimeImmutable($range['end']))->modify('-1 year');

        return $this->build(
            $start->format('Y-m-d'),
            $end->format('Y-m-d'),
            'аналогичный период прошлого года',
        );
    }

    /**
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function named(string $period): array
    {
        $now = Carbon::now();

        return match ($period) {
            'today' => $this->build($now->format('Y-m-d'), $now->format('Y-m-d'), 'сегодня'),
            'yesterday' => $this->build(
                $now->copy()->subDay()->format('Y-m-d'),
                $now->copy()->subDay()->format('Y-m-d'),
                'вчера',
            ),
            'last_7_days' => $this->build(
                $now->copy()->subDays(6)->format('Y-m-d'),
                $now->format('Y-m-d'),
                'последние 7 дней',
            ),
            'last_30_days' => $this->build(
                $now->copy()->subDays(29)->format('Y-m-d'),
                $now->format('Y-m-d'),
                'последние 30 дней',
            ),
            'last_90_days' => $this->build(
                $now->copy()->subDays(89)->format('Y-m-d'),
                $now->format('Y-m-d'),
                'последние 90 дней',
            ),
            'this_week' => $this->build(
                $now->copy()->startOfWeek()->format('Y-m-d'),
                $now->format('Y-m-d'),
                'текущая неделя',
            ),
            'last_week' => $this->build(
                $now->copy()->subWeek()->startOfWeek()->format('Y-m-d'),
                $now->copy()->subWeek()->endOfWeek()->format('Y-m-d'),
                'прошлая неделя',
            ),
            'this_month' => $this->build(
                $now->copy()->startOfMonth()->format('Y-m-d'),
                $now->format('Y-m-d'),
                'текущий месяц',
            ),
            'last_month' => $this->build(
                $now->copy()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d'),
                $now->copy()->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
                'прошлый месяц',
            ),
            'this_quarter' => $this->build(
                $now->copy()->startOfQuarter()->format('Y-m-d'),
                $now->format('Y-m-d'),
                'текущий квартал',
            ),
            'last_quarter' => $this->build(
                $now->copy()->subQuarterNoOverflow()->startOfQuarter()->format('Y-m-d'),
                $now->copy()->subQuarterNoOverflow()->endOfQuarter()->format('Y-m-d'),
                'прошлый квартал',
            ),
            'this_year' => $this->build(
                $now->copy()->startOfYear()->format('Y-m-d'),
                $now->format('Y-m-d'),
                'текущий год',
            ),
            'last_year' => $this->build(
                $now->copy()->subYearNoOverflow()->startOfYear()->format('Y-m-d'),
                $now->copy()->subYearNoOverflow()->endOfYear()->format('Y-m-d'),
                'прошлый год',
            ),
            'last_12_months' => $this->build(
                $now->copy()->subMonthsNoOverflow(12)->addDay()->format('Y-m-d'),
                $now->format('Y-m-d'),
                'последние 12 месяцев',
            ),
            // Всё, что загружено, — от первой даты до последней.
            //
            // Нужен для сравнения крупных отрезков между собой: вопрос
            // «какой месяц был самый прибыльный» внутри двенадцати месяцев
            // сравнивает двенадцать значений, а внутри года — одно, и ответ
            // на него перестаёт быть ответом. Границы берутся у витрины,
            // а не у календаря: выдумывать данные за годы, которых
            // в выгрузке нет, незачем.
            'all_time' => $this->build(
                $this->firstAvailableDate() ?? $now->copy()->subYears(5)->format('Y-m-d'),
                $this->lastAvailableDate() !== null
                    ? substr((string) $this->lastAvailableDate(), 0, 10)
                    : $now->format('Y-m-d'),
                'всё загруженное время',
            ),
            default => throw InvalidAnalyticsQueryException::invalidPeriod(sprintf(
                'период «%s» неизвестен. Доступны: %s, либо явные period_start и period_end',
                $period,
                implode(', ', $this->availablePeriods()),
            )),
        };
    }

    /**
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function explicit(string $start, string $end): array
    {
        return $this->build(
            SqlEscaper::date($start),
            SqlEscaper::date($end),
            "с {$start} по {$end}",
        );
    }

    /**
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function build(string $start, string $end, string $label): array
    {
        $startDate = new DateTimeImmutable(SqlEscaper::date($start));
        $endDate = new DateTimeImmutable(SqlEscaper::date($end));

        if ($startDate > $endDate) {
            throw InvalidAnalyticsQueryException::invalidPeriod(
                'начало периода позже его окончания',
            );
        }

        $days = (int) $startDate->diff($endDate)->days + 1;

        if ($days > self::MAX_RANGE_DAYS) {
            throw InvalidAnalyticsQueryException::invalidPeriod(sprintf(
                'период слишком длинный (%d дней), максимум %d',
                $days,
                self::MAX_RANGE_DAYS,
            ));
        }

        return [
            'start' => $start,
            'end' => $end,
            'label' => $label,
            'days' => $days,
            // Признак подмены окна — отдельным полем, а не только внутри
            // подписи. Подпись предназначена человеку и пересказывается
            // моделью как получится: на живом прогоне «вчера по загруженным
            // данным (по 2026-08-13)» превратилось в ответе просто во
            // «вчера», и выручка тринадцатого августа была названа вчерашней.
            // По флагу приложение дописывает оговорку само.
            'shifted' => false,
        ];
    }

    /**
     * То же окно, помеченное как сдвинутое к загруженным данным.
     *
     * @param  array{start: string, end: string, label: string, days: int, shifted?: bool}  $range
     * @return array{start: string, end: string, label: string, days: int, shifted: bool, requested_label: string}
     */
    private function markShifted(array $range, string $requestedLabel, string $requestedEnd, ?string $requestedStart = null): array
    {
        $asked = new DateTimeImmutable($requestedEnd);
        $given = new DateTimeImmutable($range['end']);

        return [
            ...$range,
            'shifted' => true,
            'requested_label' => $requestedLabel,
            // Окно, как его назвал спрашивающий, до подгонки под данные: по нему ответ говорит, что запрошено, а что показано.
            'requested_start' => $requestedStart,
            'requested_end' => $requestedEnd,
            // На сколько дней окно разошлось с запрошенным. Отставание
            // в один день есть всегда — витрина наполняется ночью, — и
            // оговаривать его в каждом ответе значит приучить пропускать
            // оговорку глазами. Существенна разница в дни, а не в сутки.
            'shift_days' => (int) $given->diff($asked)->days,
        ];
    }
}
