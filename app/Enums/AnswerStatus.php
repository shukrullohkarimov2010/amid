<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Машинный статус ответа чата (контракт C1).
 *
 * Строковое значение уходит в `metadata.status` ответа и в SSE-событие `status`.
 * Поле `source` остаётся как есть для совместимости; статус его дополняет и
 * различает то, что раньше сливалось в `source = clarification`.
 */
enum AnswerStatus: string
{
    /** Ответ получен, данные есть. */
    case Ok = 'ok';

    case Partial = 'partial';

    /** Запрос выполнен, ответ — ноль/пусто по существу (нет продаж у товара в периоде). */
    case OkZero = 'ok_zero';

    /** В запрошенном срезе данных нет (период вне истории, нет такого объекта в периоде). */
    case NoData = 'no_data';

    /** Данных не хватает для вычисления (нет базы сравнения, нет расходов). */
    case InsufficientData = 'insufficient_data';

    /** Такого показателя или измерения в данных нет вообще. */
    case DataGap = 'data_gap';

    /** Нет доступа по роли, категориям или магазинам. */
    case Forbidden = 'forbidden';

    /** Источник недоступен: сеть, лимит, таймаут. */
    case SourceUnavailable = 'source_unavailable';

    /** Внутренняя ошибка. */
    case TechnicalError = 'technical_error';

    /** Вопрос допускает существенно разные трактовки. */
    case NeedsClarification = 'needs_clarification';

    /** Политика, посторонняя тема, запись. */
    case OutOfScope = 'out_of_scope';

    /**
     * Сбой на стороне системы, а не свойство данных: такой статус нельзя
     * оформлять текстом «данных нет».
     */
    public function isSystemFailure(): bool
    {
        return in_array($this, [self::SourceUnavailable, self::TechnicalError], true);
    }

    /**
     * Статус, при котором числа в ответе нет и быть не должно.
     */
    public function carriesNoNumbers(): bool
    {
        return in_array($this, [
            self::NoData,
            self::InsufficientData,
            self::DataGap,
            self::Forbidden,
            self::SourceUnavailable,
            self::TechnicalError,
            self::NeedsClarification,
            self::OutOfScope,
        ], true);
    }
}
