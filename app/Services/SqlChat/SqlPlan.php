<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Разбор ответа планировщика: что модель собирается посчитать и каким запросом.
 *
 * Запрос (включая дневные итоги для прогноза), уточнение или отказ.
 */
final readonly class SqlPlan
{
    public const REFUSAL_OUT_OF_SCOPE = 'out_of_scope';

    public const REFUSAL_NO_DATA = 'no_data';

    public const REFUSAL_FORECAST = 'forecast';

    /**
     * @param  string  $interpretation  одно предложение: что именно считается, за какой период и с какими отборами
     * @param  array{start: string, end: string, named: string|null}|null  $period  период, который охватывает запрос; null — запрос без периода («за всё время»)
     * @param  list<array{column: string, op: string, value: mixed}>  $filters  отборы, как их назвала модель
     * @param  list<string>  $assumptions  допущения, которые модель сделала сама
     * @param  list<array{name: string, source: string|null, kind: string|null, title: string|null}>  $resultColumns  что означает каждая колонка результата
     * @param  array{question: string, options: list<string>}|null  $clarification
     * @param  array{kind: string, reason: string}|null  $refusal
     * @param  list<string>  $followups  вопросы «что спросить дальше»
     */
    public function __construct(
        public string $interpretation,
        public ?string $sql,
        public ?array $period,
        public array $filters,
        public array $assumptions,
        public array $resultColumns,
        public ?array $clarification,
        public ?array $refusal,
        public array $followups = [],
        public ?SalesForecast $forecast = null,
    ) {}

    public function withPeriod(?array $period): self
    {
        return new self($this->interpretation, $this->sql, $period, $this->filters, $this->assumptions, $this->resultColumns, $this->clarification, $this->refusal, $this->followups, $this->forecast);
    }

    public function hasQuery(): bool
    {
        return $this->sql !== null && $this->clarification === null && $this->refusal === null;
    }

    /**
     * Для сохранения в сообщении и подсказки следующему ходу.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'interpretation' => $this->interpretation,
            'sql' => $this->sql,
            'period' => $this->period,
            'filters' => $this->filters,
            'assumptions' => $this->assumptions,
            'result_columns' => $this->resultColumns,
            'clarification' => $this->clarification,
            'refusal' => $this->refusal,
            'followups' => $this->followups,
            'forecast' => $this->forecast?->toArray(),
        ];
    }
}
