<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DatabaseAccessStatus;
use Database\Factories\DatabaseAccessRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Запрос сотрудника на подключение базы данных.
 *
 * Пароля у запроса нет и быть не может: логин и пароль вводит администратор
 * при согласовании, и они сразу уходят в настройки 1С в зашифрованном виде.
 *
 * @property int $id
 * @property int $requester_id
 * @property string $db_driver
 * @property string $host
 * @property int $port
 * @property string $database
 * @property string|null $purpose
 * @property DatabaseAccessStatus $status
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_comment
 * @property Carbon|null $requester_seen_at
 * @property int|null $one_c_setting_id
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class DatabaseAccessRequest extends Model
{
    /** @use HasFactory<DatabaseAccessRequestFactory> */
    use HasFactory;

    /** Сколько дней запрос ждёт решения. */
    public const LIFETIME_DAYS = 14;

    protected $fillable = [
        'requester_id',
        'db_driver',
        'host',
        'port',
        'database',
        'purpose',
        'status',
        'decided_by',
        'decided_at',
        'decision_comment',
        'requester_seen_at',
        'one_c_setting_id',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => DatabaseAccessStatus::class,
            'port' => 'integer',
            'decided_at' => 'datetime',
            'requester_seen_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, DatabaseAccessRequest> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /** @return BelongsTo<User, DatabaseAccessRequest> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === DatabaseAccessStatus::Pending;
    }

    /** Ждёт решения, но срок вышел — запись ещё не успели пометить истёкшей. */
    public function isOverdue(): bool
    {
        return $this->isPending() && $this->expires_at->isPast();
    }

    /** Пометить этот запрос истёкшим, если он ждал решения дольше срока. */
    public function expireIfOverdue(): void
    {
        if ($this->isOverdue()) {
            $this->forceFill(['status' => DatabaseAccessStatus::Expired])->saveQuietly();
        }
    }

    /**
     * Число для значка в шапке: что требует внимания этого пользователя.
     *
     * Администратору — ждущие решения запросы. Остальным — ответы на их запросы
     * (согласован, отклонён, отозван), которые они ещё не открывали. Один COUNT
     * на запрос страницы: результат запоминается в атрибутах запроса.
     */
    public static function badgeCountFor(?User $user): int
    {
        if ($user === null) {
            return 0;
        }

        $attributes = request()->attributes;
        $key = 'db_access_badge_count_'.$user->getKey();

        if ($attributes->has($key)) {
            return (int) $attributes->get($key);
        }

        try {
            $count = $user->hasRole('admin')
                ? self::query()->awaitingDecision()->count()
                : self::query()
                    ->requestedBy($user)
                    ->whereIn('status', [
                        DatabaseAccessStatus::Approved->value,
                        DatabaseAccessStatus::Rejected->value,
                        DatabaseAccessStatus::Revoked->value,
                    ])
                    ->whereNull('requester_seen_at')
                    ->count();
        } catch (QueryException) {
            // Таблицы ещё нет (миграция не применена): значок не должен ронять страницу.
            $count = 0;
        }

        $attributes->set($key, $count);

        return $count;
    }

    /**
     * Ждущие решения и не просроченные.
     *
     * @param  Builder<DatabaseAccessRequest>  $query
     * @return Builder<DatabaseAccessRequest>
     */
    public function scopeAwaitingDecision(Builder $query): Builder
    {
        return $query
            ->where('status', DatabaseAccessStatus::Pending->value)
            ->where('expires_at', '>', now());
    }

    /**
     * Запросы этого пользователя.
     *
     * @param  Builder<DatabaseAccessRequest>  $query
     * @return Builder<DatabaseAccessRequest>
     */
    public function scopeRequestedBy(Builder $query, User $user): Builder
    {
        return $query->where('requester_id', $user->getKey());
    }

    /**
     * Пометить истёкшими все ждущие запросы, у которых вышел срок.
     *
     * Вызывается при чтении страниц и по расписанию: статус в таблице
     * остаётся честным, и фильтры, счётчики и значок не считают
     * просроченное живым.
     */
    public static function expireOverdue(): int
    {
        return self::query()
            ->where('status', DatabaseAccessStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->update([
                'status' => DatabaseAccessStatus::Expired->value,
                'updated_at' => now(),
            ]);
    }
}
