<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

/**
 * Разбор ответа планировщика: что модель собирается посчитать и каким запросом.
 *
 * Запрос, консультация по продажам, уточнение или отказ.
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
     * @param  array{question: string, options: list<string>, sql?: list<string>}|null  $clarification
     * @param  array{kind: string, reason: string}|null  $refusal
     * @param  list<string>  $followups  вопросы «что спросить дальше»
     * @param  bool  $periodAssumed  период в вопросе не назван, и модель взяла окно по умолчанию (последние 30 дней данных)
     * @param  string|null  $lead  допущение первой строкой ответа («Показываю все фасовки …»)
     * @param  array{base: string, current: string}|null  $comparison  сравнение двух окон или объектов: что база и что сравнивается
     * @param  list<array{what: string, column: string|null, period: array{start: string, end: string}|null}>  $parts  части вопроса и где на каждую ответ
     * @param  array{goal:string,scope:string,show?:list<'top'|'bottom'>,by?:'money'|'quantity',store?:'weakest'|'strongest'}|null  $consultation
     * @param  array{rows:list<array<string,string|int>>,filters:list<array{column:string,op:string,value:mixed}>,shops_only?:bool}|null  $selection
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
        public bool $periodAssumed = false,
        public ?string $lead = null,
        public ?array $comparison = null,
        public array $parts = [],
        public ?array $consultation = null,
        public ?array $selection = null,
    ) {}

    /**
     * Тексты модели не называют дни позже последнего дня данных.
     */
    public function clampedTo(?string $last): self
    {
        $clamp = static fn (string $text): string => SqlPeriod::clampDays($text, $last);

        return $this->copy([
            'interpretation' => $clamp($this->interpretation),
            'lead' => $this->lead === null ? null : $clamp($this->lead),
            'assumptions' => array_map($clamp, $this->assumptions),
            'comparison' => $this->comparison === null ? null : ['base' => $clamp($this->comparison['base']), 'current' => $clamp($this->comparison['current'])],
        ]);
    }

    public function withPeriod(?array $period): self
    {
        return $this->copy(['period' => $period]);
    }

    /**
     * @param  list<array{column:string,op:string,value:mixed}>  $filters
     */
    public function withFilters(array $filters): self
    {
        return $this->copy(['filters' => $filters]);
    }

    /**
     * Тот же план с другим запросом (например, без лишнего условия).
     */
    public function withSql(string $sql): self
    {
        return $this->copy(['sql' => $sql]);
    }

    /**
     * Уточнение снято: варианты дали почти одинаковые числа, ответ идёт по первому из них.
     */
    public function answeringFirstOption(string $sql, string $lead): self
    {
        return $this->copy([
            'sql' => $sql,
            'clarification' => null,
            'lead' => $lead,
            'period' => $this->period ?? SqlPeriod::derivedFrom($sql),
        ]);
    }

    /**
     * @param  list<array{name:string,title:string,source:string|null,kind:string|null}>  $columns
     */
    public function withResultColumns(array $columns): self
    {
        return $this->copy(['resultColumns' => $columns]);
    }

    public function withLead(?string $lead): self
    {
        return $this->copy(['lead' => $lead]);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function copy(array $changes): self
    {
        return new self(...[
            'interpretation' => $this->interpretation,
            'sql' => $this->sql,
            'period' => $this->period,
            'filters' => $this->filters,
            'assumptions' => $this->assumptions,
            'resultColumns' => $this->resultColumns,
            'clarification' => $this->clarification,
            'refusal' => $this->refusal,
            'followups' => $this->followups,
            'forecast' => $this->forecast,
            'periodAssumed' => $this->periodAssumed,
            'lead' => $this->lead,
            'comparison' => $this->comparison,
            'parts' => $this->parts,
            'consultation' => $this->consultation,
            'selection' => $this->selection,
            ...$changes,
        ]);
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
            'period_assumed' => $this->periodAssumed,
            'lead' => $this->lead,
            'comparison' => $this->comparison,
            'parts' => $this->parts,
            'consultation' => $this->consultation,
        ];
    }
}
