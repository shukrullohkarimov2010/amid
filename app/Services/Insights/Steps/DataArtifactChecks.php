<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataChecks;
use App\Services\Analytics\Provenance;
use App\Services\Authorization\AccessScope;
use App\Services\Insights\AnalysisContext;
use App\Services\Insights\BudgetExhaustedException;

/**
 * Проверки артефактов данных ДО выводов.
 *
 * Причину изменения нельзя называть, пока не исключено, что «изменение» — свойство данных: недогруженный последний
 * день, устаревшая выгрузка, база, которой в данных нет, магазин, открытый внутри окна, не заведённая себестоимость.
 * Здесь собираются проверки реестра слоя (`DataChecks`) и проверки, зависящие от выбранной базы; их записи идут в
 * результат (`data_checks`) и в provenance, а непройденная проверка, блокирующая вывод (`blocks_conclusion`),
 * опускает находки до гипотез и снимает рекомендации (C7).
 */
final class DataArtifactChecks implements InsightStep
{
    public function id(): string
    {
        return 'data_artifact_checks';
    }

    public function run(AnalysisContext $context): void
    {
        $entries = [];

        $partial = $this->partialLastDay($context);

        if ($partial !== null) {
            $entries[] = $partial;
        }

        $entries[] = $this->staleMart($context);

        $basisCoverage = $this->basisCoverage($context);

        if ($basisCoverage !== null) {
            $entries[] = $basisCoverage;
        }

        $store = AccessScope::storeColumns(AnalyticsSchema::TABLE_SALES, $context->schema)[0] ?? '';

        try {
            foreach ($context->checks->run(
                AnalyticsSchema::TABLE_SALES,
                [$context->request->metric],
                $store === '' ? [] : [$store],
                $context->request->current,
                $context->request->filters,
            ) as $entry) {
                $entries[] = $entry;
            }
        } catch (BudgetExhaustedException) {
            $context->notChecked('проверки качества данных реестра (себестоимость, новые магазины): исчерпан лимит запросов');
        }

        $context->dataChecks = $entries;
        $context->blockedBy = DataChecks::blocking($entries);

        foreach ($entries as $entry) {
            if (in_array($entry['id'], $context->blockedBy, true)) {
                $context->addFinding($this->artifactFinding($context, $entry));
            }
        }

        foreach ($entries as $entry) {
            if ($entry['id'] === 'new_store') {
                foreach ((array) ($entry['facts']['new_stores'] ?? []) as $newStore) {
                    if (is_array($newStore) && isset($newStore['store'], $newStore['first_sale'])) {
                        $context->newStores[(string) $newStore['store']] = ['first_sale' => (string) $newStore['first_sale'], 'days' => (int) ($newStore['days'] ?? 0)];
                    }
                }
            }
        }
    }

    /**
     * Проверка данных, не пройденная так, что вывод нельзя подавать как факт, — сама находка: изменение, возможно, свойство
     * данных, а не продаж. Это факт о данных (проверка не пройдена), а не о причине в реальности.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function artifactFinding(AnalysisContext $context, array $entry): array
    {
        return [
            'id' => $context->nextFindingId(),
            'class' => 'fact',
            'kind' => 'data_artifact',
            'statement' => 'Сначала данные, потом причина: '.$entry['detail'].' Пока это не исправлено, объяснять изменение выводами о магазинах и категориях нельзя.',
            'confidence' => 'high',
            'subject' => ['role' => 'check', 'value' => $entry['id']],
            'direction' => null,
            'magnitude' => null,
            'significance' => null,
            'evidence' => [],
            'facts' => $entry['facts'],
            'how_computed' => [
                'period' => ['start' => $context->request->current['start'], 'end' => $context->request->current['end']],
                'basis' => ['type' => $context->basis['type'], 'start' => $context->basis['start'], 'end' => $context->basis['end']],
                'filters' => [],
                'query_ids' => [],
            ],
        ];
    }

    /**
     * Неполный последний день внутри периода: сравнение с полными днями базы искажено, вывод не подаётся как факт.
     *
     * @return array<string, mixed>|null
     */
    private function partialLastDay(AnalysisContext $context): ?array
    {
        $completeness = $context->freshness->completeness();

        if (! ($completeness['available'] ?? false)) {
            return $this->entry($context, 'partial_last_day', DataChecks::WARN, 'none', 'Полноту последних дней проверить не удалось: источник не ответил. Не говори, что последний день полон.', ['unverified' => true]);
        }

        $check = Provenance::partialLastDayCheck([
            'period' => $context->request->current,
            'data_complete_through' => $completeness['complete_through'],
            'data_partial_days' => $completeness['partial_days'],
        ]);

        if ($check === null) {
            return null;
        }

        // Неполный день внутри периода (warn, flagged) для сравнения с полной базой — отказ: итог занижен на объём недогрузки.
        $status = $check['status'] === DataChecks::WARN && $check['handled'] === 'flagged' ? DataChecks::FAIL : $check['status'];

        return $this->entry($context, 'partial_last_day', $status, $check['handled'], $check['detail'], ['partial_days' => $completeness['partial_days'], 'complete_through' => $completeness['complete_through']]);
    }

    /**
     * Выгрузка отстаёт от календаря больше допустимого: «последние дни» — не последние.
     *
     * @return array<string, mixed>
     */
    private function staleMart(AnalysisContext $context): array
    {
        $probe = $context->freshness->probe();
        $lag = $probe['lag_days'] ?? null;
        $limit = (int) $context->layer->checkSetting('stale_mart', 'max_lag_days', 3);

        if ($lag === null) {
            return $this->entry($context, 'stale_mart', DataChecks::WARN, 'none', 'Свежесть витрины определить не удалось.', ['unverified' => true]);
        }

        if ((int) $lag > $limit) {
            return $this->entry($context, 'stale_mart', DataChecks::WARN, 'flagged', sprintf('Витрина отстаёт от календаря на %d дн. (допустимо %d): последний загруженный день — %s.', (int) $lag, $limit, (string) ($probe['sales_last_date'] ?? '')), ['lag_days' => (int) $lag, 'last_date' => $probe['sales_last_date'] ?? null]);
        }

        return $this->entry($context, 'stale_mart', DataChecks::PASS, 'none', sprintf('Витрина свежая: отставание %d дн.', (int) $lag), ['lag_days' => (int) $lag]);
    }

    /**
     * База сравнения покрыта данными частично: начало базы раньше первой загруженной даты.
     *
     * @return array<string, mixed>|null
     */
    private function basisCoverage(AnalysisContext $context): ?array
    {
        $coverage = (string) ($context->basis['coverage'] ?? 'unknown');

        return match ($coverage) {
            'partial' => $this->entry($context, 'basis_coverage', DataChecks::FAIL, 'flagged', sprintf('База сравнения (%s – %s) покрыта данными лишь частично: выгрузка начинается позже её начала. Итог базы занижен, и изменение — завышено.', $context->basis['start'], $context->basis['end']), ['coverage' => 'partial']),
            'unknown' => $this->entry($context, 'basis_coverage', DataChecks::WARN, 'none', 'Покрытие базы данными проверить не удалось.', ['unverified' => true]),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{id: string, status: string, handled: string, detail: string, affects: list<string>, severity: string, blocks_conclusion: bool, facts: array<string, mixed>}
     */
    private function entry(AnalysisContext $context, string $id, string $status, string $handled, string $detail, array $facts): array
    {
        // Проверка, которой нет в реестре слоя (покрытие базы), по умолчанию блокирует вывод: сравнение с неполной базой — не факт.
        $inRegistry = $context->layer->check($id) !== [];

        return [
            'id' => $id,
            'status' => $status,
            'handled' => $handled,
            'detail' => $detail,
            'affects' => [$context->request->metric],
            'severity' => $inRegistry ? (string) $context->layer->checkSetting($id, 'severity', 'warns') : 'blocks_conclusion',
            'blocks_conclusion' => $inRegistry ? $context->layer->checkBlocksConclusion($id) : true,
            'facts' => $facts,
        ];
    }
}
