<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\QueryPlan;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\PeriodResolver;
use Illuminate\Support\Carbon;

/**
 * Происхождение периода ответа: что запрошено, что есть в данных и что из этого показано.
 *
 * Витрина отстаёт от календаря, и скользящее окно («вчера», «последние 14 дней») раньше молча сдвигалось к последнему
 * загруженному дню: на «вчера» приходило число за 10 декабря под видом вчерашнего, а оговорка стояла внизу ответа.
 * Правило одно для любого периода и любого инструмента:
 * - запрошенного окна в данных нет совсем (оно начинается позже последнего загруженного дня) — число не считается;
 *   первой фразой названо, что запрошено, что есть в данных, и предложено показать доступное;
 * - окно захватывает данные лишь частично или сдвинуто к ним — число считается за показанное окно, а первой строкой ответа
 *   (не внизу) названо, что запрошено и что показано;
 * - окно внутри данных — ответ не оговаривается.
 */
final class PeriodProvenance
{
    /** Окно, начинающееся позже последнего загруженного дня. */
    public const ABSENT = 'absent';

    /** Окно, которого ещё нет и в календаре: прогноз, а не данные. */
    public const FUTURE = 'future';

    /** Сдвиг окна на столько дней и больше оговаривается первой строкой ответа (меньший — норма ночной загрузки). */
    public const MATERIAL_SHIFT_DAYS = 2;

    /** Инструменты, считающие по продажам: окно, названное им, сверяется с границами продаж. */
    private const SALES_TOOLS = [
        'get_sales_analytics', 'analyze_average_check', 'analyze_trend', 'basket_analysis', 'abc_xyz_analysis', 'explain_change',
        'detect_anomalies', 'analyze_underperformance', 'analyze_price_change', 'analyze_product_attributes', 'product_profile', 'show_receipt',
    ];

    private const MONTHS = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

    /**
     * @param  int|null  $slidingDays  длина скользящего окна, названная в вопросе числом («за последние 14 дней»): такое окно уходит
     *                                 в план готовыми датами, подогнанными под данные, и без этой длины запрошенное не восстановить
     */
    public function __construct(private readonly PeriodResolver $periods, private readonly string $language = 'ru', private readonly ?int $slidingDays = null) {}

    /**
     * Ответ вместо расчёта, если ни одно из окон вопроса не имеет данных; null — считать можно.
     *
     * Если хоть одно окно вопроса в данных есть, расчёт идёт: окна без данных оговариваются первой строкой готового ответа.
     *
     * @param  list<QueryPlan>  $plans
     * @return array{text: string, options: list<string>}|null
     */
    public function answerIfNothingToShow(array $plans, string $query): ?array
    {
        $missing = [];

        foreach ($plans as $plan) {
            $window = $this->windowOf($plan);

            if ($window === null) {
                continue;
            }

            if ($window['status'] === null) {
                return null;
            }

            $missing[] = $window;
        }

        if ($missing === []) {
            return null;
        }

        $loaded = $missing[0]['loaded'];
        $labels = implode(' '.$this->say('и').' ', array_values(array_unique(array_map(fn (array $window): string => $this->labelOf($window), $missing))));

        if (in_array(self::FUTURE, array_column($missing, 'status'), true)) {
            return [
                'text' => $this->say('Прогнозов я не строю: :label — период, которого ещё нет, и данных за него нет. Данные загружены с :first по :last. Могу показать то, что уже есть в данных.', [
                    'label' => $labels,
                    'first' => $this->humanDate($loaded['start']),
                    'last' => $this->humanDate($loaded['end']),
                ]),
                'options' => [],
            ];
        }

        $offer = $missing[0]['offer'];
        $offerText = $offer['start'] === $offer['end'] ? $this->humanDate($offer['end']) : $this->rangeText($offer['start'], $offer['end']);
        $options = [];

        if (count($missing) === 1) {
            $reworded = $this->reworded($query, $offer);

            if ($reworded !== null) {
                $options[] = $reworded;
            }
        }

        return [
            'text' => $this->say('За :label данных нет: последние данные — за :last. Показать :offer?', [
                'label' => $labels,
                'last' => $this->humanDate($loaded['end']),
                'offer' => $offerText,
            ]),
            'options' => $options,
        ];
    }

    /**
     * Первая строка ответа о периоде: что запрошено и что показано. null — окно показано как запрошено либо сдвиг в пределах нормы.
     *
     * @param  array<string, mixed>  $period  `data.period` результата инструмента
     * @param  bool  $assumed  период в вопросе не назывался: окно взято по умолчанию, и «запрошено» о нём сказать нельзя
     */
    public function headline(array $period, ?string $loadedLast, bool $assumed = false): ?string
    {
        if (($period['shifted'] ?? false) !== true) {
            return null;
        }

        $excluded = array_values(array_filter((array) ($period['partial_days_excluded'] ?? []), 'is_string'));

        if ((int) ($period['shift_days'] ?? 0) < self::MATERIAL_SHIFT_DAYS && $excluded === []) {
            return null;
        }

        $start = (string) ($period['start'] ?? '');
        $end = (string) ($period['end'] ?? '');

        if ($start === '' || $end === '') {
            return null;
        }

        $asked = (string) ($period['requested_label'] ?? $this->say('запрошенный период'));
        $askedStart = is_string($period['requested_start'] ?? null) ? $period['requested_start'] : null;
        $askedEnd = is_string($period['requested_end'] ?? null) ? $period['requested_end'] : null;
        $askedDates = $askedEnd === null ? '' : ' ('.($askedStart === null || $askedStart === $askedEnd ? $this->humanDate($askedEnd) : $this->rangeText($askedStart, $askedEnd)).')';
        $shown = $start === $end ? $this->humanDate($end) : $this->rangeText($start, $end);

        $reason = $excluded !== []
            ? $this->say('Даты с неполной загрузкой (:dates) в расчёт не вошли', ['dates' => implode(', ', array_map(fn (string $date): string => $this->humanDate($date), $excluded))])
            : $this->say('Данные загружены по :last', ['last' => $this->humanDate($loadedLast ?? $end)]);

        // Период не назывался: окно по умолчанию — не «запрошенное», и говорить о запросе значило бы приписать человеку слова.
        if ($assumed || str_contains($asked, 'период не был указан')) {
            return $this->say('*Период не назван.* :reason, поэтому взят период :shown.', ['reason' => $reason, 'shown' => $shown]);
        }

        return $this->say('*Запрошено:* :asked:dates. :reason, поэтому показан период :shown.', [
            'asked' => $asked,
            'dates' => $askedDates,
            'reason' => $reason,
            'shown' => $shown,
        ]);
    }

    /**
     * Окно плана и его положение относительно данных; null — у плана окна нет, оно не читается или границ данных не узнать.
     *
     * @return array{status: string|null, label: string, requested: array{start: string, end: string}, loaded: array{start: string, end: string}, offer: array{start: string, end: string}, named: bool}|null
     */
    private function windowOf(QueryPlan $plan): ?array
    {
        $arguments = $plan->arguments;

        if (! empty($arguments['assumed_period']) || ! $this->isSalesPlan($plan)) {
            return null;
        }

        $table = $plan->tool === 'run_pivot_query' ? (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES) : AnalyticsSchema::TABLE_SALES;
        $named = isset($arguments['period']) && is_string($arguments['period']) && $arguments['period'] !== '' && $arguments['period'] !== 'all_time';

        if (! $named && ! isset($arguments['period_start'], $arguments['period_end'])) {
            return null;
        }

        $periodName = $named ? (string) $arguments['period'] : null;
        $requested = $this->periods->requestedWindow($periodName, $arguments['period_start'] ?? null, $arguments['period_end'] ?? null);

        // «Последние 14 дней» ушли в план датами, уже подогнанными под данные: запрошенное окно — от сегодняшнего дня назад.
        if (! $named && $requested !== null && $this->slidingDays !== null && (int) $requested['days'] === $this->slidingDays) {
            $requested = $this->slidingWindow($this->slidingDays);
            $named = true;
        }
        $loaded = $this->periods->loadedRange($table);

        if ($requested === null || $loaded === null) {
            return null;
        }

        $today = Carbon::now()->format('Y-m-d');
        $status = null;

        if ($requested['start'] > $loaded['end']) {
            $status = $requested['start'] > $today ? self::FUTURE : self::ABSENT;
        }

        return [
            'status' => $status,
            'label' => (string) $requested['label'],
            'requested' => ['start' => $requested['start'], 'end' => $requested['end']],
            'loaded' => $loaded,
            'offer' => $this->offerFor($requested, $loaded, $periodName),
            'named' => $named,
        ];
    }

    /**
     * Первая строка ответа для скользящего окна заданной длины, которое ушло в расчёт готовыми датами, подогнанными под данные.
     *
     * Инструмент о подгонке не знает (даты явные), поэтому запрошенное окно восстанавливается по длине из вопроса.
     *
     * @param  array<string, mixed>  $period  `data.period` результата инструмента
     */
    public function headlineForSliding(array $period, ?string $loadedLast): ?string
    {
        $start = is_string($period['start'] ?? null) ? $period['start'] : '';
        $end = is_string($period['end'] ?? null) ? $period['end'] : '';

        if ($this->slidingDays === null || $start === '' || $end === '' || ($period['shifted'] ?? false) === true) {
            return null;
        }

        $days = (int) (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
        $lag = (int) (new \DateTimeImmutable($end))->diff(new \DateTimeImmutable(Carbon::now()->format('Y-m-d')))->format('%r%a');

        if ($days !== $this->slidingDays || $lag < self::MATERIAL_SHIFT_DAYS) {
            return null;
        }

        $asked = $this->slidingWindow($days);

        return $this->headline([
            'shifted' => true,
            'start' => $start,
            'end' => $end,
            'shift_days' => $lag,
            'partial_days_excluded' => array_values(array_filter((array) ($period['partial_days_excluded'] ?? []), 'is_string')),
            'requested_label' => $asked['label'],
            'requested_start' => $asked['start'],
            'requested_end' => $asked['end'],
        ], $loadedLast);
    }

    /**
     * Скользящее окно из N дней, кончающееся сегодня.
     *
     * @return array{start: string, end: string, label: string, days: int}
     */
    private function slidingWindow(int $days): array
    {
        $end = Carbon::now()->format('Y-m-d');
        $word = $days % 10 === 1 && $days % 100 !== 11 ? 'день' : (in_array($days % 10, [2, 3, 4], true) && ! in_array($days % 100, [12, 13, 14], true) ? 'дня' : 'дней');

        return [
            'start' => (new \DateTimeImmutable($end))->modify('-'.($days - 1).' days')->format('Y-m-d'),
            'end' => $end,
            'label' => $this->say('последние :count :days', ['count' => $days, 'days' => $this->say($word)]),
            'days' => $days,
        ];
    }

    private function isSalesPlan(QueryPlan $plan): bool
    {
        if ($plan->tool === 'run_pivot_query') {
            return in_array($plan->arguments['table'] ?? AnalyticsSchema::TABLE_SALES, [AnalyticsSchema::TABLE_SALES], true);
        }

        return in_array($plan->tool, self::SALES_TOOLS, true);
    }

    /**
     * Доступное окно взамен запрошенного: то же скользящее окно, подогнанное под данные, а иначе окно той же длины, кончающееся
     * последним загруженным днём.
     *
     * @param  array{start: string, end: string, label: string, days: int}  $requested
     * @param  array{start: string, end: string}  $loaded
     * @return array{start: string, end: string}
     */
    private function offerFor(array $requested, array $loaded, ?string $period): array
    {
        if ($period !== null) {
            try {
                $aligned = $this->periods->resolve($period);

                if ($aligned['end'] <= $loaded['end'] && $aligned['start'] >= $loaded['start']) {
                    return ['start' => $aligned['start'], 'end' => $aligned['end']];
                }
            } catch (\Throwable) {
                // подгонка не вышла — ниже окно строится по последнему загруженному дню
            }
        }

        $days = max(1, (int) $requested['days']);
        $start = (new \DateTimeImmutable($loaded['end']))->modify('-'.($days - 1).' days')->format('Y-m-d');

        return ['start' => max($start, $loaded['start']), 'end' => $loaded['end']];
    }

    /**
     * Вопрос с названным вместо относительного периода окном: кнопка отправляет его дословно.
     *
     * @param  array{start: string, end: string}  $offer
     */
    private function reworded(string $query, array $offer): ?string
    {
        $phrase = $offer['start'] === $offer['end'] ? $this->humanDate($offer['end']) : 'период '.$this->rangeText($offer['start'], $offer['end']);
        $patterns = [
            '/(?<![\p{L}])(за\s+)?(?:сегодня\p{L}*|вчера\p{L}*|позавчера\p{L}*)(?![\p{L}])/iu',
            '/(?<![\p{L}])(за\s+)?(?:последн\p{L}*|прошедш\p{L}*)\s+(?:\d+\s+)?(?:дн\p{L}*|недел\p{L}*|сут\p{L}*|месяц\p{L}*)(?![\p{L}])/iu',
            '/(?<![\p{L}])(?:на\s+|за\s+|в\s+)?(?:эт\p{L}+|текущ\p{L}+|прошл\p{L}+)\s+(?:недел\p{L}*|месяц\p{L}*|квартал\p{L}*|год\p{L}*)(?![\p{L}])/iu',
        ];

        foreach ($patterns as $pattern) {
            $result = preg_replace_callback(
                $pattern,
                static fn (array $match): string => (str_starts_with($phrase, 'период') || ($match[1] ?? '') !== '' ? 'за ' : '').$phrase,
                $query,
                1,
                $count,
            );

            if ($count > 0 && is_string($result)) {
                return trim((string) preg_replace('/\s+/u', ' ', $result));
            }
        }

        return null;
    }

    /**
     * @param  array{status: string|null, label: string, requested: array{start: string, end: string}, named: bool}  $window
     */
    private function labelOf(array $window): string
    {
        $from = $window['requested']['start'];
        $to = $window['requested']['end'];
        $dates = $from === $to ? $this->humanDate($to) : $this->rangeText($from, $to);

        // Подпись явных дат — те же даты, повторять их незачем.
        return $window['named'] ? '«'.$window['label'].'» ('.$dates.')' : $dates;
    }

    private function rangeText(string $from, string $to): string
    {
        return $this->humanDate($from).' — '.$this->humanDate($to);
    }

    private function humanDate(string $date): string
    {
        $parsed = date_create($date);

        if ($parsed === false) {
            return $date;
        }

        return $this->say(':day :month :year', [
            'day' => (int) $parsed->format('j'),
            'month' => $this->say(self::MONTHS[(int) $parsed->format('n')]),
            'year' => $parsed->format('Y'),
        ]);
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private function say(string $russian, array $replace = []): string
    {
        return __($russian, $replace, $this->language);
    }
}
