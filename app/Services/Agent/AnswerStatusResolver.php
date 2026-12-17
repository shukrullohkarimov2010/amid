<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;
use App\Enums\AnswerStatus;

/**
 * Определяет машинный статус ответа (контракт C1) по тому, чем закончился вопрос.
 *
 * Статус выводится из кодов результатов инструментов, а не из текста: тексты
 * переписываются и переводятся, коды объявляет инструмент. Главное правило
 * контракта: сбой системы никогда не оформляется как «данных нет».
 */
final class AnswerStatusResolver
{
    /**
     * Коды результата инструмента (`code`) и статус, который им соответствует.
     *
     * @var array<string, AnswerStatus>
     */
    private const CODE_STATUS = [
        'data_source_unavailable' => AnswerStatus::SourceUnavailable,
        'source_unavailable' => AnswerStatus::SourceUnavailable,
        'data_source_timeout' => AnswerStatus::SourceUnavailable,
        'tool_failed' => AnswerStatus::TechnicalError,
        'access_denied' => AnswerStatus::Forbidden,
        'clarification_needed' => AnswerStatus::NeedsClarification,
        'baskets_unavailable' => AnswerStatus::InsufficientData,
        'forbidden' => AnswerStatus::Forbidden,
        'category_scope' => AnswerStatus::Forbidden,
        'no_categories' => AnswerStatus::Forbidden,
        'invalid_query' => AnswerStatus::NeedsClarification,
        'wrong_source' => AnswerStatus::NeedsClarification,
    ];

    /**
     * Причины сбоя источника (контракт C3, `DataSourceUnavailableException::reason()`).
     *
     * @var array<string, AnswerStatus>
     */
    private const REASON_STATUS = [
        'schema_missing' => AnswerStatus::DataGap,
        'not_defined' => AnswerStatus::DataGap,
        'limit_exceeded' => AnswerStatus::SourceUnavailable,
        'memory' => AnswerStatus::SourceUnavailable,
        'timeout' => AnswerStatus::SourceUnavailable,
        'network' => AnswerStatus::SourceUnavailable,
        'syntax' => AnswerStatus::TechnicalError,
        'unknown' => AnswerStatus::TechnicalError,
        'forbidden_scope' => AnswerStatus::Forbidden,
        'entity_not_found' => AnswerStatus::NoData,
        'no_rows_in_period' => AnswerStatus::NoData,
        'history_too_short' => AnswerStatus::InsufficientData,
        'zero_value' => AnswerStatus::OkZero,
    ];

    /**
     * Статус по значению `source` ответа, когда больше ничего не известно.
     */
    public static function forSource(string $source): AnswerStatus
    {
        return match ($source) {
            'policy' => AnswerStatus::OutOfScope,
            'error' => AnswerStatus::TechnicalError,
            'clarification' => AnswerStatus::NeedsClarification,
            default => AnswerStatus::Ok,
        };
    }

    /**
     * Статус одного результата инструмента; `null`, если результат ни о чём не говорит.
     *
     * @param  array<string, mixed>|null  $result
     */
    public static function forResult(?array $result): ?AnswerStatus
    {
        if ($result === null) {
            return null;
        }

        $reason = $result['reason'] ?? null;

        if (($result['success'] ?? true) === false) {
            $code = $result['code'] ?? null;

            if (is_string($reason) && isset(self::REASON_STATUS[$reason])) {
                return self::REASON_STATUS[$reason];
            }

            return is_string($code) ? (self::CODE_STATUS[$code] ?? AnswerStatus::TechnicalError) : AnswerStatus::TechnicalError;
        }

        $declared = $result['provenance']['status'] ?? $result['data']['status'] ?? null;

        if (is_string($declared) && AnswerStatus::tryFrom($declared) !== null) {
            return AnswerStatus::from($declared);
        }

        if (($result['data']['no_data_for_period'] ?? false) === true) {
            return AnswerStatus::NoData;
        }

        $emptyReason = $result['provenance']['empty_reason'] ?? $result['empty_reason'] ?? null;

        if (is_string($emptyReason) && isset(self::REASON_STATUS[$emptyReason])) {
            return self::REASON_STATUS[$emptyReason];
        }

        return null;
    }

    /**
     * Статус ответа, у которого есть результаты инструментов.
     *
     * Сбой системы в единственном результате важнее остальных; пустые результаты
     * дают «нет данных», только если ни один не вернул строк.
     *
     * @param  array<int, ToolCall>  $calls
     */
    public static function forToolCalls(array $calls): AnswerStatus
    {
        $withRows = 0;
        $empty = 0;
        $failed = [];
        $declaredEmpty = null;

        foreach ($calls as $call) {
            if (! is_array($call->result)) {
                continue;
            }

            $status = self::forResult($call->result);

            if (($call->result['success'] ?? true) === false) {
                $failed[] = $call;

                continue;
            }

            if ($status !== null && $status !== AnswerStatus::Ok) {
                if ($status->isSystemFailure() || $status === AnswerStatus::Forbidden) {
                    return $status;
                }
                $declaredEmpty ??= $status;
                $empty++;

                continue;
            }

            $count = $call->result['data']['row_count'] ?? $call->result['row_count'] ?? null;
            if (is_numeric($count) && (int) $count === 0) {
                $declaredEmpty ??= AnswerStatus::NoData;
                $empty++;

                continue;
            }

            $withRows++;
        }

        if ($withRows === 0 && $failed !== []) {
            return self::forFailedPlans([], $failed);
        }

        return $withRows === 0 && $empty > 0 ? ($declaredEmpty ?? AnswerStatus::NoData) : AnswerStatus::Ok;
    }

    /**
     * Статус ответа, который приложение составило само, потому что планы не дали результата.
     *
     * Повторяет выбор текста в `AgentService::noAnswerText`: отказ источника, сбой и
     * «не понял вопрос» различаются кодами, а не словами.
     *
     * @param  array<int, ToolCall>  $history  вызовы, давшие результат
     * @param  array<int, ToolCall>  $failedPlanned  планы, которые источник не выполнил
     */
    public static function forFailedPlans(array $history, array $failedPlanned): AnswerStatus
    {
        $statuses = [];

        foreach ([...$history, ...$failedPlanned] as $call) {
            if (! is_array($call->result) || ($call->result['success'] ?? true) !== false) {
                continue;
            }

            $status = self::forResult($call->result);

            if ($status !== null) {
                $statuses[] = $status;
            }
        }

        foreach ([AnswerStatus::SourceUnavailable, AnswerStatus::TechnicalError, AnswerStatus::Forbidden, AnswerStatus::DataGap, AnswerStatus::InsufficientData] as $priority) {
            if (in_array($priority, $statuses, true)) {
                return $priority;
            }
        }

        return AnswerStatus::NeedsClarification;
    }
}
