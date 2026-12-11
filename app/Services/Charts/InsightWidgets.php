<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\Services\Analytics\Metrics;
use App\Support\Measures;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Аналитические виджеты панели.
 *
 * Здесь живут разборы, которые не сводятся к «нарисуй ряд как есть»:
 * концентрация ассортимента, распределение значений, выбросы, структура,
 * сравнение периодов. Каждый отвечает на вопрос, который читатель задаёт
 * панели вторым: «а как это распределено», «а что выбивается», «а на чём
 * всё держится».
 *
 * Два правила, общие для всего класса.
 *
 * Первое: любое число считается здесь, в PHP, и уезжает в браузер готовым.
 * Клиент рисует и ничего не вычисляет — иначе картинка стала бы
 * единственным местом системы, где число появляется без проверки
 * происхождения, причём выглядит там убедительнее любой фразы.
 *
 * Второе: виджет не строится, если данные его не выдерживают. Распределение
 * по трём точкам или «индекс концентрации» по двум позициям выглядят как
 * анализ, но не означают ничего, а убрать такую карточку из головы читателя
 * уже невозможно — он её прочитал.
 */
final class InsightWidgets
{
    /** Месяцы для подписи периода: локаль приложения на это не настроена. */
    private const MONTHS_GENITIVE = [
        1 => 'января', 2 => 'февраля', 3 => 'марта', 4 => 'апреля', 5 => 'мая', 6 => 'июня',
        7 => 'июля', 8 => 'августа', 9 => 'сентября', 10 => 'октября', 11 => 'ноября', 12 => 'декабря',
    ];

    private const MONTHS_NOMINATIVE = [
        1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель', 5 => 'Май', 6 => 'Июнь',
        7 => 'Июль', 8 => 'Август', 9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
    ];

    /**
     * Доля, ниже которой плитка не заслуживает отдельного места.
     *
     * Плитка в один процент площади не вмещает даже названия: на живом
     * ответе три таких стояли пустыми голубыми прямоугольниками — читатель
     * видел цвет без единой буквы и не мог узнать, что это. Мелочь уходит
     * в «Прочее», где у неё есть хотя бы общая доля.
     */
    private const MIN_TREEMAP_SHARE = 3.0;

    /** Ниже этого числа категорий разговор о концентрации бессмыслен. */
    private const MIN_ITEMS_FOR_CONCENTRATION = 5;

    /** Распределение по горстке значений — это просто перечень. */
    private const MIN_ITEMS_FOR_HISTOGRAM = 8;

    /** Поиск выбросов требует, чтобы «обычное» было чем-то определено. */
    private const MIN_ITEMS_FOR_OUTLIERS = 6;

    /** Меньше этого числа дней календарь превращается в короткую полоску. */
    private const MIN_DAYS_FOR_CALENDAR = 14;

    /** Сколько рядов показателей ещё читаются на одном графике. */
    private const MAX_SERIES_ON_ONE_CHART = 3;

    /** Сколько долей показывает структура: дальше идёт «прочее». */
    private const MAX_TREEMAP_ITEMS = 12;

    /** Порог накопленной доли, по которому проходит граница A-группы. */
    private const PARETO_THRESHOLD = 80.0;

    /**
     * Сколько столбцов Парето показывается на одной странице: сотня столбцов с подписями не читается,
     * а накопленная кривая считается по всем позициям и на страницах остаётся той же.
     */
    private const PARETO_PAGE_SIZE = 20;

    /** Сколько показателей сравнения выносится на крупные карточки. */
    private const MAX_COMPARISON_CARDS = 4;

    /** Насколько значение должно отстоять от среднего, чтобы считаться выбросом. */
    private const OUTLIER_Z = 2.0;

    /**
     * Виджеты, которые выдерживают данный срез.
     *
     * @param  array<string, mixed>  $chart  описание графика от ChartSpecBuilder
     * @return list<array<string, mixed>>
     */
    public function build(array $chart, ?string $leading): array
    {
        if ($leading === null) {
            return [];
        }

        $values = $this->valuesOf($chart, $leading);

        if ($values === []) {
            return [];
        }

        $labels = array_map(static fn (mixed $label): string => (string) $label, $chart['labels']);
        // Доли от целого имеют смысл для категорий, а не для дней: «структура
        // выручки по датам» и «топ-1 день» подсказывают вывод, которого в данных
        // нет — завтра тот же день окажется в другом месте рейтинга.
        $categorical = ($chart['label_is_time'] ?? false) === false;
        $additive = $categorical && Measures::isAdditive($leading);

        return array_values(array_filter([
            // Доли от целого имеют смысл только для складываемых величин:
            // «доля цены в сумме цен» — не показатель.
            $additive ? $this->pareto($labels, $values, $leading) : null,
            $additive ? $this->concentration($labels, $values, $leading) : null,
            $additive ? $this->treemap($labels, $values, $leading) : null,
            $this->histogram($values, $leading),
            $this->outliers($labels, $values, $leading),
            $this->quadrant($chart),
            $this->calendar($chart, $leading),
            $this->smallMultiples($chart),
        ]));
    }

    /**
     * Правило Парето: на скольких позициях держится основная часть итога.
     *
     * Столбцы и накопленная кривая нарисованы в одних единицах — процентах
     * от итога. Обычно такой график рисуют с двумя осями (штуки слева,
     * проценты справа), но соотношение двух шкал выбирает не автор и не
     * данные, а библиотека: выходит «связь», которой в данных нет.
     * В процентах обе величины живут на одной оси, и сравнение честное.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function pareto(array $labels, array $values, string $measure): ?array
    {
        // Доля отрицательной позиции (возвраты, сторно) не бывает «долей целого»: она утягивала ось ниже нуля
        // и ломала накопленную кривую. В расчёт идут позиции от нуля, а сколько отброшено — сообщается в виджете.
        $nonNegative = array_filter($values, static fn (mixed $value): bool => (float) $value >= 0.0);
        $excluded = count($values) - count($nonNegative);
        $total = array_sum($nonNegative);

        if (count($nonNegative) < self::MIN_ITEMS_FOR_CONCENTRATION || $total <= 0) {
            return null;
        }

        $pairs = $this->sortedPairs($labels, $nonNegative);
        $items = [];
        $running = 0.0;
        $covering = 0;

        foreach ($pairs as $index => $pair) {
            $running += $pair[1];
            $cumulative = Metrics::share($running, $total) ?? 0.0;

            $items[] = [
                'label' => $pair[0],
                'value' => Metrics::round($pair[1], 2),
                'share_percent' => Metrics::share($pair[1], $total),
                'cumulative_percent' => $cumulative,
            ];

            if ($covering === 0 && $cumulative >= self::PARETO_THRESHOLD) {
                $covering = $index + 1;
            }
        }

        return [
            'type' => 'pareto',
            'title' => 'Правило 80/20: '.$this->titleOf($measure),
            'threshold' => self::PARETO_THRESHOLD,
            'items' => $items,
            'covering_items' => $covering,
            'items_count' => count($items),
            'excluded_items' => $excluded,
            'page_size' => self::PARETO_PAGE_SIZE,
            'total' => Metrics::round($total, 2),
        ];
    }

    /**
     * Концентрация: на скольких позициях держится итог.
     *
     * Доли верхних групп плюс индекс Херфиндаля — сумма квадратов долей.
     * Индекс отвечает на вопрос, которого не видно по столбцам: 30 % у одной
     * позиции и по 3 % у десяти дают разную устойчивость выручки при похожей
     * картинке.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function concentration(array $labels, array $values, string $measure): ?array
    {
        $total = array_sum($values);
        $count = count($values);

        if ($count < self::MIN_ITEMS_FOR_CONCENTRATION || $total <= 0) {
            return null;
        }

        $pairs = $this->sortedPairs($labels, $values);
        $levels = [];

        foreach ([1, 3, 5, 10] as $top) {
            if ($top > $count) {
                continue;
            }

            $sum = array_sum(array_map(
                static fn (array $pair): float => $pair[1],
                array_slice($pairs, 0, $top),
            ));

            $levels[] = [
                'items' => $top,
                'share_percent' => Metrics::share($sum, $total),
                'value' => Metrics::round($sum, 2),
            ];
        }

        $hhi = 0.0;

        foreach ($values as $value) {
            $share = Metrics::share($value, $total) ?? 0.0;
            $hhi += ($share / 100) ** 2;
        }

        return [
            'type' => 'concentration',
            'title' => 'Концентрация: '.$this->titleOf($measure),
            'levels' => $levels,
            'items_count' => $count,
            'hhi' => Metrics::round($hhi, 4),
            // Пояснение — часть виджета: без него индекс ничего не говорит
            // читателю, который видит его впервые.
            'hhi_hint' => sprintf(
                'Индекс Херфиндаля: 1 — весь итог на одной позиции, около %s — итог распределён поровну.',
                number_format(1 / $count, 3, ',', ''),
            ),
        ];
    }

    /**
     * Структура: площадь плитки равна доле.
     *
     * Хвост сворачивается в «Прочее» — два десятка подписанных плиток
     * не читаются, а неподписанные не значат ничего.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function treemap(array $labels, array $values, string $measure): ?array
    {
        $total = array_sum($values);

        if (count($values) < 3 || $total <= 0) {
            return null;
        }

        $pairs = array_values(array_filter(
            $this->sortedPairs($labels, $values),
            static fn (array $pair): bool => $pair[1] > 0,
        ));

        if (count($pairs) < 3) {
            return null;
        }

        // Отдельной плитки заслуживает то, что на ней видно: и по числу
        // плиток, и по доле каждой. Иначе хвост превращается в полосу
        // безымянных прямоугольников.
        $significant = array_values(array_filter(
            array_slice($pairs, 0, self::MAX_TREEMAP_ITEMS),
            static fn (array $pair): bool => Metrics::share($pair[1], $total) >= self::MIN_TREEMAP_SHARE,
        ));

        if (count($significant) < 3) {
            $significant = array_slice($pairs, 0, 3);
        }

        $head = $significant;
        $tail = array_slice($pairs, count($head));

        $items = array_map(static fn (array $pair): array => [
            'label' => $pair[0],
            'value' => Metrics::round($pair[1], 2),
            'share_percent' => Metrics::share($pair[1], $total),
        ], $head);

        if ($tail !== []) {
            $rest = array_sum(array_map(static fn (array $pair): float => $pair[1], $tail));

            $items[] = [
                'label' => sprintf('Прочее (%d)', count($tail)),
                'value' => Metrics::round($rest, 2),
                'share_percent' => Metrics::share($rest, $total),
                // Сводная плитка не участвует в цветовой шкале: тёмный цвет
                // на самом крупном прямоугольнике притягивал взгляд к тому
                // единственному месту, где смотреть не на что.
                'is_rest' => true,
            ];
        }

        return [
            'type' => 'treemap',
            'title' => 'Структура: '.$this->titleOf($measure),
            'items' => $items,
            'total' => Metrics::round($total, 2),
            'unit' => Measures::isMoney($measure) ? 'money' : 'count',
        ];
    }

    /**
     * Распределение значений по интервалам.
     *
     * Среднее говорит одно, распределение — другое: две группы товаров по
     * разные стороны от среднего дают «средний товар», которого в
     * ассортименте нет вовсе.
     *
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function histogram(array $values, string $measure): ?array
    {
        $count = count($values);
        $min = min($values);
        $max = max($values);

        if ($count < self::MIN_ITEMS_FOR_HISTOGRAM || $max <= $min) {
            return null;
        }

        // Правило Стёрджеса: число интервалов растёт логарифмом от числа
        // наблюдений. Фиксированные «десять корзин» на двадцати значениях
        // рисуют шум, а на тысяче — прячут форму распределения.
        $bins = max(4, min(12, (int) ceil(log($count, 2) + 1)));
        $step = ($max - $min) / $bins;
        $counters = array_fill(0, $bins, 0);

        foreach ($values as $value) {
            $index = (int) floor(($value - $min) / $step);
            $counters[min($bins - 1, max(0, $index))]++;
        }

        $items = [];

        foreach ($counters as $index => $counter) {
            $items[] = [
                // Границы интервалов — круглые числа, когда шаг в десятки и больше: «564 464,43–1 062 365,28»
                // на оси не читается, а копейки границы ничего не добавляют.
                'from' => Metrics::round($min + $index * $step, $step >= 10 ? 0 : 2),
                'to' => Metrics::round($min + ($index + 1) * $step, $step >= 10 ? 0 : 2),
                'count' => $counter,
            ];
        }

        return [
            'type' => 'histogram',
            'title' => 'Распределение: '.$this->titleOf($measure),
            'bins' => $items,
            'observations' => $count,
            'min' => Metrics::round($min, 2),
            'max' => Metrics::round($max, 2),
            'mean' => Metrics::mean($values),
            'median' => $this->median($values),
        ];
    }

    /**
     * Выбросы: что отстоит от среднего дальше двух стандартных отклонений.
     *
     * Помечается только положение относительно остальных. Почему позиция
     * выбивается — вопрос к данным, и этот виджет на него не отвечает.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return array<string, mixed>|null
     */
    private function outliers(array $labels, array $values, string $measure): ?array
    {
        $mean = Metrics::mean($values);
        $deviation = Metrics::standardDeviation($values);

        if (count($values) < self::MIN_ITEMS_FOR_OUTLIERS || $mean === null || $deviation === null || $deviation == 0.0) {
            return null;
        }

        $points = [];
        $found = 0;

        foreach ($values as $index => $value) {
            $z = Metrics::zScore($value, $mean, $deviation);
            $outlier = $z !== null && abs($z) >= self::OUTLIER_Z;

            if ($outlier) {
                $found++;
            }

            $points[] = [
                'label' => $labels[$index] ?? '',
                'value' => Metrics::round($value, 2),
                'z' => $z,
                'outlier' => $outlier,
            ];
        }

        if ($found === 0) {
            // Карточка «выбросов нет» занимает место и ничего не сообщает:
            // ровный ряд виден и по обычному графику.
            return null;
        }

        return [
            'type' => 'outliers',
            'title' => 'Выбивается из ряда: '.$this->titleOf($measure),
            'points' => $points,
            'mean' => $mean,
            'deviation' => $deviation,
            'threshold' => self::OUTLIER_Z,
            'found' => $found,
        ];
    }

    /**
     * Матрица из двух показателей с делением по медианам.
     *
     * Отвечает на вопрос «что дорогое и при этом залежалось». Медиана взята
     * вместо среднего намеренно: один крупный товар сдвигает среднее и
     * перекраивает всю картину.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function quadrant(array $chart): ?array
    {
        $datasets = array_values($chart['datasets']);

        if (count($datasets) < 2 || count($chart['labels']) < self::MIN_ITEMS_FOR_OUTLIERS) {
            return null;
        }

        // Пара выбирается по единицам: деньги на одну ось, штуки на другую.
        // Требование «ровно два показателя» оставляло матрицу без данных на
        // реальном срезе — там их три (цена, остаток, доступно), — а именно
        // пара «цена и остаток» и отвечает на вопрос «что дорогое и лежит».
        $money = $this->firstOfUnit($datasets, 'money');
        $count = $this->firstOfUnit($datasets, 'count');

        [$x, $y] = $money !== null && $count !== null
            ? [$money, $count]
            : [$datasets[0], $datasets[1]];
        $points = [];

        foreach ($chart['labels'] as $index => $label) {
            $points[] = [
                'label' => (string) $label,
                'x' => Metrics::round((float) ($x['data'][$index] ?? 0), 2),
                'y' => Metrics::round((float) ($y['data'][$index] ?? 0), 2),
            ];
        }

        return [
            'type' => 'quadrant',
            'title' => sprintf('Матрица: %s и %s', $this->titleOf($x['label']), $this->titleOf($y['label'])),
            'points' => $points,
            'x_label' => $this->titleOf($x['label']),
            'y_label' => $this->titleOf($y['label']),
            'x_median' => $this->median($x['data']),
            'y_median' => $this->median($y['data']),
        ];
    }

    /**
     * Календарь: значение каждого дня клеткой.
     *
     * Недельный ритм и провалы видны сразу — на линии из тридцати точек
     * они теряются среди колебаний.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function calendar(array $chart, string $measure): ?array
    {
        if (($chart['label_is_time'] ?? false) === false) {
            return null;
        }

        $values = $this->valuesOf($chart, $measure);
        $days = [];

        foreach ($chart['labels'] as $index => $label) {
            $date = substr((string) $label, 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                return null;
            }

            $days[] = [
                'date' => $date,
                // Номер дня недели, понедельник — нулевой. Раскладку считает
                // сервер, чтобы клиент не занимался календарём.
                'weekday' => (int) date('N', (int) strtotime($date)) - 1,
                'value' => Metrics::round((float) ($values[$index] ?? 0), 2),
            ];
        }

        if (count($days) < self::MIN_DAYS_FOR_CALENDAR) {
            return null;
        }

        // Календарь «по дням» строится из ежедневного ряда. Недельные и месячные точки, разложенные
        // клетками подряд, выдавали шаг в неделю за шаг в день — и читались как «каждый понедельник».
        $stamps = array_map(static fn (array $day): int => (int) strtotime($day['date']), $days);
        $daily = 0;

        for ($i = 1; $i < count($stamps); $i++) {
            if ($stamps[$i] - $stamps[$i - 1] === 86400) {
                $daily++;
            }
        }

        if ($daily < (count($stamps) - 1) * 0.8) {
            return null;
        }

        // Столбец клетки — неделя от понедельника первой даты: по порядковому номеру клетки он
        // сдвигался на каждом пропущенном дне.
        $firstMonday = $stamps[0] - $days[0]['weekday'] * 86400;

        foreach ($days as $index => $day) {
            $days[$index]['week'] = intdiv($stamps[$index] - $firstMonday, 7 * 86400);
        }

        $numbers = array_column($days, 'value');

        return [
            'type' => 'calendar-heatmap',
            'title' => 'По дням: '.$this->titleOf($measure),
            'days' => $days,
            'min' => Metrics::round(min($numbers), 2),
            'max' => Metrics::round(max($numbers), 2),
        ];
    }

    /**
     * Фасеты: каждый показатель на своём маленьком графике.
     *
     * Четыре ряда на одном полотне перестают читаться, и легенда этого не
     * спасает. Разложенные по сетке ряды сравниваются по форме, а общая ось
     * категорий сохраняет соответствие точек.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>|null
     */
    private function smallMultiples(array $chart): ?array
    {
        $datasets = array_values($chart['datasets']);

        if (count($datasets) <= self::MAX_SERIES_ON_ONE_CHART) {
            return null;
        }

        return [
            'type' => 'small-multiples',
            'title' => 'Показатели по отдельности',
            'labels' => array_map(static fn (mixed $label): string => (string) $label, $chart['labels']),
            'charts' => array_map(fn (array $dataset): array => [
                'label' => $this->titleOf((string) $dataset['label']),
                'unit' => $dataset['unit'] ?? 'count',
                'data' => $dataset['data'],
            ], $datasets),
            'kind' => ($chart['label_is_time'] ?? false) ? 'line' : 'bar',
        ];
    }

    /**
     * Сравнение двух периодов: таблица изменений и наклон.
     *
     * Строится по результату инструмента сравнения, а не по срезу — там уже
     * лежат оба периода и посчитанные изменения.
     *
     * @param  array<string, mixed>  $data  блок data результата инструмента
     * @return list<array<string, mixed>>
     */
    public function fromComparison(array $data): array
    {
        $current = $data['current'] ?? null;
        $previous = $data['comparison'] ?? null;

        if (! is_array($current) || ! is_array($previous) || $current === []) {
            return [];
        }

        $rows = [];
        $points = [];

        foreach ($current as $measure => $value) {
            if (! is_numeric($value) || ! is_numeric($previous[$measure] ?? null)) {
                continue;
            }

            $now = (float) $value;
            $before = (float) $previous[$measure];
            $title = $this->titleOf((string) $measure);

            $rows[] = [
                'measure' => $title,
                // Знак рубля ставится по признаку показателя, а не по догадке
                // клиента: «26 295 637,24» без него читается как штуки.
                'unit' => Measures::isMoney((string) $measure) ? 'money' : 'count',
                'previous' => Metrics::round($before, 2),
                'current' => Metrics::round($now, 2),
                'delta' => Metrics::delta($now, $before),
                // Прирост от нуля не определён: «рост на 100 %» с нуля
                // бессмыслен, и null здесь честнее числа.
                'growth_percent' => Metrics::growth($now, $before),
            ];

            $points[] = [
                'label' => $title,
                'unit' => Measures::isMoney((string) $measure) ? 'money' : 'count',
                'from' => Metrics::round($before, 2),
                'to' => Metrics::round($now, 2),
                'growth_percent' => Metrics::growth($now, $before),
            ];
        }

        if ($rows === []) {
            return [];
        }

        $fromLabel = $this->periodLabel($data['comparison_period'] ?? null) ?? 'Прошлый период';
        $toLabel = $this->periodLabel($data['current_period'] ?? null) ?? 'Текущий период';

        $table = [
            'type' => 'delta-table',
            'title' => 'Период к периоду',
            'rows' => $rows,
            'period_current' => $this->periodLabel($data['current_period'] ?? null),
            'period_previous' => $this->periodLabel($data['comparison_period'] ?? null),
        ];

        // Число крупно и с приростом рядом — то, ради чего задают вопрос
        // «стало лучше или хуже». Таблица и наклон остаются для деталей.
        $cards = array_map(static fn (array $row): array => [
            'type' => 'kpi-delta',
            'title' => $row['measure'],
            'value' => $row['current'],
            'unit' => $row['unit'],
            'delta_percent' => $row['growth_percent'],
            'delta' => $row['delta'],
            'caption' => 'к периоду «'.$fromLabel.'»',
        ], array_slice($rows, 0, self::MAX_COMPARISON_CARDS));

        if (count($rows) === 1) {
            // Один показатель: наклон из одной строки — две почти горизонтальные
            // линии, и говорит он то же, что пара «было → стало».
            return [
                ...$cards,
                [
                    'type' => 'comparison',
                    'title' => 'Было и стало: '.$rows[0]['measure'],
                    'before' => $rows[0]['previous'],
                    'after' => $rows[0]['current'],
                    'before_label' => $fromLabel,
                    'after_label' => $toLabel,
                    'unit' => $rows[0]['unit'],
                    'growth_percent' => $rows[0]['growth_percent'],
                ],
                $table,
            ];
        }

        return [
            ...$cards,
            $table,
            [
                'type' => 'slope',
                'title' => 'Было и стало',
                'points' => $points,
                'from_label' => $fromLabel,
                'to_label' => $toLabel,
            ],
        ];
    }

    /**
     * Период по-русски, а не машинной датой.
     *
     * «2026-05-31 — 2026-06-30 → 2026-07-01 — 2026-07-31» — четыре ISO-даты
     * подряд, которые читатель разбирает вручную. Год не повторяется, если
     * он один и тот же: он и так один на весь заголовок.
     */
    private function periodLabel(mixed $period): ?string
    {
        if (! is_array($period)) {
            return null;
        }

        $start = $period['start'] ?? null;
        $end = $period['end'] ?? null;

        if (! is_string($start) || ! is_string($end)) {
            return null;
        }

        try {
            $from = new CarbonImmutable($start);
            $to = new CarbonImmutable($end);
        } catch (Throwable) {
            return $start.' — '.$end;
        }

        $sameYear = $from->format('Y') === $to->format('Y');
        $sameMonth = $sameYear && $from->format('m') === $to->format('m');

        // Месяц целиком называется месяцем: «июль 2026» вместо «1 — 31 июля».
        if ($sameMonth && $from->day === 1 && $to->format('Y-m-d') === $to->endOfMonth()->format('Y-m-d')) {
            return self::MONTHS_NOMINATIVE[(int) $from->format('n')].' '.$from->format('Y');
        }

        return sprintf(
            '%d %s%s — %d %s %s',
            $from->day,
            self::MONTHS_GENITIVE[(int) $from->format('n')],
            $sameYear ? '' : ' '.$from->format('Y'),
            $to->day,
            self::MONTHS_GENITIVE[(int) $to->format('n')],
            $to->format('Y'),
        );
    }

    /**
     * Первый ряд заданной единицы измерения.
     *
     * @param  list<array<string, mixed>>  $datasets
     * @return array<string, mixed>|null
     */
    private function firstOfUnit(array $datasets, string $unit): ?array
    {
        foreach ($datasets as $dataset) {
            if (($dataset['unit'] ?? 'count') === $unit) {
                return $dataset;
            }
        }

        return null;
    }

    /**
     * Пары «подпись, значение», отсортированные по убыванию.
     *
     * @param  list<string>  $labels
     * @param  list<float>  $values
     * @return list<array{0: string, 1: float}>
     */
    private function sortedPairs(array $labels, array $values): array
    {
        $pairs = [];

        foreach ($values as $index => $value) {
            $pairs[] = [$labels[$index] ?? '', $value];
        }

        usort($pairs, static fn (array $a, array $b): int => $b[1] <=> $a[1]);

        return $pairs;
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        $sorted = array_map(static fn (mixed $value): float => (float) $value, $values);
        sort($sorted);
        $middle = intdiv(count($sorted), 2);

        $median = count($sorted) % 2 === 1
            ? $sorted[$middle]
            : ($sorted[$middle - 1] + $sorted[$middle]) / 2;

        return Metrics::round((float) $median, 2);
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return list<float>
     */
    private function valuesOf(array $chart, string $measure): array
    {
        foreach ($chart['datasets'] as $dataset) {
            if ($dataset['label'] === $measure) {
                return array_map(static fn (mixed $value): float => (float) $value, $dataset['data']);
            }
        }

        return [];
    }

    private function titleOf(string $measure): string
    {
        return Measures::title($measure);
    }
}
