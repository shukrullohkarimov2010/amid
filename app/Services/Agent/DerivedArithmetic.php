<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Analytics\AnalyticsSchema;

/**
 * Разность и отношение показателей считает инструмент, а не модель.
 *
 * «На сколько рублей выручка больше маржи за прошлый месяц» — вопрос,
 * на который у агента есть оба числа и нет ответа. Модель вычитает их
 * в уме, рубеж происхождения справедливо отвергает результат (числа
 * 82 257 007,32 нет ни в одной строке), и пользователь получает
 * «У меня нет данных» при полных данных. Отказ вместо ответа — и виноват
 * не рубеж: обходить его нельзя.
 *
 * Инструмент calculate существует ровно для этого случая, но звать его
 * должна не модель: указание в focus было испробовано и не сработало —
 * qwen3.5:9b продолжала считать сама. Поэтому вызов собирает приложение:
 * что именно спрошено, решают правила, а числа берутся из результата
 * предыдущего инструмента, не из текста.
 *
 * Класс ничего не вычисляет. Он только готовит аргументы: считает
 * SafeCalculator, а происхождение чисел по-прежнему сверяет
 * NumericProvenanceChecker — обойти проверку через этот путь невозможно.
 */
final class DerivedArithmetic
{
    /**
     * Сколько букв названия показателя должно совпасть с вопросом.
     *
     * Четыре — это «выру|чка» против «выручку» и «марж|а» против «маржи»:
     * расходятся окончания, а не корень. Меньше брать нельзя: «ко» совпало бы
     * с половиной вопроса.
     */
    private const MIN_LABEL_PREFIX = 4;

    /**
     * Обороты, которыми спрашивают разность и отношение.
     *
     * Список здесь неизбежен — вопрос о разности не отличается от вопроса
     * о величине ничем, кроме слов, — но он короткий и закрытый: расширять
     * его нужно, только встретив новую формулировку в живом прогоне.
     *
     * «Во сколько раз» отделено от «на сколько» намеренно: это разные
     * действия, и перепутать их значит ответить неверным числом.
     */
    private const DIFFERENCE_PHRASES = [
        'на сколько', 'насколько', 'разниц', 'разность', 'вычти', 'отними',
    ];

    private const RATIO_PHRASES = [
        'во сколько раз', 'отношение', 'соотношение',
    ];

    /**
     * Аргументы вызова calculate — либо null, если арифметики не спрошено.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{expression: string, values: array<string, float>, purpose: string}|null
     */
    public function forQuestion(string $question, array $toolCalls): ?array
    {
        $q = mb_strtolower($question);

        // «Сколько будет 15 процентов от выручки»: доля названного показателя. Прежде вопрос отвечался
        // самой выручкой, и вторая половина — «15 процентов» — молча терялась.
        $percentOf = $this->percentOf($q, $toolCalls);

        if ($percentOf !== null) {
            return $percentOf;
        }

        // «Во сколько выручка по бухгалтерии отличается от выручки по чекам», «сколько это от закупок»: два итога из двух таблиц.
        $betweenSources = $this->betweenTwoSources($q, $toolCalls);

        if ($betweenSources !== null) {
            return $betweenSources;
        }

        // «Октябрь против ноября, на сколько процентов он изменился»: один показатель за два окна — два результата, разница между ними.
        $betweenWindows = $this->betweenTwoWindows($q, $toolCalls);

        if ($betweenWindows !== null) {
            return $betweenWindows;
        }

        $operator = match (true) {
            $this->mentions($q, self::RATIO_PHRASES) => '/',
            $this->mentions($q, self::DIFFERENCE_PHRASES) => '-',
            default => null,
        };

        if ($operator === null) {
            return null;
        }

        $totals = $this->lastTotals($toolCalls);

        if ($totals === null) {
            return null;
        }

        $named = $this->measuresNamedIn($q, $totals['measures']);

        // Ровно два показателя: одного мало для разности, а три означают,
        // что вопрос понят неверно, и гадать, какие два из них сравнивать,
        // нельзя — ответ был бы уверенным и не о том.
        if (count($named) !== 2) {
            // Не два показателя — возможно, две строки разреза: «во сколько раз алкоголь больше табака».
            return $this->betweenTwoRows($q, $toolCalls, $operator);
        }

        [$first, $second] = $named;

        $left = $totals['values'][$first['key']] ?? null;
        $right = $totals['values'][$second['key']] ?? null;

        if (! is_numeric($left) || ! is_numeric($right)) {
            return null;
        }

        // Делить на ноль SafeCalculator откажется, и это правильно, но
        // доводить до отказа незачем: вопрос «во сколько раз» при нулевом
        // знаменателе смысла не имеет вовсе.
        if ($operator === '/' && (float) $right === 0.0) {
            return null;
        }

        return [
            'expression' => 'a '.$operator.' b',
            'values' => ['a' => (float) $left, 'b' => (float) $right],
            'purpose' => sprintf(
                $operator === '-'
                    ? 'разница между показателями «%s» и «%s»'
                    : 'отношение показателя «%s» к показателю «%s»',
                $first['label'],
                $second['label'],
            ),
        ];
    }

    /**
     * Разность, отношение или доля двух итогов, взятых из разных таблиц: учёта бухгалтера и чеков, оплат и закупок.
     *
     * Каждый итог — результат своего запроса без разрезов, поэтому оба лежат в данных, а считает их инструмент. Разность
     * и отношение берутся от большего к меньшему — знак при двух разных учётах только запутал бы, а какой из них больше,
     * названо в подписи. Доля — первый итог от второго: порядок задан порядком планов, оплаты идут раньше закупок.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{expression: string, values: array<string, float>, purpose: string}|null
     */
    private function betweenTwoSources(string $q, array $toolCalls): ?array
    {
        $operator = match (true) {
            preg_match('/сколько\s+(?:это|составля\p{L}*)\s+(?:в\s+процентах\s+)?от\s|какую\s+долю|какая\s+доля|какой\s+процент|в\s+процентах\s+от\s|процент\p{L}*\s+от\s|соотнос\p{L}*\s+(?:с|к)\s|соотношени\p{L}*/u', $q) === 1 => '%',
            $this->mentions($q, self::RATIO_PHRASES) || preg_match('/во\s+сколько\s+(?:\p{L}+\s+){0,2}отлича/u', $q) === 1 => '/',
            $this->mentions($q, self::DIFFERENCE_PHRASES) || str_contains($q, 'отлича') => '-',
            default => null,
        };

        if ($operator === null) {
            return null;
        }

        $sources = [];

        foreach ($toolCalls as $call) {
            $data = $call->name === 'run_pivot_query' && is_array($call->result) ? ($call->result['data'] ?? null) : null;

            if (! is_array($data) || ($data['dimensions'] ?? []) !== [] || ! is_array($data['totals'] ?? null) || ! is_array($data['measures'] ?? null)) {
                continue;
            }

            $key = array_key_first($data['measures']);
            $description = $key === null ? null : $data['measures'][$key];
            $value = $key === null ? null : ($data['totals'][$key] ?? null);

            if (! is_array($description) || ! is_numeric($value)) {
                continue;
            }

            $table = (string) ($call->arguments['table'] ?? AnalyticsSchema::TABLE_SALES);
            $schema = new AnalyticsSchema;

            $sources[] = [
                'table' => $table,
                'label' => sprintf('%s, %s', $description['label'] ?? $key, $schema->hasTable($table) ? mb_strtolower((string) ($schema->table($table)['label'] ?? $table)) : $table),
                'unit' => (string) ($description['unit'] ?? ''),
                'value' => (float) $value,
            ];
        }

        if (count($sources) < 2) {
            return null;
        }

        [$first, $second] = array_slice($sources, -2);

        if ($first['table'] === $second['table'] || $first['unit'] !== $second['unit']) {
            return null;
        }

        if ($operator === '%') {
            return $second['value'] === 0.0 ? null : [
                'expression' => 'a / b * 100',
                'values' => ['a' => $first['value'], 'b' => $second['value']],
                'purpose' => sprintf('доля «%s» от «%s», в процентах', $first['label'], $second['label']),
            ];
        }

        [$larger, $smaller] = $first['value'] >= $second['value'] ? [$first, $second] : [$second, $first];

        if ($operator === '/' && $smaller['value'] === 0.0) {
            return null;
        }

        return [
            'expression' => 'a '.$operator.' b',
            'values' => ['a' => $larger['value'], 'b' => $smaller['value']],
            'purpose' => sprintf(
                $operator === '-' ? 'разница между «%s» (больше) и «%s» (меньше)' : 'во сколько раз «%s» (больше) превышает «%s» (меньше)',
                $larger['label'],
                $smaller['label'],
            ),
        ];
    }

    /**
     * Изменение одного показателя между двумя окнами, посчитанными двумя запросами подряд.
     *
     * Окна берутся из результатов, а не из текста: порядок во времени определяют их границы, и изменение всегда читается от
     * раннего окна к позднему («с октября на ноябрь»), как бы ни был построен вопрос. Проценты — от раннего окна; без слова о
     * процентах — разность в единицах показателя. Нужны два итога без разрезов, один показатель, два разных окна.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{expression: string, values: array<string, float>, purpose: string}|null
     */
    private function betweenTwoWindows(string $q, array $toolCalls): ?array
    {
        if (! $this->mentions($q, self::DIFFERENCE_PHRASES) && ! str_contains($q, 'измен') && ! str_contains($q, 'вырос') && ! str_contains($q, 'упал') && ! str_contains($q, 'снизил')) {
            return null;
        }

        $windows = [];

        foreach (array_reverse($toolCalls) as $call) {
            $data = $call->name === 'run_pivot_query' && is_array($call->result) ? ($call->result['data'] ?? null) : null;

            if (! is_array($data)) {
                continue;
            }

            $key = is_array($data['measures'] ?? null) && count($data['measures']) === 1 ? array_key_first($data['measures']) : null;
            $value = $key === null ? null : ($data['totals'][$key] ?? null);
            $period = $data['period'] ?? null;

            if (($data['dimensions'] ?? []) !== [] || $key === null || ! is_numeric($value) || ! is_array($period) || ! is_string($period['start'] ?? null) || ! is_string($period['end'] ?? null)) {
                return null;
            }

            $description = $data['measures'][$key];
            $windows[] = [
                'table' => (string) ($data['table'] ?? ''),
                'key' => (string) $key,
                'label' => (string) (is_array($description) ? ($description['label'] ?? $key) : $key),
                'start' => $period['start'],
                'end' => $period['end'],
                'value' => (float) $value,
            ];

            if (count($windows) === 2) {
                break;
            }
        }

        if (count($windows) !== 2 || $windows[0]['key'] !== $windows[1]['key'] || $windows[0]['table'] !== $windows[1]['table']
            || ($windows[0]['start'] === $windows[1]['start'] && $windows[0]['end'] === $windows[1]['end'])) {
            return null;
        }

        usort($windows, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        [$earlier, $later] = $windows;
        $span = static fn (array $window): string => date('d.m.Y', (int) strtotime($window['start'])).'–'.date('d.m.Y', (int) strtotime($window['end']));

        if (str_contains($q, 'процент') || str_contains($q, '%')) {
            return $earlier['value'] === 0.0 ? null : [
                'expression' => '(b - a) / a * 100',
                'values' => ['a' => $earlier['value'], 'b' => $later['value']],
                'purpose' => sprintf('изменение показателя «%s» в процентах: с %s на %s', $earlier['label'], $span($earlier), $span($later)),
            ];
        }

        return [
            'expression' => 'b - a',
            'values' => ['a' => $earlier['value'], 'b' => $later['value']],
            'purpose' => sprintf('изменение показателя «%s»: с %s на %s', $earlier['label'], $span($earlier), $span($later)),
        ];
    }

    /**
     * Отношение или разность одного показателя у двух строк разреза, названных в вопросе, в порядке упоминания.
     *
     * «Во сколько раз выручка алкоголя больше выручки табака»: обе категории лежат в строках результата, а делить их
     * должен инструмент. Строка узнаётся по первому слову её названия (с отсечённым окончанием); если названных строк
     * не ровно две, гадать нельзя.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{expression: string, values: array<string, float>, purpose: string}|null
     */
    private function betweenTwoRows(string $q, array $toolCalls, string $operator): ?array
    {
        foreach (array_reverse($toolCalls) as $call) {
            $data = is_array($call->result) ? ($call->result['data'] ?? null) : null;

            if (! is_array($data) || ! is_array($data['rows'] ?? null) || count($data['dimensions'] ?? []) !== 1) {
                continue;
            }

            $dimension = (string) $data['dimensions'][0];
            $measureKey = array_key_first($data['measures'] ?? []);

            if ($measureKey === null) {
                return null;
            }

            $label = is_array($data['measures'][$measureKey] ?? null) ? ($data['measures'][$measureKey]['label'] ?? $measureKey) : $measureKey;
            $found = [];

            foreach ($data['rows'] as $row) {
                $name = (string) ($row[$dimension] ?? '');
                $word = '';

                foreach (preg_split('/[^\p{L}\d]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
                    if (mb_strlen($candidate) >= 4) {
                        $word = $candidate;

                        break;
                    }
                }

                if ($word === '' || ! is_numeric($row[$measureKey] ?? null)) {
                    continue;
                }

                $at = mb_strpos($q, mb_substr($word, 0, max(4, mb_strlen($word) - 2)));

                if ($at !== false) {
                    $found[$at] = ['name' => $name, 'value' => (float) $row[$measureKey]];
                }
            }

            if (count($found) !== 2) {
                return null;
            }

            ksort($found);
            [$first, $second] = array_values($found);

            if ($operator === '/' && $second['value'] === 0.0) {
                return null;
            }

            return [
                'expression' => 'a '.$operator.' b',
                'values' => ['a' => $first['value'], 'b' => $second['value']],
                'purpose' => sprintf(
                    $operator === '-' ? 'разница показателя «%s» между «%s» и «%s»' : 'отношение показателя «%s»: «%s» к «%s»',
                    $label,
                    $first['name'],
                    $second['name'],
                ),
            ];
        }

        return null;
    }

    /**
     * «N процентов от показателя»: аргументы calculate либо null.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{expression: string, values: array<string, float>, purpose: string}|null
     */
    private function percentOf(string $q, array $toolCalls): ?array
    {
        if (preg_match('/(?<![\d.,])(\d{1,3}(?:[.,]\d+)?)\s*(?:%|процент\p{L}*)\s+от\s/u', $q, $m) !== 1) {
            return null;
        }

        $totals = $this->lastTotals($toolCalls);

        if ($totals === null) {
            return null;
        }

        $named = $this->measuresNamedIn($q, $totals['measures']);

        if (count($named) !== 1) {
            return null;
        }

        $base = $totals['values'][$named[0]['key']] ?? null;

        if (! is_numeric($base)) {
            return null;
        }

        return [
            'expression' => 'a * b / 100',
            'values' => ['a' => (float) $base, 'b' => (float) str_replace(',', '.', $m[1])],
            'purpose' => sprintf('%s процентов от показателя «%s»', $m[1], $named[0]['label']),
        ];
    }

    /**
     * Показатели, названные в вопросе, в том порядке, в каком они там стоят.
     *
     * Порядок существенен: «на сколько выручка больше маржи» и «на сколько
     * маржа меньше выручки» дают числа разного знака, и переставить их
     * значит ответить неверно.
     *
     * Названия берутся из результата инструмента, а не из своего словаря:
     * инструмент сам сообщает, какие показатели посчитал и как они
     * называются по-русски. Свой словарь разошёлся бы со схемой при первой
     * же правке.
     *
     * @param  array<string, string>  $measures  ключ => подпись
     * @return list<array{key: string, label: string}>
     */
    private function measuresNamedIn(string $q, array $measures): array
    {
        $found = [];

        foreach ($measures as $key => $label) {
            $position = $this->positionOf($q, mb_strtolower($label));

            if ($position !== null) {
                $found[] = ['key' => $key, 'label' => $label, 'at' => $position];
            }
        }

        usort($found, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_map(
            static fn (array $one): array => ['key' => $one['key'], 'label' => $one['label']],
            $found,
        );
    }

    /**
     * Где в вопросе упомянут показатель с такой подписью.
     *
     * Сравнение идёт по началу слова и укорачивается до совпадения:
     * подпись «Выручка» встречается в вопросе как «выручку», «выручки».
     * Правилом, а не списком форм: список пришлось бы дописывать под
     * каждый падеж каждого показателя.
     */
    private function positionOf(string $q, string $label): ?int
    {
        for ($length = mb_strlen($label); $length >= self::MIN_LABEL_PREFIX; $length--) {
            $prefix = mb_substr($label, 0, $length);
            $at = mb_strpos($q, $prefix);

            if ($at !== false) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Итоги последнего инструмента, который их посчитал.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{values: array<string, mixed>, measures: array<string, string>}|null
     */
    private function lastTotals(array $toolCalls): ?array
    {
        foreach (array_reverse($toolCalls) as $call) {
            $data = is_array($call->result) ? ($call->result['data'] ?? null) : null;

            if (! is_array($data) || ! is_array($data['totals'] ?? null)) {
                continue;
            }

            $measures = [];

            foreach ($data['measures'] ?? [] as $key => $description) {
                $label = is_array($description) ? ($description['label'] ?? null) : null;

                if (is_string($label) && $label !== '') {
                    $measures[$key] = $label;
                }
            }

            if ($measures === []) {
                continue;
            }

            return ['values' => $data['totals'], 'measures' => $measures];
        }

        return null;
    }

    /**
     * @param  list<string>  $phrases
     */
    private function mentions(string $q, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (str_contains($q, $phrase)) {
                return true;
            }
        }

        return false;
    }
}
