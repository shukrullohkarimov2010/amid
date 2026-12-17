<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Services\Analytics\Metrics;
use App\Support\Currency;
use App\Support\NumberFormat;

/**
 * План действий по росту продаж, собранный приложением из посчитанного.
 *
 * Вопрос «что порекомендуешь, чтобы выросли продажи» разбирается тремя
 * шагами: отставание слабых точек, замороженные в неликвиде деньги и вклад
 * позиций. Данные приходят все три, а в ответе оказывается один: модель на
 * девять миллиардов параметров берёт ближайший к моменту ответа результат,
 * и указание «назови три резерва» этого не меняет — проверено на живом
 * прогоне дважды.
 *
 * Поэтому план собирается здесь, кодом, и устроен как план, а не как
 * перечень наблюдений: направления идут от самого адресного к структурному,
 * у каждого назван размер, объём работы в позициях, конкретные объекты
 * и первый шаг. Владелец должен видеть, с чего начинать, а не «вот три цифры».
 *
 * Итоговой суммы по направлениям нет намеренно. Замороженный запас,
 * недобранная выручка и выручка под угрозой — деньги разной природы, и их
 * сложение дало бы внушительное число, не означающее ничего.
 *
 * Каждое число берётся из результата инструмента как есть. Единственное
 * исключение — разрыв между лучшей и худшей точкой: он считается по двум
 * значениям одной таблицы, а не по памяти модели.
 */
final class GrowthReserveSummary
{
    /** Меньше двух направлений — это не план, а повтор строки ответа. */
    private const MIN_PARTS = 2;

    /** Сколько объектов называется в направлении: дальше это уже перечень. */
    private const MAX_EXAMPLES = 3;

    /**
     * @param  array<int, ToolCall>  $toolCalls
     */
    public function build(array $toolCalls): ?string
    {
        $directions = array_values(array_filter([
            $this->underperformance($toolCalls),
            $this->storeGap($toolCalls),
            $this->deadStock($toolCalls),
            $this->assortment($toolCalls),
        ]));

        if (count($directions) < self::MIN_PARTS) {
            return null;
        }

        // Порядок задан адресностью, а не суммой.
        //
        // Сортировать эти направления деньгами нельзя: замороженный запас,
        // недобранная выручка и выручка под угрозой — величины разной
        // природы. По одной шкале самым важным оказывалась бы структурная
        // задача про полку, а конкретные пары товар — магазин уходили вниз,
        // хотя действовать начинают именно с них.

        $lines = [];

        foreach ($directions as $index => $direction) {
            $lines[] = sprintf(
                "%d. **%s** — %s\n   %s\n   Первый шаг: %s",
                $index + 1,
                $direction['title'],
                $direction['scale'],
                $direction['detail'],
                $direction['step'],
            );
        }

        return "\n\n*План действий, посчитанный по данным:*\n".implode("\n", $lines);
    }

    /**
     * Недобор по конкретным парам товар — магазин.
     *
     * Самое адресное направление плана: не «группа C» и не «магазин
     * отстаёт», а «этот товар в этой точке недобирает столько, и вот
     * почему». Разрез по причинам показывает, сколько денег лечится
     * завозом, сколько ценой, а сколько действительно выводом позиции —
     * без такого разделения совет в двух третях случаев попадёт не туда.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{amount: float, title: string, scale: string, detail: string, step: string}|null
     */
    private function underperformance(array $toolCalls): ?array
    {
        foreach ($toolCalls as $call) {
            $data = $this->data($call, 'analyze_underperformance');
            $totals = $data['totals'] ?? null;
            $rows = $data['rows'] ?? null;

            if (! is_array($totals) || ! is_array($rows) || $rows === []) {
                continue;
            }

            $shortfall = (float) ($totals['shortfall_total'] ?? 0);

            if ($shortfall <= 0.0) {
                continue;
            }

            return [
                'amount' => $shortfall,
                'title' => 'Недобор по товарам в точках',
                'scale' => sprintf(
                    '%s в %s парах товар — магазин',
                    $this->money($shortfall),
                    $this->number((float) ($totals['positions'] ?? count($rows))),
                ),
                'detail' => $this->underperformanceDetail($rows, $data['by_cause'] ?? null),
                'step' => $this->largestCauseAction($data['by_cause'] ?? null),
            ];
        }

        return null;
    }

    /**
     * Крупнейшие недоборы поимённо и разрез по причинам.
     *
     * @param  array<int, mixed>  $rows
     */
    private function underperformanceDetail(array $rows, mixed $byCause): string
    {
        $named = [];

        foreach ($rows as $row) {
            if (count($named) >= self::MAX_EXAMPLES || ! is_array($row)) {
                break;
            }

            // Внешних кавычек нет: названия товаров уже содержат «ёлочки»,
            // и вложенные пары читаются как ошибка вёрстки.
            $named[] = sprintf(
                '%s · %s — недобор %s, причина: %s',
                $row['product_name'] ?? '—',
                $row['warehouse'] ?? '—',
                $this->money((float) ($row['shortfall'] ?? 0)),
                $row['cause'] ?? 'не определена',
            );
        }

        $detail = implode('. ', $named).'.';

        if (! is_array($byCause) || $byCause === []) {
            return $detail;
        }

        // Разрез по действиям — то, ради чего разделялись причины: «сколько
        // денег лечится завозом» отвечает на вопрос «с чего начать».
        $split = [];

        foreach ($byCause as $cause) {
            if (! is_array($cause)) {
                continue;
            }

            $split[] = sprintf(
                '%s — %s (%s поз.)',
                $cause['cause'] ?? '—',
                $this->money((float) ($cause['shortfall'] ?? 0)),
                $this->number((float) ($cause['positions'] ?? 0)),
            );
        }

        return $detail.' По причинам: '.implode('; ', $split).'.';
    }

    /** Действие для причины, на которую приходится больше всего денег. */
    private function largestCauseAction(mixed $byCause): string
    {
        if (! is_array($byCause) || $byCause === [] || ! is_array($byCause[0] ?? null)) {
            return 'разобрать названные пары товар — магазин по причинам недобора.';
        }

        return sprintf(
            'начать с причины «%s» — %s недобора в %s позициях: %s.',
            $byCause[0]['cause'] ?? 'не определена',
            $this->money((float) ($byCause[0]['shortfall'] ?? 0)),
            $this->number((float) ($byCause[0]['positions'] ?? 0)),
            $byCause[0]['action'] ?? 'разобрать причины',
        );
    }

    /**
     * Отставание слабейшей точки от лучшей.
     *
     * Именно здесь лежит потерянная выручка: лидеру расти некуда, а разрыв
     * показывает, сколько недобирают остальные при том же формате.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{amount: float, title: string, scale: string, detail: string, step: string}|null
     */
    private function storeGap(array $toolCalls): ?array
    {
        foreach ($toolCalls as $call) {
            $rows = $this->rows($call, 'run_pivot_query');

            if ($rows === null) {
                continue;
            }

            $byStore = [];

            foreach ($rows as $row) {
                $name = $row['warehouse'] ?? null;
                $revenue = $row['revenue'] ?? null;

                if (is_string($name) && is_numeric($revenue)) {
                    $byStore[$name] = (float) $revenue;
                }
            }

            if (count($byStore) < 3) {
                continue;
            }

            $best = (string) array_search(max($byStore), $byStore, true);
            $worst = (string) array_search(min($byStore), $byStore, true);
            $gap = $byStore[$best] - $byStore[$worst];

            return [
                'amount' => $gap,
                'title' => 'Отставание слабой точки',
                'scale' => $this->money($gap).' разрыва за период',
                'detail' => sprintf(
                    '«%s» — %s, «%s» — %s.%s',
                    $best,
                    $this->money($byStore[$best]),
                    $worst,
                    $this->money($byStore[$worst]),
                    $this->stockPressure($toolCalls, $worst),
                ),
                // Названия магазинов не склоняются: подставить их в падеж
                // из кода нельзя, а «в «Гипермаркет Краснодар»» читается
                // как ошибка. Оборот выбран так, чтобы падеж был не нужен.
                'step' => sprintf(
                    'сравнить ассортимент и наличие ходовых позиций: «%s» против «%s».',
                    $worst,
                    $best,
                ),
            ];
        }

        return null;
    }

    /**
     * Насколько запас слабой точки соответствует её продажам.
     *
     * Цифра приходит из аналитики запасов и относится к тому же магазину,
     * поэтому ставится рядом: «отстаёт по выручке, а запаса на 237 дней» —
     * это уже не наблюдение, а понятная задача.
     *
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function stockPressure(array $toolCalls, string $store): string
    {
        foreach ($toolCalls as $call) {
            $stores = $this->data($call, 'inventory_analytics')['by_warehouse'] ?? null;

            if (! is_array($stores)) {
                continue;
            }

            foreach ($stores as $row) {
                if (! is_array($row) || ($row['warehouse'] ?? null) !== $store) {
                    continue;
                }

                if (! is_numeric($row['days_of_stock'] ?? null)) {
                    continue;
                }

                return sprintf(
                    ' Запаса там на %d дней — деньги стоят вместе с товаром.',
                    (int) $row['days_of_stock'],
                );
            }
        }

        return '';
    }

    /**
     * Деньги, замороженные в непродающемся запасе.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{amount: float, title: string, scale: string, detail: string, step: string}|null
     */
    private function deadStock(array $toolCalls): ?array
    {
        foreach ($toolCalls as $call) {
            $data = $this->data($call, 'inventory_analytics');
            $totals = $data['totals'] ?? null;

            if (! is_array($totals) || ! is_numeric($totals['dead_stock_value'] ?? null)) {
                continue;
            }

            $value = (float) $totals['dead_stock_value'];

            return [
                'amount' => $value,
                'title' => 'Замороженный запас',
                'scale' => sprintf(
                    '%s в %s позициях — %s%% всего запаса',
                    $this->money($value),
                    $this->number((float) ($totals['dead_stock_positions'] ?? 0)),
                    $this->number((float) ($totals['dead_stock_share_percent'] ?? 0)),
                ),
                'detail' => $this->deadStockExamples($data['items'] ?? null),
                'step' => 'распродать или вывести названные позиции — они не продавались ни разу за период.',
            ];
        }

        return null;
    }

    /**
     * Названия самых дорогих непродающихся позиций.
     *
     * Без них направление остаётся суммой, с которой нечего делать:
     * «восемь миллионов в неликвиде» — наблюдение, «Бренди „Рислинг Хаус"
     * на 328 тысяч» — задача.
     */
    private function deadStockExamples(mixed $items): string
    {
        if (! is_array($items)) {
            return 'Перечень позиций — в выдаче инструмента.';
        }

        $named = [];

        foreach ($items as $item) {
            if (count($named) >= self::MAX_EXAMPLES) {
                break;
            }

            if (! is_array($item) || ($item['is_dead_stock'] ?? false) !== true) {
                continue;
            }

            $name = $item['product_name'] ?? null;

            if (! is_string($name) || ! is_numeric($item['stock_value'] ?? null)) {
                continue;
            }

            $named[] = sprintf('%s — %s', $name, $this->money((float) $item['stock_value']));
        }

        return $named === []
            ? 'Перечень позиций — в выдаче инструмента.'
            : 'Крупнейшие: '.implode('; ', $named).'.';
    }

    /**
     * Что держит выручку и что занимает полку впустую.
     *
     * Группы складываются по первой букве: ABC отвечает за вклад, вторая
     * буква — про ритм спроса, и смешивать их в плане незачем.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array{amount: float, title: string, scale: string, detail: string, step: string}|null
     */
    private function assortment(array $toolCalls): ?array
    {
        foreach ($toolCalls as $call) {
            $data = $this->data($call, 'abc_xyz_analysis');
            $summary = $data['group_summary'] ?? null;

            if (! is_array($summary) || $summary === []) {
                continue;
            }

            $counts = ['A' => 0, 'C' => 0];
            $shares = ['A' => 0.0, 'C' => 0.0];
            $values = ['A' => 0.0, 'C' => 0.0];

            foreach ($summary as $group => $row) {
                $letter = mb_substr((string) $group, 0, 1);

                if (! isset($counts[$letter]) || ! is_array($row)) {
                    continue;
                }

                $counts[$letter] += (int) ($row['count'] ?? 0);
                $shares[$letter] += (float) ($row['share_percent'] ?? 0);
                $values[$letter] += (float) ($row['value'] ?? 0);
            }

            if ($counts['A'] === 0 && $counts['C'] === 0) {
                continue;
            }

            return [
                'amount' => $values['C'],
                'title' => 'Полка под слабым ассортиментом',
                'scale' => sprintf(
                    '%s позиций дают %s%% выручки (%s)',
                    $this->number((float) $counts['C']),
                    $this->number($shares['C']),
                    $this->money($values['C']),
                ),
                'detail' => sprintf(
                    'Для сравнения: %s позиций держат %s%% выручки — их нельзя выпускать из наличия.',
                    $this->number((float) $counts['A']),
                    $this->number($shares['A']),
                ),
                'step' => 'отдать место слабых позиций группе A.',
            ];
        }

        return null;
    }

    /**
     * Строки результата нужного инструмента.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<int, array<string, mixed>>|null
     */
    private function rows(ToolCall $call, string $tool): ?array
    {
        $rows = $this->data($call, $tool)['rows'] ?? null;

        return is_array($rows) && $rows !== [] ? $rows : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function data(ToolCall $call, string $tool): array
    {
        if ($call->name !== $tool || ! is_array($call->result)) {
            return [];
        }

        if (($call->result['success'] ?? false) !== true) {
            return [];
        }

        $data = $call->result['data'] ?? [];

        return is_array($data) ? $data : [];
    }

    private function money(float $value): string
    {
        // Без валюты — число без единицы: знак, которого база не называла, не пишется.
        return trim($this->number(Metrics::round($value, 2)).' '.(Currency::connectedSymbol(NumberFormat::language()) ?? ''));
    }

    /** Разряды и запятая — тот же вид, что и в остальном ответе. */
    private function number(float $value): string
    {
        $decimals = $value == floor($value) ? 0 : 2;

        return NumberFormat::number($value, $decimals, null, "\u{00A0}");
    }
}
