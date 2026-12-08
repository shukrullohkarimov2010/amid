<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\DTO\ToolCallDefinition;
use App\Models\User;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\Metrics;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Data\ClickHouseService;
use App\Services\Recommendations\EffectReport;
use App\Services\Recommendations\RecommendationEffect;
use App\Services\Recommendations\RecommendationJournal;

/**
 * Что стало с тем, что агент уже посоветовал.
 *
 * Система, которая раздаёт советы и никогда к ним не возвращается, ничем
 * не рискует: любая рекомендация выглядит разумной, пока её не померили.
 * Этот инструмент поднимает журнал прошлых советов и меряет по витрине,
 * что стало с теми самыми парами товар — магазин.
 *
 * Инструмент только читает: журнал ведёт приложение при выдаче ответа,
 * а здесь строки лишь поднимаются и сравниваются с данными. Модель не
 * может ни записать рекомендацию, ни изменить оценку — она получает
 * посчитанные числа и пересказывает их.
 *
 * Вывод всегда говорит об изменении, а не о причине. Недобор мог
 * сократиться и без всякого вмешательства, и приписывать это совету
 * означало бы выдавать совпадение за заслугу.
 */
final class RecommendationReviewTool extends AnalyticsBaseTool
{
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 30;

    public function __construct(
        AnalyticsSchema $schema,
        QueryCompiler $compiler,
        PeriodResolver $periods,
        ClickHouseService $clickHouse,
        DataFreshnessProbe $freshness,
        private readonly RecommendationJournal $journal,
        private readonly RecommendationEffect $effect,
        private readonly EffectReport $report = new EffectReport,
    ) {
        parent::__construct($schema, $compiler, $periods, $clickHouse, $freshness);
    }

    public function definition(): ToolCallDefinition
    {
        return new ToolCallDefinition(
            name: 'review_recommendations',
            description: 'Что стало с рекомендациями, которые агент выдал раньше: по каждой паре '
                .'товар — магазин из журнала меряется недобор до и после совета за одинаковые по длине '
                .'окна. Отвечает на вопросы «что из твоих рекомендаций сработало», «помогло ли то, '
                .'что ты советовал», «проверь прошлые советы», «что изменилось после рекомендаций». '
                .'Показывает изменение, а не доказанную причину: недобор мог сократиться и сам по себе.',
            inputSchema: [
                'type' => 'object',
                'properties' => [
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Сколько рекомендаций померить (по умолчанию '.self::DEFAULT_LIMIT.').',
                        'minimum' => 1,
                        'maximum' => self::MAX_LIMIT,
                    ],
                ],
                'required' => [],
            ],
            requireAuth: true,
            requiredPermissions: ['module.analytics'],
        );
    }

    public function execute(array $arguments, ?User $user = null): array
    {
        return $this->guarded(function () use ($arguments, $user): array {
            // Недоступность витрины проверяется первой, до всего остального:
            // без неё мерить нечем в принципе, и любой другой отказ на её
            // фоне назвал бы пользователю неверную причину.
            $lastDataDate = $this->effect->lastDataDate();

            if ($lastDataDate === null) {
                // Пустая витрина и недоступная витрина здесь неразличимы для
                // пользователя, но это точно не «рекомендации не сработали».
                return $this->error(
                    'В витрине нет продаж, по которым можно померить эффект рекомендаций.',
                    'data_source_unavailable',
                );
            }

            if ($user === null) {
                return $this->error(
                    'Журнал рекомендаций ведётся по пользователю: без авторизации мерить нечего.',
                    'unauthorized',
                );
            }

            $limit = $this->rowLimit($user, $arguments['limit'] ?? null, self::DEFAULT_LIMIT, self::MAX_LIMIT);

            $recommendations = $this->journal->ripe(
                $user,
                $lastDataDate,
                RecommendationEffect::MIN_ELAPSED_DAYS,
                $limit,
            );

            if ($recommendations === []) {
                return $this->success(
                    [
                        'found' => false,
                        'rows' => [],
                        'recorded_total' => $this->journal->count($user),
                        'conclusion' => $this->nothingToMeasure($user),
                    ] + $this->sourceMeta(),
                    'Рекомендаций, готовых к замеру, нет',
                );
            }

            $measured = $this->effect->measure($recommendations, $lastDataDate);

            return $this->success(
                [
                    'found' => true,
                    'rows' => $measured,
                    'totals' => $this->totals($measured),
                    'recorded_total' => $this->journal->count($user),
                    'method_note' => sprintf(
                        'Недобор считается тем же способом, что и при выдаче совета, и сравнивается за '
                        .'одинаковые окна: столько же дней до границы данных рекомендации, сколько после. '
                        .'Минимальный срок замера — %d дней.',
                        RecommendationEffect::MIN_ELAPSED_DAYS,
                    ),
                    'causality_note' => EffectReport::CAUSALITY_CAVEAT,
                    'conclusion' => $this->report->conclusion($measured),
                ] + $this->sourceMeta(),
                sprintf('Померено рекомендаций: %d', count($measured)),
            );
        });
    }

    /**
     * Почему мерить нечего — с разделением «советов не было» и «рано».
     */
    private function nothingToMeasure(User $user): string
    {
        $total = $this->journal->count($user);

        if ($total === 0) {
            return 'Журнал рекомендаций пуст: агент ещё не выдавал адресных советов по парам '
                .'товар — магазин. Спросите, где магазины недобирают по товарам, — совет запишется, '
                .'и через две недели его можно будет померить.';
        }

        return sprintf(
            'В журнале %d рекомендаций, но ни одна пока не готова к замеру: после них в витрине '
            .'прошло меньше %d дней. Замер сравнивает одинаковые по длине окна до и после совета, '
            .'и на коротком окне разница показала бы расписание выходных, а не результат.',
            $total,
            RecommendationEffect::MIN_ELAPSED_DAYS,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    private function totals(array $rows): array
    {
        $ripe = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['measured'] ?? false) === true,
        ));

        $improved = 0;
        $worsened = 0;
        $recovered = 0.0;
        $lost = 0.0;

        foreach ($ripe as $row) {
            $change = $row['change'] ?? null;

            if (! is_numeric($change)) {
                continue;
            }

            if ((float) $change < 0.0) {
                $improved++;
                $recovered += abs((float) $change);

                continue;
            }

            if ((float) $change > 0.0) {
                $worsened++;
                $lost += (float) $change;
            }
        }

        return [
            'recommendations' => count($rows),
            'measured' => count($ripe),
            'too_early' => count($rows) - count($ripe),
            'improved' => $improved,
            'worsened' => $worsened,
            'shortfall_recovered' => Metrics::round($recovered, 2),
            'shortfall_grown' => Metrics::round($lost, 2),
        ];
    }
}
