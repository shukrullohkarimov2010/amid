<?php

declare(strict_types=1);

namespace App\Enums;

enum DatabaseAccessStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Revoked = 'revoked';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Ожидает решения',
            self::Approved => 'Подключено',
            self::Rejected => 'Отклонён',
            self::Cancelled => 'Отменён',
            self::Revoked => 'Отозвано',
            self::Expired => 'Срок истёк',
        };
    }

    /** Тон бейджа: warning, success, danger или neutral. */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Approved => 'success',
            self::Rejected => 'danger',
            self::Cancelled, self::Revoked, self::Expired => 'neutral',
        };
    }

    /** Ответ администратора: тот, о котором запросивший узнаёт из значка. */
    public function isAnswer(): bool
    {
        return in_array($this, [self::Approved, self::Rejected, self::Revoked], true);
    }
}
