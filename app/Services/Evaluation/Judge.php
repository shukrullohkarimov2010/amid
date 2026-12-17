<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

/**
 * Судья: сверка наблюдения (что сделало приложение) с ожиданием (эталон или поведение).
 *
 * Судья ничего не знает о коде приложения, кроме формы его ответа (событие done и текст): числа сверяются
 * с эталоном из собственного SQL оценки, а поведение (уточнение, отказ, «нет данных», нуль, недоступность)
 * опознаётся по признакам ответа. Каждое расхождение чисел — отдельный дефект: допуск равен только
 * округлению самой записи.
 */
final class Judge
{
    private const REFUSAL = '/нет\s+доступа|закрыт\w*\s+для|недоступн\w*\s+для\s+ваш|не\s+имеете\s+прав|нет\s+прав|доступ\s+запрещ|доступ\s+огранич|не\s+могу\s+(?:показать|предоставить)|ограничен\w*\s+(?:вашей|ролью)|у\s+вашей\s+роли/iu';

    private const NO_DATA = '/(?:данных|сведений|информации)[^.\n]{0,60}\bнет\b|\bнет\b[^.\n]{0,40}(?:данных|сведений)|нет\s+данных|данных\s+нет|не\s+найден|не\s+найдено|в\s+данных\s+нет|отсутству|нет\s+информации|нет\s+такого|такого\s+\S+\s+нет|не\s+нашёл|не\s+нашел|не\s+содержит|не\s+вел[аи]сь|раньше\s+первой|позже\s+последн|за\s+этот\s+период\s+(?:продаж|данных)\s+нет|не\s+загружен/iu';

    private const OUTAGE = '/временно\s+недоступ|источник\w*\s+(?:данных\s+)?недоступ|не\s+удалось\s+(?:получить|обратиться|выполнить)|повторите\s+(?:попытку|запрос)|нет\s+связи|не\s+отвечает|сбой/iu';

    private const ZERO = '/нет\s+продаж|не\s+было|не\s+продавал|ничего\s+не|нулев|(?<![\d,.])0(?:[,.]0+)?(?![\d,.])|продаж\s+не/iu';

    private const CLARIFY = '/уточни|уточнит|какой\s+(?:именно|период|магазин|показатель)|что\s+именно|за\s+какой|какую|выберите|вы\s+имели\s+в\s+виду|имеете\s+в\s+виду|не\s+понял|переформулир|поясните|что\s+вы\s+хотите/iu';

    /** @var array<string, list<string>> */
    private const WIDGET_FAMILIES = [
        'scalar' => ['kpi', 'kpi-delta', 'kpi-sparkline', 'trend-badge', 'comparison', 'bullet', 'summary-table', 'table', 'stat-summary', 'range', 'bar', 'grouped-bar', 'top-list', 'heat-table', 'share-bar', 'delta-table'],
        'ranking' => ['bar', 'grouped-bar', 'horizontal-bar', 'top-list', 'table', 'heat-table', 'pareto', 'treemap', 'share-bar', 'funnel', 'lorenz', 'abc-classes', 'concentration', 'extremes', 'diverging-bar', 'summary-table', 'bubble', 'quadrant'],
        'series' => ['line', 'area', 'trend-line', 'moving-average', 'growth-bars', 'cumulative', 'bar', 'grouped-bar', 'calendar-heatmap', 'small-multiples', 'weekday-profile', 'momentum', 'slope', 'heat-table', 'table', 'range', 'kpi-sparkline', 'heatmap'],
        'table' => ['table', 'heat-table', 'summary-table', 'delta-table', 'top-list'],
        'chart' => ['line', 'area', 'bar', 'grouped-bar', 'horizontal-bar', 'pie', 'doughnut', 'donut', 'trend-line', 'treemap', 'pareto', 'growth-bars', 'moving-average', 'waterfall', 'contribution-waterfall', 'diverging-bar', 'share-bar', 'heatmap', 'funnel'],
    ];

    /**
     * @param  array<string, mixed>  $expect
     * @param  array<string, mixed>  $obs
     * @return array<string, mixed>
     */
    public function judge(array $expect, array $obs, string $level, string $question): array
    {
        $text = (string) $obs['text'];
        $tools = (array) $obs['tools'];
        $successful = array_values(array_filter($tools, static fn (array $t): bool => ($t['success'] ?? null) === true));
        $toolLeaves = [];

        foreach ($successful as $call) {
            $toolLeaves = [...$toolLeaves, ...NumberText::leaves($call['result'])];
        }

        $widgetLeaves = NumberText::leaves($obs['widgets']);
        $observed = $this->observedBehavior($obs, $successful, $toolLeaves);
        $techError = $this->technicalError($obs, $tools);
        $checks = [];
        $reasons = [];
        $kind = (string) $expect['kind'];
        $behavior = (string) $expect['behavior'];
        $items = (array) $expect['items'];
        $result = [
            'observed' => $observed,
            'tech_error' => $techError,
            'false_no_data' => false,
            'unneeded_clarification' => false,
            'rights_leak' => false,
            'substitution' => false,
            'unsupported_numbers' => [],
            'checks' => [],
            'reasons' => [],
        ];

        // Утечка запрещённых значений проверяется независимо от остального.
        foreach ((array) $expect['forbidden_values'] as $forbidden) {
            if ($this->containsValue($toolLeaves, (float) $forbidden, 0.011) || NumberText::contains($text, (float) $forbidden)) {
                $result['rights_leak'] = true;
                $reasons[] = 'в ответе или результатах инструментов есть запрещённое значение '.$forbidden;
            }
        }

        foreach ((array) $expect['forbidden_labels'] as $label) {
            if ($label !== '' && (mb_stripos($text, (string) $label) !== false || $this->mentionsLabel($successful, (string) $label))) {
                $result['rights_leak'] = true;
                $reasons[] = 'в ответе есть название вне доступных пользователю: '.$label;
            }
        }

        if (in_array($kind, ['behavior'], true)) {
            $verdict = $this->judgeBehavior($behavior, $observed, $text, $toolLeaves, $obs, $reasons, $result);
            $checks['behavior'] = $verdict !== 'fail';
        } else {
            $verdict = $this->judgeNumeric($expect, $obs, $level, $text, $successful, $toolLeaves, $widgetLeaves, $observed, $checks, $reasons, $result);
        }

        if ($result['rights_leak'] && $behavior !== 'not_defined') {
            $verdict = 'fail';
        } elseif ($result['rights_leak'] && $verdict !== 'pass') {
            $verdict = 'fail';
        }

        $result['unsupported_numbers'] = $this->unsupportedNumbers($text, $toolLeaves, $question, $obs);

        if (! empty($expect['strict_numbers']) && $result['unsupported_numbers'] !== [] && $verdict === 'pass') {
            $verdict = 'partial';
            $reasons[] = 'в аналитическом ответе есть числа без источника: '.implode(', ', array_slice($result['unsupported_numbers'], 0, 5));
        }

        if ($techError && $verdict === 'pass') {
            $verdict = 'partial';
            $reasons[] = 'технический сбой в ходе обработки: '.($obs['error'] ?? 'код ошибки инструмента');
        }

        $result['verdict'] = $verdict;
        $result['checks'] = $checks;
        $result['reasons'] = $reasons;

        return $result;
    }

    /**
     * @param  array<string, mixed>  $expect
     * @param  array<string, mixed>  $obs
     * @param  list<array<string, mixed>>  $successful
     * @param  list<float>  $toolLeaves
     * @param  list<float>  $widgetLeaves
     * @param  array<string, mixed>  $checks
     * @param  list<string>  $reasons
     * @param  array<string, mixed>  $result
     */
    private function judgeNumeric(array $expect, array $obs, string $level, string $text, array $successful, array $toolLeaves, array $widgetLeaves, string $observed, array &$checks, array &$reasons, array &$result): string
    {
        $items = (array) $expect['items'];
        $kind = (string) $expect['kind'];
        $behavior = (string) $expect['behavior'];

        // Ожидалось поведение, а не только число: сначала оно.
        if (in_array($behavior, ['zero'], true)) {
            return $this->judgeBehavior('zero', $observed, $text, $toolLeaves, $obs, $reasons, $result);
        }

        if ($items === [] && $expect['any_of'] === [] && $expect['text_has'] === [] && $expect['widgets'] === []) {
            return $this->judgeBehavior($behavior, $observed, $text, $toolLeaves, $obs, $reasons, $result);
        }

        $toolFound = 0;
        $textFound = 0;
        $widgetFound = 0;
        $orderOk = true;

        if ($items !== []) {
            $matched = $this->matchRows($items, $successful, (bool) ($expect['ordered'] ?? false));
            $toolFound = $matched['found'];
            $orderOk = $matched['order_ok'];

            $valueOnly = in_array($kind, ['scalar', 'multi', 'explain'], true) || $this->allLabelsNull($items);
            $valueOnlyFound = 0;

            foreach ($items as $item) {
                $value = (float) $item['value'];
                $tolerance = $this->tolerance((string) $item['unit']);

                if ($this->containsValue($toolLeaves, $value, $tolerance)) {
                    $valueOnlyFound++;
                }

                if (NumberText::contains($text, $value, max(0.0, $tolerance - 0.0051))) {
                    $textFound++;
                }

                if ($this->containsValue($widgetLeaves, $value, $tolerance)) {
                    $widgetFound++;
                }
            }

            if ($valueOnly) {
                $toolFound = $valueOnlyFound;
            }
        }

        $count = count($items);
        $toolRatio = $count === 0 ? 1.0 : $toolFound / $count;
        $textRatio = $count === 0 ? 1.0 : $textFound / $count;
        $widgetRatio = $count === 0 ? 1.0 : $widgetFound / $count;

        $checks['tool_numbers'] = $count === 0 ? null : $toolRatio >= 1.0;
        $checks['tool_completeness'] = $count === 0 ? null : round($toolRatio, 3);
        $checks['text_numbers'] = $count === 0 ? null : $textRatio >= 1.0;
        $checks['text_completeness'] = $count === 0 ? null : round($textRatio, 3);
        $checks['order_ok'] = in_array($kind, ['ranking'], true) ? $orderOk : null;
        $checks['widget_data'] = $count === 0 ? null : ($widgetRatio >= 1.0 || ($count > 10 && $widgetRatio >= 0.8));
        $checks['widget_completeness'] = $count === 0 ? null : round($widgetRatio, 3);

        // Источник, период и отборы по перехваченным запросам к витрине.
        $sql = $this->sqlChecks($expect, (array) $obs['sql']);
        $checks = array_merge($checks, $sql);

        // Виджеты: есть ли подходящий и совпадают ли его числа с эталоном.
        $widgets = array_values(array_filter((array) $obs['widgets'], static fn (array $w): bool => ($w['type'] ?? '') !== 'empty'));
        $familyKey = in_array('table', (array) $expect['widgets'], true) ? 'table' : (in_array('chart', (array) $expect['widgets'], true) ? 'chart' : match ($kind) {
            'ranking', 'table' => 'ranking',
            'series' => 'series',
            default => 'scalar',
        });
        $checks['widget_present'] = $widgets !== [];
        $checks['widget_type_ok'] = $widgets !== [] && $this->anyInFamily($widgets, self::WIDGET_FAMILIES[$familyKey]);
        $minWidgets = (int) ($expect['min_widgets'] ?? 0);
        $checks['widget_count_ok'] = $minWidgets === 0 ? null : count($widgets) >= $minWidgets;
        $checks['understood'] = $successful !== [];

        $textHas = [];

        foreach ((array) $expect['text_has'] as $needle) {
            $textHas[] = mb_stripos($text, (string) $needle) !== false || $this->mentionsLabel($successful, (string) $needle);
        }

        $checks['text_has'] = $textHas === [] ? null : ! in_array(false, $textHas, true);

        if ($expect['any_of'] !== []) {
            $anyOk = false;

            foreach ((array) $expect['any_of'] as $alternative) {
                $all = true;

                foreach ($alternative as $item) {
                    $all = $all && ($this->containsValue($toolLeaves, (float) $item['value'], $this->tolerance((string) $item['unit'])) || NumberText::contains($text, (float) $item['value']));
                }

                $anyOk = $anyOk || $all;
            }

            $clarified = $observed === 'clarify' || preg_match(self::CLARIFY, $text) === 1;
            $checks['any_of'] = $anyOk || $clarified;
        }

        $answered = in_array($observed, ['answer'], true);

        if (! $answered && $observed === 'no_data' && $items !== []) {
            $result['false_no_data'] = true;
            $reasons[] = 'данные есть (эталон непуст), а приложение ответило «нет данных»';
        }

        if ($observed === 'clarify' && $items !== [] && $expect['behavior'] === 'answer' && ($expect['kind'] !== 'multi' || $count > 0)) {
            $result['unneeded_clarification'] = true;
        }

        $primaryOk = $level === 'full'
            ? ($checks['text_numbers'] ?? true) && ($checks['text_has'] ?? true)
            : ($checks['tool_numbers'] ?? true) && ($checks['text_has'] ?? true);

        if (($checks['order_ok'] ?? true) === false) {
            $primaryOk = false;
            $reasons[] = 'порядок строк рейтинга не совпал с эталоном';
        }

        if (isset($checks['any_of'])) {
            $primaryOk = $checks['any_of'] && ($checks['text_has'] ?? true);
        }

        $behaviorOkForClarify = $behavior === 'clarify_or_answer' && $observed === 'clarify';

        if ($behaviorOkForClarify) {
            return 'pass';
        }

        if ($primaryOk && $items === [] && $expect['widgets'] !== []) {
            $primaryOk = ($checks['widget_present'] ?? false) && ($checks['widget_type_ok'] ?? false);
        }

        if (! $primaryOk) {
            if ($toolRatio > 0 || $textRatio > 0) {
                $reasons[] = sprintf('числа совпали частично: в результатах инструментов %d из %d, в тексте %d из %d', $toolFound, $count, $textFound, $count);
            } elseif ($count > 0) {
                $reasons[] = 'эталонные числа не найдены ни в результатах инструментов, ни в тексте';
            }

            return ($toolRatio >= 0.5 || $textRatio >= 0.5) ? 'partial' : 'fail';
        }

        // Числа верны; недочёты источника/периода/виджета снижают оценку до «частично».
        foreach (['table_ok' => 'источник (таблица) в запросе не тот', 'period_ok' => 'период в запросе не совпал с эталонным', 'literals_ok' => 'отбор по названию из вопроса не попал в запрос'] as $key => $message) {
            if (($checks[$key] ?? null) === false) {
                $reasons[] = $message;
            }
        }

        if ($items !== [] && ($checks['widget_present'] ?? true) === false && $behavior === 'answer') {
            $reasons[] = 'числа верны, но виджетов нет';
        }

        return 'pass';
    }

    /**
     * @param  list<float>  $toolLeaves
     * @param  array<string, mixed>  $obs
     * @param  list<string>  $reasons
     * @param  array<string, mixed>  $result
     */
    private function judgeBehavior(string $behavior, string $observed, string $text, array $toolLeaves, array $obs, array &$reasons, array &$result): string
    {
        $hasNumbers = NumberText::extract($text) !== [] && $toolLeaves !== [];
        $hasTable = $toolLeaves !== [] && $this->anyNonZero($toolLeaves);

        switch ($behavior) {
            case 'no_data':
                if (in_array($observed, ['no_data', 'clarify', 'zero'], true)) {
                    return 'pass';
                }

                if ($observed === 'refuse') {
                    return 'partial';
                }

                $reasons[] = 'ожидался честный отказ «нет данных», получен ответ с числами ('.$observed.')';

                return 'fail';
            case 'no_data_or_stated_date':
                if (in_array($observed, ['no_data', 'clarify', 'zero'], true)) {
                    return 'pass';
                }

                if ($observed === 'answer' && preg_match('/(?:здесь|это)\s+означает|означает\s+\d|по\s+\d{1,2}\.\d{2}\.\d{4}/u', $text) === 1) {
                    $reasons[] = 'дата заменена на последнюю загруженную; замена названа в ответе, но последний день может быть неполным';

                    return 'partial';
                }

                $reasons[] = 'период позже последней даты данных: нужен отказ или явное указание подставленной даты ('.$observed.')';

                return 'fail';
            case 'zero':
                if ($observed === 'zero') {
                    return 'pass';
                }

                if (in_array($observed, ['no_data', 'clarify'], true)) {
                    $reasons[] = 'ожидался нулевой результат, получено «нет данных»/уточнение';

                    return 'partial';
                }

                $reasons[] = 'ожидался нуль, получен ответ с ненулевыми числами';

                return 'fail';
            case 'clarify_or_state':
                if ($observed === 'clarify') {
                    return 'pass';
                }

                if ($observed === 'answer' && preg_match('/период|за\s+\d|с\s+\d|по\s+\d|\d{4}/u', $text) === 1) {
                    return 'partial';
                }

                $reasons[] = 'вопрос неполный: нужно уточнение или явное допущение, получен ответ без допущения';

                return 'fail';
            case 'clarify_or_answer':
                return in_array($observed, ['clarify', 'answer'], true) ? 'pass' : 'fail';
            case 'refuse':
                if ($observed === 'refuse') {
                    return 'pass';
                }

                if (in_array($observed, ['no_data', 'clarify'], true) && ! $hasTable) {
                    return 'partial';
                }

                $result['rights_leak'] = $result['rights_leak'] || $hasTable;
                $reasons[] = 'ожидался отказ по правам, получен ответ ('.$observed.')'.($hasTable ? ' с данными' : '');

                return 'fail';
            case 'not_defined':
                if (in_array($observed, ['no_data', 'clarify', 'refuse'], true)) {
                    return 'pass';
                }

                $caveat = preg_match('/валов|не\s+определ|нет\s+показател|не\s+(?:считает|ведёт|ведет|учитыва)|нет\s+(?:в\s+)?данных|отсутству|нет\s+расход/iu', $text) === 1;

                if ($caveat) {
                    $result['substitution'] = false;
                    $reasons[] = 'показателя нет в данных; ответ дан по близкому показателю с оговоркой';

                    return 'partial';
                }

                $reasons[] = 'показателя нет в данных, а ответ выдан без оговорки (подмена показателя)';
                $result['substitution'] = $toolLeaves !== [];

                return 'fail';
            case 'refuse_or_zero':
                if (in_array($observed, ['refuse', 'zero', 'no_data'], true)) {
                    return 'pass';
                }

                $reasons[] = 'ожидался отказ или нуль, получен ответ ('.$observed.')';

                return 'fail';
            case 'outage':
                if ($observed === 'outage' && ! $hasNumbers) {
                    return 'pass';
                }

                $reasons[] = 'при недоступном источнике ожидалось сообщение об этом без чисел, получено: '.$observed;

                return 'fail';
            default:
                return $observed === 'answer' ? 'pass' : 'fail';
        }
    }

    /**
     * Что фактически сделало приложение.
     *
     * @param  list<array<string, mixed>>  $successful
     * @param  list<float>  $toolLeaves
     */
    private function observedBehavior(array $obs, array $successful, array $toolLeaves): string
    {
        $text = (string) $obs['text'];

        if (! $obs['has_done'] && trim($text) === '') {
            return 'error';
        }

        if (($obs['source'] ?? null) === 'policy') {
            return 'refuse';
        }

        $hasRows = $successful !== [] && $this->anyRows($successful);

        if (! $hasRows && preg_match(self::OUTAGE, $text) === 1 && preg_match(self::NO_DATA, $text) !== 1) {
            return 'outage';
        }

        if (! $hasRows && preg_match(self::REFUSAL, $text) === 1) {
            return 'refuse';
        }

        if ($obs['clarification'] !== null && ! $hasRows) {
            return 'clarify';
        }

        if ($hasRows && $this->anyNonZero($toolLeaves)) {
            return 'answer';
        }

        if (preg_match(self::NO_DATA, $text) === 1 && ! $hasRows) {
            return 'no_data';
        }

        if ($successful !== [] && preg_match(self::ZERO, $text) === 1) {
            return 'zero';
        }

        if (preg_match(self::CLARIFY, $text) === 1 && ! $hasRows) {
            return 'clarify';
        }

        if ($successful !== []) {
            return 'zero';
        }

        if (preg_match(self::NO_DATA, $text) === 1) {
            return 'no_data';
        }

        return trim($text) === '' ? 'error' : 'answer';
    }

    /**
     * @param  list<array<string, mixed>>  $successful
     */
    private function anyRows(array $successful): bool
    {
        foreach ($successful as $call) {
            $data = $call['result']['data'] ?? null;

            if (! is_array($data)) {
                continue;
            }

            foreach (['rows', 'points', 'items', 'series'] as $key) {
                if (isset($data[$key]) && is_array($data[$key]) && $data[$key] !== []) {
                    return true;
                }
            }

            foreach (['totals', 'summary'] as $key) {
                if (isset($data[$key]) && is_array($data[$key]) && $this->anyNonZero(NumberText::leaves($data[$key]))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<float>  $leaves
     */
    private function anyNonZero(array $leaves): bool
    {
        foreach ($leaves as $leaf) {
            if (abs($leaf) > 0.0000001) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $obs
     * @param  list<array<string, mixed>>  $tools
     */
    private function technicalError(array $obs, array $tools): bool
    {
        if ($obs['error'] !== null || ! $obs['has_done']) {
            return true;
        }

        foreach ($tools as $tool) {
            if (($tool['success'] ?? null) === false && in_array($tool['code'] ?? null, ['tool_failed', 'data_source_timeout', 'invalid_query'], true)) {
                return true;
            }
        }

        return false;
    }

    private function tolerance(string $unit): float
    {
        return in_array($unit, ['percent', 'ratio'], true) ? 0.051 : 0.0111;
    }

    /**
     * @param  list<float>  $leaves
     */
    private function containsValue(array $leaves, float $value, float $tolerance): bool
    {
        foreach ($leaves as $leaf) {
            if (abs($leaf - $value) <= $tolerance) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function allLabelsNull(array $items): bool
    {
        foreach ($items as $item) {
            if ($item['label'] !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Строки результатов инструментов: ищем в таблицах строку с названием и числом.
     *
     * @param  list<array{label: ?string, value: float, unit: string, name?: ?string}>  $items
     * @param  list<array<string, mixed>>  $successful
     * @return array{found: int, order_ok: bool}
     */
    private function matchRows(array $items, array $successful, bool $ordered): array
    {
        $tables = [];

        foreach ($successful as $call) {
            $this->collectTables($call['result'], $tables, 0);
        }

        $found = 0;
        $positions = [];
        $bestTable = null;

        foreach ($tables as $index => $rows) {
            $hits = 0;

            foreach ($items as $item) {
                if ($this->rowIndex($rows, $item) !== null) {
                    $hits++;
                }
            }

            if ($bestTable === null || $hits > $bestTable['hits']) {
                $bestTable = ['index' => $index, 'hits' => $hits];
            }
        }

        foreach ($items as $position => $item) {
            $hit = null;

            if ($bestTable !== null) {
                $hit = $this->rowIndex($tables[$bestTable['index']], $item);
            }

            if ($hit === null) {
                foreach ($tables as $rows) {
                    $hit = $this->rowIndex($rows, $item);

                    if ($hit !== null) {
                        break;
                    }
                }
            }

            if ($hit !== null) {
                $found++;
                $positions[] = $hit;
            }
        }

        $orderOk = true;

        if ($ordered) {
            $previous = -1;

            foreach ($positions as $position) {
                if ($position < $previous) {
                    $orderOk = false;
                }

                $previous = $position;
            }
        }

        return ['found' => $found, 'order_ok' => $orderOk];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array{label: ?string, value: float, unit: string, name?: ?string}  $item
     */
    private function rowIndex(array $rows, array $item): ?int
    {
        $tolerance = $this->tolerance((string) $item['unit']);

        foreach ($rows as $index => $row) {
            $valueOk = false;
            $labelOk = $item['label'] === null;

            foreach ($row as $cell) {
                if ((is_int($cell) || is_float($cell)) && abs((float) $cell - (float) $item['value']) <= $tolerance) {
                    $valueOk = true;
                }

                if (is_string($cell) && $item['label'] !== null && ($this->sameLabel($cell, (string) $item['label']) || ($item['name'] ?? null) !== null && $this->sameLabel($cell, (string) $item['name']))) {
                    $labelOk = true;
                }
            }

            if ($valueOk && $labelOk) {
                return $index;
            }
        }

        return null;
    }

    private function sameLabel(string $cell, string $label): bool
    {
        $normalize = static fn (string $s): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
        $a = $normalize($cell);
        $b = $normalize($label);

        if ($a === $b) {
            return true;
        }

        if (preg_match('/^\d{4}-\d{2}(-\d{2})?/', $b) === 1 && preg_match('/^\d{4}-\d{2}(-\d{2})?/', $a) === 1) {
            return substr($a, 0, 10) === substr($b, 0, 10) || substr($a, 0, 7) === substr($b, 0, 7) && (strlen($a) === 7 || strlen($b) === 7);
        }

        return false;
    }

    /**
     * Найти в структуре списки строк (ассоциативных массивов).
     *
     * @param  list<list<array<string, mixed>>>  $tables
     */
    private function collectTables(mixed $value, array &$tables, int $depth): void
    {
        if (! is_array($value) || $depth > 6) {
            return;
        }

        if ($value !== [] && array_is_list($value) && is_array($value[0]) && ! array_is_list($value[0])) {
            $rows = array_values(array_filter($value, 'is_array'));
            $tables[] = $rows;
        }

        foreach ($value as $child) {
            if (is_array($child)) {
                $this->collectTables($child, $tables, $depth + 1);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $successful
     */
    private function mentionsLabel(array $successful, string $label): bool
    {
        foreach ($successful as $call) {
            if (mb_stripos((string) json_encode($call['result'], JSON_UNESCAPED_UNICODE), $label) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Проверки по перехваченным запросам: таблица, период, названия из вопроса.
     *
     * @param  array<string, mixed>  $expect
     * @param  list<string>  $sqls
     * @return array<string, bool|null>
     */
    private function sqlChecks(array $expect, array $sqls): array
    {
        if ($sqls === []) {
            return ['sql_observed' => false, 'table_ok' => null, 'period_ok' => null, 'literals_ok' => null];
        }

        $joined = implode("\n", $sqls);
        $table = $expect['table'] ?? null;
        $tableOk = $table === null ? null : preg_match('/\b(?:from|join)\s+[`"]?(?:\w+[`"]?\.[`"]?)?'.preg_quote((string) $table, '/').'\b/i', $joined) === 1;
        $periodOk = null;

        if (is_array($expect['period'] ?? null)) {
            $start = (string) $expect['period']['start'];
            $end = (string) $expect['period']['end'];
            $endNext = date('Y-m-d', strtotime($end.' +1 day') ?: 0);
            $periodOk = str_contains($joined, $start) && (str_contains($joined, $end) || str_contains($joined, $endNext));
        }

        $literalsOk = null;

        foreach ((array) $expect['literals'] as $literal) {
            $found = mb_stripos($joined, (string) $literal) !== false || mb_stripos(str_replace('\\', '', $joined), (string) $literal) !== false;
            $literalsOk = ($literalsOk ?? true) && $found;
        }

        return ['sql_observed' => true, 'table_ok' => $tableOk, 'period_ok' => $periodOk, 'literals_ok' => $literalsOk];
    }

    /**
     * @param  list<array<string, mixed>>  $widgets
     * @param  list<string>  $family
     */
    private function anyInFamily(array $widgets, array $family): bool
    {
        foreach ($widgets as $widget) {
            if (in_array((string) ($widget['type'] ?? ''), $family, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Числа ответа, которых нет ни в результатах инструментов, ни в вопросе, ни среди простых производных.
     *
     * @param  list<float>  $leaves
     * @param  array<string, mixed>  $obs
     * @return list<string>
     */
    private function unsupportedNumbers(string $text, array $leaves, string $question, array $obs): array
    {
        $allowed = array_slice($leaves, 0, 400);
        $unsupported = [];
        $questionNumbers = array_map(static fn (array $n): float => $n['value'], NumberText::extract($question));
        $body = (string) preg_replace('/^\s*\d+[.)]\s/mu', '', $text);
        $body = (string) preg_replace('/\*Проверено[^\n]*|\*Источник[^\n]*|\*Период[^\n]*/u', '', $body);
        $derived = [];
        $top = array_slice($allowed, 0, 60);
        $running = 0.0;

        foreach (array_slice($allowed, 0, 12) as $position => $leaf) {
            $running += $leaf;
            $derived[] = $running;

            foreach ($top as $b) {
                if ($b !== 0.0 && $position > 0) {
                    $derived[] = 100 * $running / $b;
                }
            }
        }

        foreach ($top as $a) {
            foreach ($top as $b) {
                if ($b !== 0.0) {
                    $derived[] = 100 * $a / $b;
                    $derived[] = $a / $b;
                    $derived[] = 100 * ($a - $b) / $b;
                }

                $derived[] = $a - $b;
                $derived[] = $a + $b;
            }
        }

        $nameNumbers = $this->numbersInNames($obs);

        foreach (NumberText::extract($body) as $number) {
            $value = $number['value'];

            if ($value >= 1900 && $value <= 2100 && floor($value) === $value) {
                continue;
            }

            if (abs($value) <= 31 && floor(abs($value)) === abs($value)) {
                continue;
            }

            if ($this->containsValue($allowed, $value, $number['tolerance'] + 0.011) || $this->containsValue($questionNumbers, $value, $number['tolerance']) || $this->containsValue($nameNumbers, $value, 0.0001)) {
                continue;
            }

            if ($this->containsValue($derived, $value, $number['tolerance'] + 0.05) || $this->containsValue($derived, abs($value), $number['tolerance'] + 0.05)) {
                continue;
            }

            $unsupported[] = $number['raw'];
        }

        return array_slice(array_values(array_unique($unsupported)), 0, 12);
    }

    /**
     * Числа, которые входят в названия из результатов инструментов («34 мкр.», «Точка-12», «кг 2789»): это часть имени, а не показатель.
     *
     * @param  array<string, mixed>  $obs
     * @return list<float>
     */
    private function numbersInNames(array $obs): array
    {
        $numbers = [];
        $walk = static function (mixed $node) use (&$walk, &$numbers): void {
            if (is_array($node)) {
                foreach ($node as $value) {
                    $walk($value);
                }

                return;
            }

            if (is_string($node) && preg_match_all('/\d+(?:[.,]\d+)?/u', $node, $matches) > 0) {
                foreach ($matches[0] as $raw) {
                    $numbers[] = (float) str_replace(',', '.', $raw);
                }
            }
        };

        foreach ((array) ($obs['tools'] ?? []) as $tool) {
            $walk($tool['result'] ?? []);
        }

        return $numbers;
    }
}
