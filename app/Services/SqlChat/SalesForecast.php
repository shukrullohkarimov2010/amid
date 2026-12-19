<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Analytics\SqlEscaper;
use App\Services\SqlChat\Contracts\SqlResult;

/** Модель выбирает периоды и отборы. SQL дневных итогов и прогноз строит приложение. */
final readonly class SalesForecast
{
    private const METRICS = [
        'revenue' => ['sum(revenue)', 'Выручка', 'сомони'],
        'quantity' => ['sum(quantity)', 'Продано', null],
        'checks' => ['uniqExact(document_id)', 'Чеков', 'чеков'],
    ];

    private const DIMENSIONS = ['total' => [], 'product' => ['sku', 'product_name'], 'category' => ['category'], 'store' => ['store']];

    public function __construct(
        public string $start,
        public string $end,
        public string $metric,
        public string $group,
    ) {
        if (! isset(self::METRICS[$metric], self::DIMENSIONS[$group])) {
            throw new PlanFormatException('Для forecast укажи metric (revenue, quantity, checks) и group (total, product, category, store).');
        }
    }

    /** @return array{start:string,end:string,metric:string,group:string} */
    public function toArray(): array
    {
        return ['start' => $this->start, 'end' => $this->end, 'metric' => $this->metric, 'group' => $this->group];
    }

    public function title(): string
    {
        return self::METRICS[$this->metric][1];
    }

    /**
     * @param  array{start:string,end:string,named:?string}  $period
     * @param  list<array{column:string,op:string,value:mixed}>  $filters
     */
    public function sql(array $period, array $filters): string
    {
        $fields = ['date', ...self::DIMENSIONS[$this->group]];
        if ($this->metric === 'quantity') {
            $fields[] = 'unit';
        }
        $keys = implode(', ', $fields);
        $measure = self::METRICS[$this->metric][0];
        $conditions = ['date >= '.SqlEscaper::literal($period['start']), 'date < '.SqlEscaper::literal(SqlPeriod::shift($period['end'], 1))];

        foreach ($filters as $filter) {
            $column = $filter['column'];
            $value = $filter['value'];
            $op = strtolower($filter['op']);
            if (! in_array($column, ['sku', 'product_name', 'category', 'store', 'store_number', 'unit'], true)
                || (! is_string($value) && ! is_int($value)) || trim((string) $value) === '') {
                throw new PlanFormatException('Для прогноза нужен один текст или номер на каждый фильтр товара, категории, единицы или магазина. Даты только в period.');
            }
            $literal = SqlEscaper::literal((string) $value);
            if ($column === 'store_number') {
                if (! ctype_digit((string) $value) || $op === 'contains') {
                    throw new PlanFormatException('Для store_number нужен целый номер и знак сравнения.');
                }
                $literal = (string) (int) $value;
            }
            $conditions[] = match ($op) {
                '=', '!=' => "{$column} {$op} {$literal}",
                'contains' => "positionCaseInsensitiveUTF8({$column}, {$literal}) > 0",
                default => throw new PlanFormatException('Допустимые операции фильтров прогноза: =, !=, contains.'),
            };
        }

        return "SELECT {$keys}, {$measure} AS daily_value FROM sales WHERE ".implode(' AND ', $conditions)." GROUP BY {$keys} ORDER BY {$keys}";
    }

    /** @return array{name:string,title:string,kind:string,source:?string} */
    public function column(): array
    {
        return [
            'name' => 'daily_value', 'title' => $this->title(),
            'kind' => match ($this->metric) {
                'revenue' => 'money', 'quantity' => 'quantity', 'checks' => 'count',
            },
            'source' => $this->metric === 'checks' ? null : 'sales.'.$this->metric,
        ];
    }

    /**
     * @param  array{start:string,end:string,named:?string}  $period
     * @return list<array<string,mixed>>
     */
    public function evaluate(SqlResult $result, array $period, bool $complete): array
    {
        $groups = [];
        foreach ($result->rows as $row) {
            $label = [];
            foreach (self::DIMENSIONS[$this->group] as $field) {
                $label[] = (string) $row[$field];
            }
            $unit = self::METRICS[$this->metric][2] ?? $row['unit'] ?? '';
            $key = json_encode([$label, $unit], JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['name' => implode(' · ', $label), 'unit' => $unit, 'daily' => []];
            $groups[$key]['daily'][$row['date']] = (float) $row['daily_value'];
        }

        $series = [];
        foreach ($groups as $group) {
            $daily = $group['daily'];
            $estimate = WeekdayForecast::calculate($daily, $period['start'], $period['end'], $this->start, $this->end, $complete);
            if ($group['unit'] === '') {
                $estimate = ['value' => null, 'months' => [], 'reason' => 'Не указана единица товара.'] + $estimate;
            }
            $series[] = [
                'name' => $group['name'], 'unit' => $group['unit'], 'days' => count($daily),
                'actual' => $group['unit'] === '' ? null : round(array_sum($daily), 3),
            ] + $estimate;
        }

        return $series;
    }
}
