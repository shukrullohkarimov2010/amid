<?php

declare(strict_types=1);

namespace App\Services\Insights;

use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\InvalidAnalyticsQueryException;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataChecks;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\Provenance;
use App\Services\Analytics\QueryCompiler;
use App\Services\Analytics\SemanticLayer;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Insights\Data\ClickHouseInsightSource;
use App\Services\Insights\Data\InsightDataSource;
use App\Services\Insights\Steps\ChooseBasis;
use App\Services\Insights\Steps\DataArtifactChecks;
use App\Services\Insights\Steps\DrillDown;
use App\Services\Insights\Steps\InsightStep;
use App\Services\Insights\Steps\PriceVolumeMixStep;
use Closure;

/**
 * Движок причин и рекомендаций: «почему упала (выросла) выручка».
 *
 * Оркестратор: область доступа → бюджет → шаги (база сравнения, проверки данных, спуск по иерархии, раскладка цена —
 * объём — структура) → классификация находок → рекомендации → результат `insight.result/1` (контракт C7) с provenance.
 *
 * Принципы, из-за которых это не «ещё один отчёт»:
 *  - причина называется только если изменение отличимо от обычного разброса (значимость по суточным рядам с поправкой
 *    на число проверяемых групп); на шуме результат — «значимых причин в данных не найдено», а не придуманная причина;
 *  - находка — `fact` только если сверка независимых разрезов сошлась и ни одна блокирующая проверка данных не провалена;
 *  - рекомендация — только с полным основанием (`RecommendationValidator`);
 *  - бюджет (запросы, секунды, глубина) из слоя; исчерпание — `coverage.truncated` и список «что не проверено»;
 *  - права: каждый запрос несёт область доступа в SQL, кэш — отпечаток области; чужой магазин в находках не появится.
 *
 * Языковая модель к числам не прикасается: ответ строит слой ответов (зона №1) поверх готового результата.
 */
final class InsightEngine
{
    public const SCHEMA = 'insight.result/1';

    /** Находки, которые описывают данные или открытие магазина, но причиной изменения не являются. */
    private const NOT_A_CAUSE = ['data_artifact', 'new_store', 'root_cause'];

    /** Находки, которые уже гипотезы по своей природе или говорят о данных, а не о причине: оговорка к ним не дописывается. */
    private const NOT_DEMOTED = ['data_artifact', 'systemic_change', 'root_cause'];

    public function __construct(
        private readonly AnalyticsSchema $schema,
        private readonly QueryCompiler $compiler,
        private readonly PeriodResolver $periods,
        private readonly ClickHouseService $clickHouse,
        private readonly DataFreshnessProbe $freshness,
        private readonly InsightCache $cache,
    ) {}

    /**
     * Объяснить изменение показателя по аргументам вызова.
     *
     * Аргументы: `measure` (по умолчанию выручка), `period` или `period_start`/`period_end` (по умолчанию последние
     * 7 дней), `baseline_start`/`baseline_end` либо `compare_to` (`previous_period`, `same_period_last_year`),
     * `stores` и `categories` — сужение вопроса точными названиями из данных. Права пользователя ставятся здесь.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> insight.result/1
     *
     * @throws InvalidAnalyticsQueryException показатель вне списка слоя
     */
    public function explain(array $arguments, ?User $user = null): array
    {
        return AccessScope::runFor($user, fn (): array => $this->explainRequest($this->requestFrom($arguments)));
    }

    /**
     * Объяснить изменение для готового вопроса под действующей областью доступа (`AccessScope::active()`).
     *
     * @param  (Closure(QueryPool): InsightDataSource)|null  $sourceFactory  подмена источника чисел (тесты); по умолчанию — витрина
     * @param  (Closure(): float)|null  $clock  подмена часов бюджета (тесты)
     * @return array<string, mixed> insight.result/1
     */
    public function explainRequest(InsightRequest $request, ?Closure $sourceFactory = null, ?Closure $clock = null): array
    {
        $access = AccessScope::active();
        $ttl = (int) config('semantic-layer.insights.cache.ttl_seconds', 600);
        $key = $this->cache->key($request, $access->hash, $this->watermark());

        if ($ttl > 0 && $sourceFactory === null && ($hit = $this->cache->get($key, $access->hash)) !== null) {
            $hit['coverage']['served_from_cache'] = true;

            return $hit;
        }

        $budget = AnalysisBudget::fromConfig($clock);
        $pool = new QueryPool($budget, $access->hash, 'in'.substr(bin2hex(random_bytes(3)), 0, 6), $this->clickHouse);
        $source = $sourceFactory !== null ? $sourceFactory($pool) : new ClickHouseInsightSource($this->schema, $this->compiler, $pool, $request->filters);

        $context = new AnalysisContext(
            $request,
            $source,
            $pool,
            $budget,
            $this->periods,
            $this->freshness,
            $this->schema,
            new DataChecks(new BudgetedClickHouse($pool), $this->schema, $this->compiler),
            new SemanticLayer($this->schema),
            (array) config('semantic-layer.insights', []),
        );

        $sourceFailure = null;

        foreach ($this->steps() as $step) {
            if ($context->halted()) {
                break;
            }

            try {
                $step->run($context);
            } catch (DataSourceUnavailableException $e) {
                // Источник не ответил на шаге: результат неполон, и это названо, а не молчание.
                $sourceFailure = $e->reason();
                $context->notChecked(sprintf('шаг «%s»: источник данных не ответил (%s)', $step->id(), $e->reason()));
            } catch (BudgetExhaustedException) {
                $context->notChecked(sprintf('шаг «%s»: исчерпан бюджет анализа', $step->id()));
            }
        }

        $result = $this->assemble($context, $access, $sourceFailure);

        if ($ttl > 0 && $sourceFactory === null && $sourceFailure === null && ! $budget->truncated()) {
            $this->cache->put($key, $result, $ttl);
        }

        return $result;
    }

    /**
     * @return list<InsightStep>
     */
    private function steps(): array
    {
        return [new ChooseBasis, new DataArtifactChecks, new DrillDown, new PriceVolumeMixStep];
    }

    /**
     * Вопрос из аргументов вызова: показатель из списка слоя, период разобран резольвером, сужение — по ролям.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function requestFrom(array $arguments): InsightRequest
    {
        $allowed = array_values(array_map('strval', (array) config('semantic-layer.insights.metrics', ['revenue'])));
        $metric = is_string($arguments['measure'] ?? null) && $arguments['measure'] !== '' ? $arguments['measure'] : 'revenue';

        if (! in_array($metric, $allowed, true) || ! $this->schema->hasMeasure(AnalyticsSchema::TABLE_SALES, $metric)) {
            throw InvalidAnalyticsQueryException::unknownMeasure($metric, AnalyticsSchema::TABLE_SALES, $allowed);
        }

        $string = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        $current = $this->periods->resolve(
            $string($arguments['period'] ?? null) ?? ($string($arguments['period_start'] ?? null) === null ? 'last_7_days' : null),
            $string($arguments['period_start'] ?? null),
            $string($arguments['period_end'] ?? null),
        );

        $baseline = $string($arguments['baseline_start'] ?? null) !== null && $string($arguments['baseline_end'] ?? null) !== null
            ? $this->periods->resolve(null, $string($arguments['baseline_start'] ?? null), $string($arguments['baseline_end'] ?? null))
            : null;

        $restrict = [];

        foreach (['stores' => 'store', 'categories' => 'category'] as $argument => $role) {
            $values = array_values(array_filter(array_map('strval', (array) ($arguments[$argument] ?? [])), static fn (string $value): bool => $value !== ''));

            if ($values !== []) {
                $restrict[$role] = $values;
            }
        }

        $basisType = ($arguments['compare_to'] ?? null) === InsightRequest::BASIS_LAST_YEAR ? InsightRequest::BASIS_LAST_YEAR : null;

        return new InsightRequest($metric, $current, $baseline, $basisType, $restrict);
    }

    private function watermark(): string
    {
        $probe = $this->freshness->probe();

        return ((string) ($probe['sales_last_date'] ?? '')).'|'.((string) ($probe['sales_rows'] ?? ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function assemble(AnalysisContext $context, AccessScope $access, ?string $sourceFailure): array
    {
        $this->demoteUnconfirmed($context);

        $factual = array_values(array_filter($context->findings, static fn (array $finding): bool => in_array($finding['class'], ['fact', 'hypothesis'], true)));
        $causal = array_values(array_filter($factual, static fn (array $finding): bool => ! in_array($finding['kind'], self::NOT_A_CAUSE, true)));

        if ($context->emptyReason === null && $causal === [] && $context->totals !== []) {
            $context->emptyReason = 'no_significant_cause';
        }

        if ($context->emptyReason === null && $context->totals === []) {
            $context->emptyReason = $sourceFailure !== null ? 'source_unavailable' : 'budget_exhausted';
        }

        $blocked = $context->blockedBy !== [] || ! $context->reconciled();
        $builder = new RecommendationBuilder;
        $validator = new RecommendationValidator;
        $filtered = $validator->filter($blocked ? [] : $builder->build($context, $context->findings), $context->findings, false);
        $reconciliation = $this->reconciliation($context);
        $metric = $context->request->metric;
        $measure = $context->schema->measure(AnalyticsSchema::TABLE_SALES, $metric);

        $result = [
            'schema' => self::SCHEMA,
            'status' => $this->status($context, $causal),
            'scope' => ['access_hash' => $access->hash, 'categories' => $access->categories, 'stores' => $access->stores],
            'period' => $this->period($context),
            'basis' => $context->basis === [] ? null : $context->basis + ['alternatives' => $context->alternatives],
            'metric' => ['id' => $metric, 'label' => $measure['label'], 'unit' => $measure['unit'], 'additive' => $context->layer->additivity(AnalyticsSchema::TABLE_SALES, $metric)],
            'totals' => $context->totals === [] ? null : $context->totals,
            'decomposition' => $context->decomposition,
            'reconciliation' => $reconciliation,
            'contributions' => $this->contributions($context),
            'findings' => $context->findings,
            'data_checks' => $context->dataChecks,
            'coverage' => $this->coverage($context),
            'recommendations' => $filtered['accepted'],
            'recommendations_discarded' => count($filtered['discarded']),
            'empty_reason' => $context->emptyReason,
            'caveats' => $this->caveats($context),
            'summary' => $this->summary($context, $factual, $causal),
        ];

        if ($context->emptyReason !== null && $causal === []) {
            $result['next_checks'] = $this->nextChecks($context);
        }

        $result['provenance'] = $this->provenance($context, $access, $reconciliation);

        return $this->clean($result);
    }

    /**
     * Находка-факт опускается до гипотезы, если сверка разрезов не сошлась или блокирующая проверка данных провалена.
     */
    private function demoteUnconfirmed(AnalysisContext $context): void
    {
        $reason = match (true) {
            $context->blockedBy !== [] => 'проверка данных не пройдена ('.implode(', ', $context->blockedBy).')',
            $context->totals !== [] && ! $context->reconciled() => 'сверка независимых разрезов итога не сошлась',
            default => null,
        };

        if ($reason === null) {
            return;
        }

        foreach ($context->findings as $index => $finding) {
            if (in_array($finding['kind'], self::NOT_DEMOTED, true) || ! in_array($finding['class'], ['fact', 'hypothesis'], true)) {
                continue;
            }

            $context->findings[$index]['class'] = 'hypothesis';
            $context->findings[$index]['statement'] = 'Вывод не подтверждён данными: '.$reason.'. '.$finding['statement'];
        }
    }

    /**
     * Статус ответа (C1): что именно получилось, а не «успех или нет».
     *
     * @param  list<array<string, mixed>>  $causal  находки, называющие причину
     */
    private function status(AnalysisContext $context, array $causal): string
    {
        return match (true) {
            $context->emptyReason === 'no_data' => 'no_data',
            $context->emptyReason === 'source_unavailable' => 'source_unavailable',
            in_array($context->emptyReason, ['no_basis_data', 'budget_exhausted'], true) => 'insufficient_data',
            $causal !== [] => 'ok',
            $context->blockedBy !== [] => 'data_gap',
            $context->emptyReason === 'window_too_short' => 'insufficient_data',
            default => 'ok_zero',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function period(AnalysisContext $context): array
    {
        $current = $context->request->current;
        $partial = null;

        foreach ($context->dataChecks as $check) {
            if ($check['id'] === 'partial_last_day') {
                $partial = $check;
            }
        }

        return [
            'start' => $current['start'],
            'end' => $current['end'],
            'days' => (int) $current['days'],
            'label' => (string) ($current['label'] ?? ''),
            'complete_through' => $partial['facts']['complete_through'] ?? null,
            'is_partial' => $partial !== null && $partial['status'] !== DataChecks::PASS && $partial['handled'] === 'flagged',
            'shifted' => (bool) ($current['shifted'] ?? false),
            'partial_days_excluded' => array_values((array) ($current['partial_days_excluded'] ?? [])),
            'tz' => (string) config('semantic-layer.company.timezone', 'UTC'),
        ];
    }

    /**
     * Сверки: итог, посчитанный разными разрезами, — одно число (сумма частей против итога).
     *
     * @return array<string, mixed>
     */
    private function reconciliation(AnalysisContext $context): array
    {
        $tolerance = (float) data_get($context->settings, 'reconciliation_tolerance', 0.5);
        $checks = $context->reconciliations;
        $total = $context->totals['delta'] ?? 0.0;
        $parts = $checks === [] ? 0.0 : (float) $checks[0]['sum_of_parts'];

        return [
            'sum_of_parts' => $parts,
            'total' => $total,
            'diff' => $parts - $total,
            'tolerance' => $tolerance,
            'ok' => $context->reconciled(),
            'checks' => $checks,
        ];
    }

    /**
     * Вклады групп первого уровня: самые весомые поимённо и «остальные» одной строкой — сумма сходится с итогом.
     *
     * @return array<string, mixed>
     */
    private function contributions(AnalysisContext $context): array
    {
        $result = [];

        foreach ($context->cuts as $role => $cut) {
            $groups = $cut['groups'];
            $listed = array_slice($groups, 0, 10);
            $rest = array_slice($groups, 10);

            $result[$role] = [
                'groups' => array_map(static fn (array $group): array => [
                    'group' => $group['group'],
                    'current' => $group['current'],
                    'basis' => $group['basis'],
                    'delta' => $group['delta'],
                    'delta_percent' => $group['delta_percent'],
                    'share_of_change_percent' => $group['share_of_change_percent'],
                    't' => is_finite($group['critical_t']) ? $group['t'] : null,
                    'flagged' => $group['flagged'],
                    'status' => $group['status'],
                ], $listed),
                'rest' => ['groups' => count($rest), 'delta' => array_sum(array_column($rest, 'delta'))],
                'groups_total' => count($groups),
                'tested' => $cut['tested'],
                'candidates_with_series' => $cut['series_candidates'] ?? null,
                'peers' => ['median_change_percent' => $cut['peers']['applied'] ? $cut['peers']['median_change_percent'] : null, 'count' => $cut['peers']['count']],
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function coverage(AnalysisContext $context): array
    {
        $cut = $context->cuts['store'] ?? $context->cuts['category'] ?? null;
        $share = null;

        if ($cut !== null) {
            $all = array_sum(array_map(static fn (array $group): float => abs($group['delta']), $cut['groups']));
            $listed = array_sum(array_map(static fn (array $group): float => abs($group['delta']), array_slice($cut['groups'], 0, 10)));
            $share = $all > 0.0 ? $listed / $all : null;
        }

        return [
            'queries' => $context->pool->executed(),
            'time_ms' => $context->budget->elapsedMilliseconds(),
            'truncated' => $context->budget->truncated(),
            'dimension_share' => $share,
            'not_checked' => $context->budget->notChecked(),
            'budget' => [
                'max_queries' => $context->budget->maxQueries,
                'max_seconds' => $context->budget->maxSeconds,
                'max_depth' => $context->budget->maxDepth,
                'exhausted_by' => $context->budget->exhaustedBy(),
            ],
            'served_from_cache' => false,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $factual  находки-факты и гипотезы
     * @param  list<array<string, mixed>>  $causal  из них те, что называют причину
     */
    private function summary(AnalysisContext $context, array $factual, array $causal): string
    {
        if ($context->haltText !== null) {
            return $context->haltText;
        }

        if ($context->totals === []) {
            return 'Анализ не выполнен: '.($context->budget->notChecked()[0] ?? 'данных для разбора нет').'.';
        }

        $totals = $context->totals;
        $metric = $context->request->metric;
        $label = (string) $context->schema->measure(AnalyticsSchema::TABLE_SALES, $metric)['label'];

        $change = (float) $totals['delta'] == 0.0
            ? 'без изменений'
            : sprintf('%s на %s (%s)', (float) $totals['delta'] < 0 ? 'снижение' : 'рост', Presentation::amount($context->schema, $metric, abs((float) $totals['delta'])), Presentation::percent($totals['delta_percent']));

        $headline = sprintf(
            '%s за %s: %s относительно базы %s – %s.',
            $label,
            $this->periodPhrase((string) ($context->request->current['label'] ?? '')),
            $change,
            (string) $context->basis['start'],
            (string) $context->basis['end'],
        );

        if (($context->basis['normalized_by'] ?? 'none') === 'per_day') {
            $raw = (float) $totals['current'] - (float) $totals['basis_raw'];
            $headline .= sprintf(
                ' База приведена к длине периода (%d дн. → %d дн., среднее за день × %d); без приведения база %s, а изменение %s (%s).',
                (int) $context->basis['days'],
                (int) $context->request->current['days'],
                (int) $context->request->current['days'],
                Presentation::amount($context->schema, $metric, (float) $totals['basis_raw']),
                Presentation::amount($context->schema, $metric, $raw, true),
                Presentation::percent(Metrics::growth((float) $totals['current'], (float) $totals['basis_raw'])),
            );
        }

        foreach ($this->caveats($context) as $caveat) {
            $headline .= ' Оговорка по данным: '.$caveat;
        }

        if ($context->blockedBy !== []) {
            $headline = 'Вывод не подтверждён данными (проверки: '.implode(', ', $context->blockedBy).'). '.$headline;
        }

        $note = $context->budget->truncated() ? ' Проверено не всё из-за ограничения анализа: '.implode('; ', $context->budget->notChecked()).'.' : '';

        if ($factual !== [] && $causal === []) {
            return $headline.' '.$factual[0]['statement'].' Других значимых причин в данных не найдено.'.$note;
        }

        if ($factual === []) {
            return $headline.' '.match ($context->emptyReason) {
                'window_too_short' => 'Окно слишком короткое, чтобы отличить изменение от обычных колебаний: значимых причин в данных не найдено.',
                default => 'Значимых причин в данных не найдено: изменение в пределах обычных колебаний, ни один магазин и ни одна категория не выделяются на фоне остальных.',
            }.$note;
        }

        return $headline.' '.$factual[0]['statement'].$note;
    }

    /**
     * Оговорки по данным, которые не стали находками: непройденная, но не блокирующая проверка (себестоимость не везде,
     * витрина отстаёт). Открытые магазины и блокирующие проверки названы находками и здесь не повторяются.
     *
     * @return list<string>
     */
    private function caveats(AnalysisContext $context): array
    {
        $caveats = [];

        foreach ($context->dataChecks as $check) {
            if ($check['status'] === DataChecks::PASS || $check['id'] === 'new_store' || in_array($check['id'], $context->blockedBy, true) || ($check['facts']['unverified'] ?? false)) {
                continue;
            }

            $caveats[] = (string) $check['detail'];
        }

        return $caveats;
    }

    /**
     * Подпись периода для фразы «… за <период>»: подпись из дат («с … по …») без слова «период» читалась бы «за с …».
     */
    private function periodPhrase(string $label): string
    {
        return str_starts_with($label, 'с ') ? 'период '.$label : $label;
    }

    /**
     * Что проверить, когда причин не найдено: разрезы и данные, которых этот анализ не видит.
     *
     * @return list<string>
     */
    private function nextChecks(AnalysisContext $context): array
    {
        $checks = [];

        foreach ($context->alternatives as $alternative) {
            if (($alternative['type'] ?? '') === 'same_period_last_year' && ($alternative['available'] ?? false)) {
                $checks[] = 'Сравнить с тем же периодом прошлого года: он есть в данных.';
            }

            if (($alternative['type'] ?? '') === 'plan') {
                $checks[] = 'Сравнить с планом: '.($alternative['note'] ?? 'плана в данных нет').'.';
            }
        }

        $checks[] = 'Взять период длиннее: на коротком окне обычные колебания неотличимы от изменения.';
        $checks[] = 'Проверить наличие товара на полках и остатки по магазинам и категориям: падение выручки из-за пустой полки видно по остаткам, а не по продажам.';
        $checks[] = 'Спросить про конкретный магазин, категорию или товар: движок смотрит на сеть, а локальный провал малой группы в общих числах не виден.';

        foreach ($context->budget->notChecked() as $skipped) {
            $checks[] = 'Не проверено из-за бюджета: '.$skipped.'.';
        }

        return $checks;
    }

    /**
     * Provenance результата (C4) + стоимость анализа: сколько запросов, сколько времени, какие.
     *
     * @param  array<string, mixed>  $reconciliation
     * @return array<string, mixed>
     */
    private function provenance(AnalysisContext $context, AccessScope $access, array $reconciliation): array
    {
        $storeColumn = AccessScope::storeColumns(AnalyticsSchema::TABLE_SALES, $context->schema)[0] ?? '';
        $categoryColumn = (string) data_get($context->settings, 'dimensions.category', 'category');

        $provenance = Provenance::build('insight_engine', [
            'table' => AnalyticsSchema::TABLE_SALES,
            'period' => $context->request->current,
            'measures' => [$context->request->metric],
            'dimensions' => array_values(array_filter([$storeColumn, $categoryColumn])),
            'data_checks' => $context->dataChecks,
            'no_data_for_period' => $context->emptyReason === 'no_data',
        ]);

        $period = $this->period($context);
        $provenance['period']['complete_through'] = $period['complete_through'];
        $provenance['period']['is_partial'] = $period['is_partial'];
        $provenance['insight_empty_reason'] = $context->emptyReason ?? 'none';
        $provenance['reconciled'] = $reconciliation['ok'];
        $provenance['queries'] = $context->pool->log();
        $provenance['query_count'] = $context->pool->executed();
        $provenance['time_ms'] = $context->budget->elapsedMilliseconds();
        $provenance['truncated'] = $context->budget->truncated();
        $provenance['scope_hash'] = $access->hash;

        return $provenance;
    }

    /**
     * Результат в виде, пригодном для JSON: числа округлены, нечисловое (бесконечность, NaN) — `null`.
     */
    private function clean(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->clean($item), $value);
        }

        if (is_float($value)) {
            return is_finite($value) ? Metrics::round($value, 4) : null;
        }

        return $value;
    }
}
