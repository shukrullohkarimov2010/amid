<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Monitoring\PrometheusExporter;
use App\Services\Tools\ToolRegistry;
use Illuminate\Support\Facades\Log;

/**
 * Data Verification Layer (ТЗ v2.1 Section 7.1, Requirements A7-A8)
 *
 * CRITICAL: Verifies that numerical values in LLM responses match the raw tool call results
 * BEFORE sending to user. This is the gateway preventing hallucinations and incorrect data.
 *
 * Architecture:
 * - Tool calls are executed and results stored (raw_result)
 * - LLM generates text response based on tool results
 * - This layer extracts numbers from LLM response
 * - Compares them byte-for-byte with raw_result
 * - Blocks response if mismatch exceeds threshold
 * - Logs incident for audit trail
 * - Records metrics for monitoring
 */
final class DataVerificationLayer
{
    private readonly NumericProvenanceChecker $provenance;

    public function __construct(
        private readonly AnswerExtractor $extractor,
        private readonly NumericComparator $comparator,
        private readonly VerificationLogger $logger,
        ?NumericProvenanceChecker $provenance = null,
        private readonly ?ToolRegistry $tools = null,
    ) {
        $this->provenance = $provenance ?? new NumericProvenanceChecker($extractor);
    }

    /**
     * Verify an LLM response against tool call results.
     *
     * @param  string  $response  The LLM-generated response text
     * @param  array<ToolCall>  $toolCalls  The tool calls that were executed
     * @param  User|null  $user  The requesting user (for audit logging)
     * @return DataVerificationResult Contains verification status and metadata
     */
    public function verify(
        string $response,
        array $toolCalls,
        ?User $user = null,
        string $userQuery = '',
    ): DataVerificationResult {
        $startTime = microtime(true);
        $violations = [];

        // Замечания, которые не должны блокировать ответ: они говорят о
        // полноте пересказа, а не о достоверности. Ведём их отдельно, чтобы
        // случайное добавление в $violations не превратило наблюдение в отказ.
        $advisories = [];

        // No tool calls means no numerical data to verify
        if (empty($toolCalls)) {
            return DataVerificationResult::passed($response);
        }

        // CRITICAL: Block responses built from stale/fallback/unavailable data sources.
        // These are NOT trusted data — they are placeholders that must never reach the user.
        // EXCEPTION: An explicit tool error (success=false) is handled by the caller
        // (AgentService) which replaces the response with a friendly message. Empty
        // results from a live source are a VALID "no data" answer, not untrusted data.
        foreach ($toolCalls as $tc) {
            if (! is_array($tc->result)) {
                continue;
            }

            $res = $tc->result;
            $ds = $res['data']['data_source'] ?? $res['data_source'] ?? $res['data']['source'] ?? null;
            $stale = $res['data']['stale'] ?? $res['stale'] ?? false;

            // Skip tools that returned an explicit error — the caller already
            // replaced the response with a friendly "source unavailable" message.
            if (($res['success'] ?? true) === false || isset($res['error'])) {
                continue;
            }

            if ($stale === true || $ds === 'fallback' || $ds === 'unavailable') {
                $violations[] = [
                    'tool' => $tc->name,
                    'expected' => [],
                    'actual' => [],
                    'discrepancy' => 1.0,
                    'severity' => 'HIGH',
                    'reason' => "Tool '{$tc->name}' returned data from an untrusted source ({$ds}). "
                        .'Response blocked to prevent fabricated data from reaching the user.',
                ];
            }
        }

        if (! empty($violations)) {
            $incidentId = $this->logger->logViolation(
                response: $response,
                toolCalls: $toolCalls,
                violations: $violations,
                user: $user,
                elapsedTimeMs: (int) ((microtime(true) - $startTime) * 1000),
            );

            PrometheusExporter::incrementCounter('verification_checks_total');
            PrometheusExporter::incrementCounter('verification_failures_total');
            PrometheusExporter::incrementCounter('verification_high_severity');

            Log::critical('Data verification failed: untrusted data source', [
                'incident_id' => $incidentId,
                'user_id' => $user?->id,
                'violations' => $violations,
                'timestamp' => now()->toIso8601String(),
            ]);

            return DataVerificationResult::failed(
                incidentId: $incidentId,
                violations: $violations,
                response: $response,
            );
        }

        // Проверка происхождения чисел — применяется ко ВСЕМ инструментам,
        // включая те, которых ещё не существует.
        //
        // Проверка ниже (isNumericalTool) идёт по списку имён и отвечает на
        // вопрос «воспроизвёл ли ответ данные инструмента». Она по построению
        // не покрывает новые инструменты: добавить инструмент и забыть про
        // список — обычное дело, и тогда проверка молча выключается.
        // Здесь задаётся обратный и более важный вопрос: «нет ли в ответе
        // чисел, которых в данных не было». Он не зависит от имени инструмента,
        // поэтому работает для любого будущего инструмента автоматически.
        $unsourced = $this->provenance->findUnsourced($response, $toolCalls, $userQuery);

        if ($unsourced !== []) {
            $violations[] = [
                'tool' => implode(', ', array_map(static fn (ToolCall $tc): string => $tc->name, $toolCalls)),
                'expected' => [],
                'actual' => $unsourced,
                'discrepancy' => 1.0,
                'severity' => 'HIGH',
                'reason' => 'Ответ содержит числа, отсутствующие в результатах инструментов: '
                    .implode(', ', $unsourced).'. Ответ заблокирован как возможная выдумка.',
            ];
        }

        // Extract all numbers from the response
        $extractedNumbers = $this->extractor->extractNumbers($response);

        // For each tool call with numerical results, verify the response contains correct values
        foreach ($toolCalls as $toolCall) {
            if (! $this->isNumericalTool($toolCall)) {
                continue;
            }

            $result = $toolCall->result;
            if ($result === null || ! is_array($result)) {
                continue;
            }

            // Extract expected numbers from tool result, EXCLUDING service/technical
            // numbers (dates, timestamps, limits, counts, ranks) that the LLM is
            // not expected to reproduce verbatim in its answer.
            $expectedNumbers = $this->extractor->extractSignificantNumbers($result);

            // If the tool returned no significant numbers (e.g. empty result set),
            // there is nothing to verify — pass.
            if (empty($expectedNumbers)) {
                continue;
            }

            // Compare extracted numbers with expected
            $comparisonResult = $this->comparator->compare(
                expected: $expectedNumbers,
                actual: $extractedNumbers,
                tolerance: config('verification.numeric_tolerance', 0.01),
            );

            if (! $comparisonResult->matches) {
                // Неполный пересказ подлогом не является. Ответ на вопрос
                // «самый дорогой товар» законно называет одну позицию из
                // шестидесяти четырёх и не повторяет служебный total_skus —
                // а блокировался именно за это, с severity HIGH.
                //
                // Достоверность держит проверка происхождения выше: она
                // смотрит в обратную сторону и спрашивает, нет ли в ответе
                // чисел, которых не было в данных. Опасно именно это, а не
                // умолчание о числе, которое пользователь и не спрашивал.
                $advisories[] = [
                    'tool' => $toolCall->name,
                    'not_repeated' => $comparisonResult->discrepancy,
                    'reason' => $comparisonResult->reason,
                ];
            }
        }

        if ($advisories !== []) {
            Log::info('Ответ пересказал лишь часть данных инструмента', [
                'user_id' => $user?->id,
                'advisories' => $advisories,
            ]);
        }

        $elapsedTime = microtime(true) - $startTime;

        if (empty($violations)) {
            $this->logger->logSuccess(
                response: $response,
                toolCalls: $toolCalls,
                user: $user,
                elapsedTimeMs: (int) ($elapsedTime * 1000),
            );

            // Record success metric
            PrometheusExporter::incrementCounter('verification_checks_total');
            PrometheusExporter::setGauge('verification_latency_ms', (int) ($elapsedTime * 1000));

            return DataVerificationResult::passed($response);
        }

        // CRITICAL: Log violations and block response
        $incidentId = $this->logger->logViolation(
            response: $response,
            toolCalls: $toolCalls,
            violations: $violations,
            user: $user,
            elapsedTimeMs: (int) ($elapsedTime * 1000),
        );

        // Record failure metrics
        PrometheusExporter::incrementCounter('verification_checks_total');
        PrometheusExporter::incrementCounter('verification_failures_total');

        // Count by severity
        foreach ($violations as $violation) {
            $severity = strtolower($violation['severity']);
            PrometheusExporter::incrementCounter("verification_{$severity}_severity");
        }

        PrometheusExporter::setGauge('verification_latency_ms', (int) ($elapsedTime * 1000));

        Log::critical('Data verification failed', [
            'incident_id' => $incidentId,
            'user_id' => $user?->id,
            'violation_count' => count($violations),
            'violations' => $violations,
            'timestamp' => now()->toIso8601String(),
        ]);

        return DataVerificationResult::failed(
            incidentId: $incidentId,
            violations: $violations,
            response: $response,
        );
    }

    /**
     * Обязан ли ответ воспроизвести цифры этого инструмента без искажений.
     *
     * Признак объявляет сам инструмент в своём определении. Раньше здесь был
     * список имён, и каждый новый инструмент, не дописанный в него, тихо
     * выпадал из проверки — дефект, который невозможно заметить по тестам
     * этого класса, потому что он проявляется только в проде.
     *
     * Неизвестный инструмент считается требующим проверки. Направление
     * умолчания здесь важнее самой логики: забытый инструмент должен
     * приводить к лишней строгости, а не к молчаливому отключению защиты.
     */
    private function isNumericalTool(ToolCall $toolCall): bool
    {
        $tool = $this->tools?->get($toolCall->name);

        if ($tool === null) {
            return true;
        }

        return $tool->definition()->returnsAuthoritativeNumbers;
    }

    /**
     * Calculate severity of discrepancy (0.0-1.0).
     * Discrepancy > 5% = HIGH, > 1% = MEDIUM, otherwise LOW.
     */
    private function calculateSeverity(float $discrepancy): string
    {
        if ($discrepancy > 0.05) {
            return 'HIGH';
        }
        if ($discrepancy > 0.01) {
            return 'MEDIUM';
        }

        return 'LOW';
    }
}
