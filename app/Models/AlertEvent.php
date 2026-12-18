<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\AlertEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Событие правила: оно сработало (`triggered`) или проверить его не удалось (`unverified`).
 *
 * Значение есть только у сработавшего: у «не проверено» оно пустое, а не ноль. Письмо — отдельный след
 * (`mail_sent_at` либо `mail_error`): сбой почты событие в приложении не отменяет.
 *
 * @property int $id
 * @property int $rule_id
 * @property string $state
 * @property float|null $value
 * @property string $message
 * @property bool $data_stale
 * @property Carbon|null $data_last_date
 * @property Carbon $triggered_at
 * @property Carbon|null $read_at
 * @property Carbon|null $mail_sent_at
 * @property string|null $mail_error
 */
final class AlertEvent extends Model
{
    /** @use HasFactory<AlertEventFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['rule_id', 'state', 'value', 'message', 'data_stale', 'data_last_date', 'triggered_at', 'read_at', 'mail_sent_at', 'mail_error'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'float',
            'data_stale' => 'boolean',
            'data_last_date' => 'date',
            'triggered_at' => 'datetime',
            'read_at' => 'datetime',
            'mail_sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AlertRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'rule_id');
    }

    /**
     * События правил одного пользователя.
     *
     * @param  Builder<AlertEvent>  $query
     * @return Builder<AlertEvent>
     */
    public function scopeOfUser(Builder $query, User $user): Builder
    {
        return $query->whereHas('rule', fn (Builder $rule): Builder => $rule->where('user_id', $user->getKey()));
    }

    /**
     * @param  Builder<AlertEvent>  $query
     * @return Builder<AlertEvent>
     */
    public function scopeUnread(Builder $query): Builder
    {
        return $query->whereNull('read_at');
    }

    /**
     * Сколько непрочитанных у пользователя — число на колокольчике. Пока таблицы нет (миграция не выполнена),
     * страницы не должны падать: тогда 0.
     */
    public static function unreadCountFor(?User $user): int
    {
        if ($user === null) {
            return 0;
        }

        try {
            return self::query()->ofUser($user)->unread()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function isTriggered(): bool
    {
        return $this->state === 'triggered';
    }
}
