<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\Agent\Audience;
use App\DTO\Agent\QueryPlan;
use App\Services\Analytics\AnalyticsSchema;
use Carbon\CarbonImmutable;

/**
 * Формулировки с одним точным смыслом, на которых общий разбор ошибался (прогон 70 вопросов, 08.12.2026).
 *
 * Каждое правило срабатывает только на свою форму вопроса и не трогает остальные.
 */
trait PlansPinnedQuestions
{
    /**
     * «Кока кола» в номенклатуре записана латиницей: по-русски она читалась как вся категория «Колы».
     *
     * Только в вопросах о цене и продажах: у остатков свой разбор этого названия.
     */
    private function withBrandSpelling(string $query): string
    {
        if (preg_match('/сколько|прода|выручк|стоит|стоят|цен|закуп|постав|возвр|списа|перемещ|перемест/iu', $query) !== 1 || preg_match('/остат|налич|склад/iu', $query) === 1) {
            return $query;
        }

        return (string) preg_replace('/(?<![\p{L}])кока[\s-]*кол(?:а|ы|у|ой|е)(?![\p{L}])/iu', 'coca-cola', $query);
    }

    /**
     * «Каких товаров нет в наличии» и «перемещения между магазинами».
     *
     * @return list<QueryPlan>
     */
    private function planPinned(string $query): array
    {
        $q = str_replace('ё', 'е', $this->normalized($query));

        return $this->planTopOutOfStock($q, $query)
            ?: $this->planOutOfStock($q, $query)
            ?: $this->planTransfersBetween($q, $query);
    }

    /**
     * «У каких товаров из топ 50 по выручке за ноябрь сейчас нулевой остаток».
     *
     * Приходил топ по остатку: ни рейтинг продаж, ни условие «нулевой» в расчёт не попадали.
     *
     * @return list<QueryPlan>
     */
    private function planTopOutOfStock(string $q, string $query): array
    {
        if (preg_match('/(?<![\p{L}])из\s+топ\p{L}*[\s\-]*(\d{1,3})/u', $q, $top) !== 1
            || preg_match('/(?:нет|нету)\s+(?:в\s+наличи|остатк|на\s+остатк)|в\s+наличи\p{L}*\s+(?:нет|нету)|(?:нулев|отрицательн)\p{L}*\s+остат|остат\p{L}*\s+(?:равен\s+)?(?:нулев|ноль|нулю)|закончил/u', $q) !== 1) {
            return [];
        }

        $measure = match (true) {
            preg_match('/по\s+(?:марж|прибыл)/u', $q) === 1 => 'margin',
            preg_match('/по\s+(?:количеств|штук)/u', $q) === 1 => 'quantity',
            default => 'revenue',
        };

        $plan = $this->withNamedWarehouse(new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'table' => AnalyticsSchema::TABLE_STOCK,
                'measures' => ['quantity'],
                'dimensions' => ['product_name'],
                'order_by' => 'quantity',
                'order_direction' => 'asc',
                'limit' => 100,
                'materiality' => [['measure' => 'quantity', 'at_most' => 0]],
                'list_measures' => true,
                'within_top' => [
                    'dimension' => 'product_name',
                    'measure' => $measure,
                    'limit' => max(1, min(100, (int) $top[1])),
                ] + ($this->namedPeriodArguments($q) ?? ['period' => 'last_30_days']),
            ],
            stage: 'Ищу товары из топа без остатка',
            rationale: 'участники рейтинга продаж, чей остаток сейчас не больше нуля',
            focus: 'Остаток берётся текущий, рейтинг — за названный период. Первой строкой назови, у скольких товаров из топа остаток '
                .'не больше нуля (rows_matching_threshold), затем перечисли их. Отрицательный остаток — расхождение учёта, скажи об этом.',
            periodIsDeliberate: true,
        ), $query);

        // Названный магазин ограничивает и сам рейтинг: топ этого магазина, а не сети.
        $stores = array_values(array_filter(
            (array) ($plan->arguments['filters'] ?? []),
            static fn (array $filter): bool => ($filter['column'] ?? null) === 'warehouse',
        ));

        if ($stores === []) {
            return [$plan];
        }

        $arguments = $plan->arguments;
        $arguments['within_top']['filters'] = $stores;

        return [new QueryPlan(
            tool: $plan->tool,
            arguments: $arguments,
            stage: $plan->stage,
            rationale: $plan->rationale,
            focus: $plan->focus,
            periodIsDeliberate: true,
        )];
    }

    /**
     * Участники прошлого рейтинга: «какая у них маржа», «а в октябре как они продавались».
     *
     * @param  array<string, mixed>  $arguments  аргументы прошлой сводки
     * @return array<string, mixed>|null null — прошлый расчёт не рейтинг продаж
     */
    private function membersOf(array $arguments): ?array
    {
        if (isset($arguments['within_top'])) {
            return $arguments['within_top'];
        }

        $dimensions = array_values((array) ($arguments['dimensions'] ?? []));

        if (isset($arguments['table']) || isset($arguments['materiality']) || count($dimensions) !== 1
            || ! in_array($dimensions[0], ['product_name', 'category', 'warehouse'], true)
            || ! isset($arguments['limit'], $arguments['order_by']) || (int) $arguments['limit'] > 100
            || ! in_array($arguments['order_by'], (array) ($arguments['measures'] ?? []), true)) {
            return null;
        }

        return [
            'dimension' => $dimensions[0],
            'measure' => $arguments['order_by'],
            'limit' => (int) $arguments['limit'],
            'order_direction' => $arguments['order_direction'] ?? 'desc',
        ] + array_intersect_key($arguments, ['period' => 0, 'period_start' => 0, 'period_end' => 0, 'filters' => 0]);
    }

    /**
     * Слово «нет» принималось за название товара, а модель отбирала строки с минусом вместо товаров без остатка.
     *
     * @return list<QueryPlan>
     */
    private function planOutOfStock(string $q, string $query): array
    {
        if (preg_match('/(?:нет|нету)\s+в\s+наличи|в\s+наличи\p{L}*\s+(?:нет|нету)|нулев\p{L}*\s+остат/u', $q) !== 1) {
            return [];
        }

        $rest = (string) preg_replace(
            '/(?<![\p{L}\d])(?:каких|какие|каким|что|чего|у|нас|товар\p{L}*|позици\p{L}*|нет|нету|в|во|на|наличи\p{L}*|сейчас|склад\p{L}*|магазин\p{L}*|нулев\p{L}*|остат\p{L}*|с|покажи|показать|список|перечень|все|амид[\s-]*\d*)(?![\p{L}\d])/u',
            ' ',
            $q,
        );

        // Назван товар («молока нет в наличии») — это вопрос о нём, его разбирает общий путь.
        if (preg_match('/\p{L}/u', $rest) === 1) {
            return [];
        }

        return [$this->withNamedWarehouse(new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'table' => AnalyticsSchema::TABLE_STOCK,
                'measures' => ['quantity'],
                'dimensions' => ['product_name'],
                'order_by' => 'quantity',
                'order_direction' => 'asc',
                'limit' => 20,
                'materiality' => [['measure' => 'quantity', 'at_most' => 0]],
                'disclose_unlisted' => true,
            ],
            stage: 'Ищу товары без остатка',
            rationale: 'товары, суммарный остаток которых не больше нуля',
            focus: 'Первой строкой назови, сколько товаров без остатка (rows_matching_threshold). Это позиции, у которых в выгрузке остатков '
                .'сумма равна нулю или отрицательна; отрицательный остаток — расхождение учёта, скажи об этом. '
                .'Если показано меньше строк, чем всего подошло, скажи, что показаны первые с самым большим минусом.',
            periodIsDeliberate: true,
        ), $query)];
    }

    /**
     * Откуда и куда: итог без направлений читался как «перемещений между магазинами в данных нет».
     *
     * @return list<QueryPlan>
     */
    private function planTransfersBetween(string $q, string $query): array
    {
        if (preg_match('/перемещ/u', $q) !== 1 || preg_match('/между|откуда\s+(?:и\s+)?куда/u', $q) !== 1) {
            return [];
        }

        $period = $this->namedPeriodArguments($q) ?? ['period' => 'last_30_days'];

        return [new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'table' => AnalyticsSchema::TABLE_TRANSFERS,
                'measures' => ['transfer_amount', 'documents_count'],
                'dimensions' => ['from_warehouse', 'to_warehouse'],
                'order_by' => 'transfer_amount',
                'order_direction' => 'desc',
                'limit' => 15,
                'list_measures' => true,
            ] + $period,
            stage: 'Считаю перемещения по направлениям',
            rationale: 'перемещения: откуда и куда',
            focus: 'Назови общую сумму перемещений за период и самые крупные направления «откуда → куда». Центральный склад и РЦ — склады, не магазины.',
            periodIsDeliberate: true,
        )];
    }

    /**
     * Уточнения, которым нужен прошлый вопрос: «какая разница между ними», «какая у них маржа», «в какой неделе меньше всего».
     *
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function planPinnedFollowUp(string $query, string $previousQuery, ?Audience $audience, array $earlierQueries): array
    {
        $q = str_replace('ё', 'е', $this->normalized($query));
        $audience = $audience !== null && $audience->isKnown() ? $audience : $this->audiences->resolve(null, $previousQuery);

        return $this->planDifference($q, $previousQuery, $audience, $earlierQueries)
            ?: $this->planMeasureOfThem($q, $previousQuery, $audience, $earlierQueries)
            ?: $this->planExtremeStep($q, $previousQuery, $audience, $earlierQueries);
    }

    /**
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function planDifference(string $q, string $previousQuery, Audience $audience, array $earlierQueries): array
    {
        if (preg_match('/^(?:(?:а|и|ну)\s+)?(?:какая\s+|какова\s+)?(?:разница|разрыв)(?:\s+между\s+ними)?[\s?.!]*$|^(?:(?:а|и|ну)\s+)?на\s?сколько\s+(?:\p{L}+\s+)?(?:больше|меньше|отличаются)[\s?.!]*$/u', $q) !== 1
            || $this->warehouses === null) {
            return [];
        }

        $stores = [];

        foreach ([$previousQuery, ...$earlierQueries] as $earlier) {
            $stores = array_values(array_unique([...$stores, ...$this->warehouses->namedIn($earlier)]));

            if (count($stores) >= 2) {
                break;
            }
        }

        $previousPlans = $this->planPrevious($previousQuery, $audience, $earlierQueries);
        $previous = $previousPlans === [] ? null : $previousPlans[0];

        if (count($stores) !== 2 || $previous === null || $previous->tool !== 'run_pivot_query' || isset($previous->arguments['table'])) {
            return [];
        }

        $measure = (string) ($previous->arguments['measures'][0] ?? 'revenue');
        $filters = array_values(array_filter(
            (array) ($previous->arguments['filters'] ?? []),
            static fn (array $filter): bool => ($filter['column'] ?? null) !== 'warehouse',
        ));
        $filters[] = ['column' => 'warehouse', 'operator' => 'in', 'value' => $stores];

        return [new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => [$measure],
                'dimensions' => ['warehouse'],
                'filters' => $filters,
                'order_by' => $measure,
                'order_direction' => 'desc',
                'limit' => 2,
                'difference' => true,
            ] + array_intersect_key($previous->arguments, ['period' => 0, 'period_start' => 0, 'period_end' => 0]),
            stage: 'Считаю разницу между названными',
            rationale: 'разница между двумя магазинами из разговора',
            focus: 'Спрошена разница. Она уже посчитана инструментом (difference): назови оба значения и разницу, сам не вычисляй.',
            periodIsDeliberate: true,
        )];
    }

    /**
     * «Выручка по молоку и хлебу» → «а в октябре»: деталь меняется у обоих товаров, а не только у второго.
     *
     * Товары прошлого вопроса узнаются по планам, различающимся только отбором. Реплика, назвавшая свой товар, остаётся одна.
     *
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function forEveryComparedProduct(QueryPlan $reply, string $query, string $previousQuery, ?Audience $audience, array $earlierQueries): array
    {
        $audience = $audience !== null && $audience->isKnown() ? $audience : $this->audiences->resolve(null, $previousQuery);
        $previous = $this->planPrevious($previousQuery, $audience, $earlierQueries);

        $ofProduct = static fn (array $filter): bool => in_array($filter['column'] ?? null, ['product_name', 'category', 'sku'], true);
        $products = static fn (QueryPlan $plan): array => array_values(array_filter((array) ($plan->arguments['filters'] ?? []), $ofProduct));
        $shape = static fn (QueryPlan $plan): array => [$plan->tool, array_diff_key($plan->arguments, ['filters' => 0])];

        if (count($previous) < 2 || $products($reply) !== $products($previous[count($previous) - 1])) {
            return [$reply];
        }

        foreach ($previous as $plan) {
            if ($plan->tool !== 'run_pivot_query' || $products($plan) === [] || $shape($plan) != $shape($previous[0])) {
                return [$reply];
            }
        }

        $rest = array_values(array_filter(
            (array) ($reply->arguments['filters'] ?? []),
            static fn (array $filter): bool => ! $ofProduct($filter),
        ));

        return array_map(static fn (QueryPlan $plan): QueryPlan => new QueryPlan(
            $reply->tool,
            [...$reply->arguments, 'filters' => [...$products($plan), ...$rest]],
            $reply->stage,
            $reply->rationale,
            $reply->focus,
            $reply->focusRow,
            $reply->focusRows,
            $reply->periodIsDeliberate,
        ), $previous);
    }

    /**
     * «Какая у них маржа» после рейтинга: тот же рейтинг с добавленным показателем — те же строки.
     *
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function planMeasureOfThem(string $q, string $previousQuery, Audience $audience, array $earlierQueries): array
    {
        $words = [
            'маржа|прибыль' => 'margin', 'выручка' => 'revenue', 'рентабельность' => 'margin_percent',
            'количество' => 'quantity', 'себестоимость' => 'cost',
        ];
        $measure = null;

        foreach ($words as $pattern => $name) {
            // «…а какая у них маржа в ноябре?» — показатель тех же строк за названный месяц.
            if (preg_match('/^(?:(?:а|и)\s+)?(?:(?:какая|какой|какова|какое|сколько)\s+)?(?:(?:у\s+них|по\s+ним)\s+(?:'.$pattern.')|(?:'.$pattern.')\s+(?:у\s+них|по\s+ним))(?:\s+(?:в|за)\s+\p{L}+(?:\s+\d{4})?)?[\s?.!]*$/u', $q) === 1) {
                $measure = $name;
            }
        }

        if ($measure === null) {
            return [];
        }

        $previousPlans = $this->planPrevious($previousQuery, $audience, $earlierQueries);
        $previous = $previousPlans === [] ? null : $previousPlans[count($previousPlans) - 1];

        if ($previous === null || $previous->tool !== 'run_pivot_query' || isset($previous->arguments['table'])
            || ! in_array($previous->arguments['dimensions'][0] ?? '', ['product_name', 'category', 'warehouse'], true)) {
            return [];
        }

        $arguments = $previous->arguments;
        $members = $this->membersOf($arguments);
        $arguments['measures'] = array_values(array_unique([...(array) $arguments['measures'], $measure]));
        $arguments['list_measures'] = true;

        // Месяц, названный в реплике, меняет период показателя; состав строк остаётся прошлым (within_top держит свой период).
        $named = $this->periods->monthsNamedIn($q);

        if (count($named) === 1) {
            unset($arguments['period']);
            $arguments['period_start'] = $named[0]['start'];
            $arguments['period_end'] = $named[0]['end'];
        }

        // Итоги должны быть по «ним», а не по всему ассортименту: иначе маржа сети читалась как маржа пяти товаров.
        if ($members !== null) {
            $arguments['within_top'] = $members;
        }

        return [new QueryPlan(
            tool: 'run_pivot_query',
            arguments: $arguments,
            stage: 'Дополняю прошлый перечень',
            rationale: 'показатель по строкам прошлого ответа',
            focus: 'Это те же строки, что в прошлом ответе. Назови запрошенный показатель по каждой из них.'
                .(count($named) === 1 ? ' Показатель взят за месяц, названный в вопросе, а состав строк — из прошлого рейтинга; скажи об этом одной фразой.' : ''),
            periodIsDeliberate: true,
        )];
    }

    /**
     * «В какой неделе было меньше всего» после ряда: тот же отбор и период. Неполные крайние недели не сравниваются.
     *
     * Прежде такая реплика теряла товар, магазин и месяц и называла неполную неделю всей сети за 90 дней.
     *
     * @param  list<string>  $earlierQueries
     * @return list<QueryPlan>
     */
    private function planExtremeStep(string $q, string $previousQuery, Audience $audience, array $earlierQueries): array
    {
        if (preg_match('/^(?:(?:а|и)\s+)?(?:в\s+)?(?:какой|какую|какая)\s+(?:\p{L}+\s+)?(недел\p{L}*)\s+(?:(?:было|была|продали|вышло)\s+)?(?:(?:продано\s+)?)(меньше|больше)\s+всего(?:\s+(?:было|продали|продаж))?[\s?.!]*$/u', $q, $match) !== 1) {
            return [];
        }

        $previousPlans = $this->planPrevious($previousQuery, $audience, $earlierQueries);
        $previous = $previousPlans === [] ? null : $previousPlans[count($previousPlans) - 1];

        if ($previous === null || ! in_array($previous->tool, ['analyze_trend', 'run_pivot_query'], true) || isset($previous->arguments['table'])) {
            return [];
        }

        $measure = (string) ($previous->arguments['measure'] ?? $previous->arguments['measures'][0] ?? 'revenue');
        $period = array_intersect_key($previous->arguments, ['period' => 0, 'period_start' => 0, 'period_end' => 0]);
        $note = '';

        [$period, $note] = $this->fullWeeks($period);

        return [new QueryPlan(
            tool: 'run_pivot_query',
            arguments: [
                'measures' => [$measure],
                'dimensions' => ['week'],
                'filters' => array_values((array) ($previous->arguments['filters'] ?? [])),
                'order_by' => $measure,
                'order_direction' => $match[2] === 'меньше' ? 'asc' : 'desc',
                'limit' => 60,
            ] + $period,
            stage: 'Ищу неделю в прошлом ряду',
            rationale: 'крайняя неделя ряда из прошлого вопроса',
            focus: 'Товар, магазин и период взяты из прошлого вопроса. Первой строкой назови неделю с '
                .($match[2] === 'меньше' ? 'наименьшим' : 'наибольшим').' значением — это первая строка результата.'.$note,
            periodIsDeliberate: true,
        )];
    }

    /**
     * Названный датами период, ужатый до полных недель, и фраза об этом: крайние неполные недели с полными не сравниваются.
     *
     * @param  array<string, mixed>  $period
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function fullWeeks(array $period): array
    {
        if (! isset($period['period_start'], $period['period_end'])) {
            return [$period, ''];
        }

        $from = CarbonImmutable::parse($period['period_start']);
        $from = $from->isMonday() ? $from : $from->next(CarbonImmutable::MONDAY);
        $to = CarbonImmutable::parse($period['period_end']);
        $to = $to->isSunday() ? $to : $to->previous(CarbonImmutable::SUNDAY);

        if (! $from->lessThan($to)) {
            return [$period, ''];
        }

        return [
            ['period_start' => $from->toDateString(), 'period_end' => $to->toDateString()],
            ' Взяты только полные недели: '.$from->format('d.m.Y').' – '.$to->format('d.m.Y').'. Скажи об этом.',
        ];
    }

    /**
     * Две последних названных в разговоре периода, ранний первым; null — их меньше двух.
     *
     * @param  list<string>  $history  прежние вопросы от ближнего к дальнему
     * @return array{0: array{period_start: string, period_end: string}, 1: array{period_start: string, period_end: string}}|null
     */
    private function twoDiscussedPeriods(array $history): ?array
    {
        $periods = [];

        foreach ($history as $earlier) {
            $period = $this->namedPeriodArguments($this->normalized($earlier));

            if (isset($period['period_start'], $period['period_end'])) {
                $periods[$period['period_start'].$period['period_end']] = $period;
            }

            if (count($periods) === 2) {
                $periods = array_values($periods);
                usort($periods, static fn (array $a, array $b): int => $a['period_start'] <=> $b['period_start']);

                return [$periods[0], $periods[1]];
            }
        }

        return null;
    }

    /**
     * Уточнить готовый план словами вопроса: чеки рядом со средним чеком, средний чек по неделям, списания по видам
     * операции и в процентах от выручки, перечень упавших.
     */
    private function withQuestionDetails(QueryPlan $plan, string $query): QueryPlan
    {
        $q = str_replace('ё', 'е', $this->normalized($query));
        $arguments = $plan->arguments;
        $tool = $plan->tool;
        $focus = '';
        $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);

        // «Средний чек по неделям»: разбор среднего чека недель не имеет и отвечал «таких данных нет».
        if ($tool === 'analyze_average_check' && preg_match('/по\s+(дням|неделям|месяцам)/u', $q, $grain) === 1) {
            $dimension = ['дням' => 'day', 'неделям' => 'week', 'месяцам' => 'month'][$grain[1]];
            $tool = 'run_pivot_query';
            $span = array_intersect_key($arguments, ['period' => 0, 'period_start' => 0, 'period_end' => 0]);
            $compareWeeks = $dimension === 'week' && preg_match('/менял|измен|динамик|сравн|сопостав|полн\p{L}*\s+недел/u', $q) === 1;
            [$span, $weeks] = $compareWeeks ? $this->fullWeeks($span) : [$span, ''];
            $arguments = [
                'measures' => ['average_check', 'orders_count', 'revenue'],
                'dimensions' => [$dimension],
                'order_by' => $dimension,
                'order_direction' => 'asc',
                'limit' => 100,
                'list_measures' => true,
            ] + $span
                + (empty($arguments['warehouse']) ? [] : ['filters' => [['column' => 'warehouse', 'operator' => 'eq', 'value' => $arguments['warehouse']]]]);
            $focus = ' Назови средний чек по каждому шагу. Крайние неполные недели и месяцы с полными не сравнивай.'.$weeks;
        }

        // Дни недели сложены из разного числа дней (в ноябре 5 воскресений против 4 суббот): без числа дней
        // инструмент не может пересчитать на день, и «самый сильный день» решало количество дней в месяце.
        if ($tool === 'run_pivot_query' && $table === AnalyticsSchema::TABLE_SALES && ($arguments['dimensions'] ?? null) === ['weekday']
            && ! in_array('days_count', (array) ($arguments['measures'] ?? []), true)) {
            $arguments['measures'] = [...(array) ($arguments['measures'] ?? []), 'days_count'];
        }

        if ($tool === 'run_pivot_query' && $table === AnalyticsSchema::TABLE_SALES) {
            $measures = (array) ($arguments['measures'] ?? []);
            $withoutAverage = (string) preg_replace('/средн\p{L}*\s+чек\p{L}*/u', ' ', $q);

            // «По выручке, чекам и среднему чеку»: самих чеков в расчёте не было.
            if (in_array('average_check', $measures, true) && preg_match('/(?<![\p{L}])чек(?:ам|ов|и|у|а)?(?![\p{L}])/u', $withoutAverage) === 1) {
                $arguments['measures'] = array_values(array_unique([...$measures, 'orders_count']));
                $arguments['list_measures'] = true;
            }
        }

        if ($table === AnalyticsSchema::TABLE_WRITEOFFS && $tool === 'run_pivot_query') {
            if (preg_match('/по\s+причинам|причин\p{L}*\s+списан|по\s+видам\s+списан/u', $q) === 1) {
                $arguments['dimensions'] = ['operation'];
                $arguments['list_measures'] = true;
                $focus = ' Причина в самих документах списания почти не заполнена: разбивка сделана по виду операции. Скажи об этом.';
            }

            if (preg_match('/(?:процент\p{L}*|%|дол[яюи])\s+(?:\p{L}+\s+)?(?:от|в|к)\s+(?:выручк|продаж|оборот)/u', $q) === 1
                && in_array($arguments['dimensions'] ?? [], [['warehouse'], ['category']], true)) {
                $arguments['percent_of_revenue'] = true;
                $arguments['limit'] = 100;
                $focus = ' Процент списаний от выручки уже посчитан инструментом (percent_of_revenue): называй его, своих делений не делай.';
            }
        }

        // «У каких магазинов упала выручка» — это все такие магазины, а не три крупнейших.
        if ($tool === 'explain_change' && in_array($arguments['dimension'] ?? '', ['warehouse', 'category'], true)
            && preg_match('/(?<![\p{L}])(?:у\s+каких|какие|в\s+каких)(?![\p{L}])/u', $q) === 1) {
            $down = preg_match('/упал|снизил|сократ|просел|уменьш|падени/u', $q) === 1;
            $up = preg_match('/вырос|выросл|увеличил|прибавил|рост/u', $q) === 1;

            if ($down !== $up) {
                $arguments['list_changes'] = $down ? 'down' : 'up';
                $focus = ' Сколько позиций изменилось в названную сторону и полный перечень приложение допишет под ответом: назови число и крупнейшие.';
            }
        }

        // «По магазинам» — это все магазины: модель называла три из двадцати, а прочие не были видны нигде.
        $everyStore = preg_match('/(?<![\p{L}])(?:по\s+(?:всем\s+)?(?:магазинам|складам|точкам|филиалам)|по\s+каждо(?:му|й)\s+(?:магазину|складу|точке|филиалу))(?![\p{L}])/u', $q) === 1
            && $this->explicitTopN($q) === null;

        if ($everyStore && $tool === 'run_pivot_query'
            && in_array($arguments['dimensions'] ?? null, [['warehouse'], ['from_warehouse'], ['to_warehouse']], true)) {
            $arguments['limit'] = 100;
            $arguments['list_measures'] = true;
            $focus .= ' Перечень по всем магазинам приложение допишет под ответом: назови итог и крайние значения, строки не перечисляй.';
        }

        if ($everyStore && $tool === 'explain_change' && ($arguments['dimension'] ?? '') === 'warehouse' && ! isset($arguments['list_changes'])) {
            $arguments['list_changes'] = 'all';
            $focus .= ' Изменение по каждому магазину приложение допишет под ответом: назови общий итог и крайние значения.';
        }

        if ($tool === $plan->tool && $arguments === $plan->arguments) {
            return $plan;
        }

        return new QueryPlan(
            tool: $tool,
            arguments: $arguments,
            stage: $plan->stage,
            rationale: $plan->rationale,
            focus: trim(($plan->focus ?? '').$focus) ?: null,
            focusRow: $plan->focusRow,
            focusRows: $plan->focusRows,
            periodIsDeliberate: $plan->periodIsDeliberate,
        );
    }
}
