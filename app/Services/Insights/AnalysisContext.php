<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataChecks;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\SemanticLayer;
use App\Services\Insights\Data\InsightDataSource;
use DateTimeImmutable;

/**
 * Общее состояние одного анализа: что известно после каждого шага.
 *
 * Шаги не вызывают друг друга, а читают и дописывают контекст: выбранная база, проверки данных, вклады групп,
 * раскладка, находки. Контекст же держит то, что шаги делят — окна, число дней, поправку на разную длину базы,
 * пределы значимости из слоя.
 */
final class AnalysisContext
{
    /** @var array<string, mixed> */
    public array $basis = [];

    /** @var list<array<string, mixed>> */
    public array $alternatives = [];

    /** @var list<array<string, mixed>> */
    public array $dataChecks = [];

    /** @var list<string> */
    public array $blockedBy = [];

    /** @var array<string, array{first_sale: string, days: int}> магазин => сведения: открыт недавно */
    public array $newStores = [];

    /** @var array<string, mixed> */
    public array $totals = [];

    /** @var array<string, array<string, mixed>> разрез (`store`, `category`) => разбор первого уровня */
    public array $cuts = [];

    /** @var list<array{cut: string, sum_of_parts: float, total: float, diff: float, ok: bool}> */
    public array $reconciliations = [];

    /** @var list<array{factor: string, effect: float, share_percent: float|null}> */
    public array $decomposition = [];

    /** @var array<string, mixed>|null */
    public ?array $decompositionDetail = null;

    /** @var list<array<string, mixed>> */
    public array $findings = [];

    /** @var array<string, mixed> */
    public array $timing = [];

    public ?string $emptyReason = null;

    public ?string $haltText = null;

    private int $findingSequence = 0;

    /** @var list<array<string, mixed>> */
    private array $stepLog = [];

    /**
     * @param  array<string, mixed>  $settings  `config/semantic-layer.php → insights`
     */
    public function __construct(
        public readonly InsightRequest $request,
        public readonly InsightDataSource $source,
        public readonly QueryPool $pool,
        public readonly AnalysisBudget $budget,
        public readonly PeriodResolver $periods,
        public readonly DataFreshnessProbe $freshness,
        public readonly AnalyticsSchema $schema,
        public readonly DataChecks $checks,
        public readonly SemanticLayer $layer,
        public readonly array $settings,
    ) {}

    /**
     * Все сверки сошлись и их хотя бы одна: без сверки с независимым разрезом число фактом не называется.
     */
    public function reconciled(): bool
    {
        if ($this->reconciliations === []) {
            return false;
        }

        foreach ($this->reconciliations as $reconciliation) {
            if (! $reconciliation['ok']) {
                return false;
            }
        }

        return true;
    }

    public function halted(): bool
    {
        return $this->emptyReason !== null && $this->haltText !== null;
    }

    /**
     * Остановить анализ: дальше идти нельзя, причина названа.
     */
    public function halt(string $reason, string $text): void
    {
        $this->emptyReason = $reason;
        $this->haltText = $text;
    }

    public function notChecked(string $what): void
    {
        $this->budget->noteNotChecked($what);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, 'significance.'.$key, $default);
    }

    public function nextFindingId(): string
    {
        return 'F'.(++$this->findingSequence);
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    public function addFinding(array $finding): void
    {
        $this->findings[] = $finding;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function logStep(array $entry): void
    {
        $this->stepLog[] = $entry;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function stepLog(): array
    {
        return $this->stepLog;
    }

    /**
     * Окна для запросов: анализируемый период и база.
     *
     * @return array{current: array{start: string, end: string}, basis: array{start: string, end: string}}
     */
    public function windows(): array
    {
        return [
            'current' => ['start' => $this->request->current['start'], 'end' => $this->request->current['end']],
            'basis' => ['start' => (string) $this->basis['start'], 'end' => (string) $this->basis['end']],
        ];
    }

    /**
     * Даты окна по порядку.
     *
     * @param  array{start: string, end: string}  $window
     * @return list<string>
     */
    public function daysOf(array $window): array
    {
        $days = [];
        $day = new DateTimeImmutable($window['start']);
        $end = new DateTimeImmutable($window['end']);

        while ($day <= $end && count($days) < 3700) {
            $days[] = $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }

        return $days;
    }

    /**
     * Во сколько раз период длиннее базы: база, названная короче или длиннее (месяц к месяцу), приводится к длине периода.
     */
    public function scale(): float
    {
        $baseDays = (int) ($this->basis['days'] ?? 0);

        return $baseDays > 0 ? (int) $this->request->current['days'] / $baseDays : 1.0;
    }

    /**
     * Дни периода и базы приходятся на одни и те же дни недели: тогда ряды сравниваются парами, и недельная сезонность
     * сокращается в разности.
     */
    public function paired(): bool
    {
        if ((int) ($this->basis['days'] ?? 0) !== (int) $this->request->current['days']) {
            return false;
        }

        $offset = (int) (new DateTimeImmutable($this->basis['start']))->diff(new DateTimeImmutable($this->request->current['start']))->format('%r%a');

        return $offset % 7 === 0;
    }
}
