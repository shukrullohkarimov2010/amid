<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\AlertRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Правило оповещения: значение показателя, сравнённое с порогом по расписанию.
 *
 * Спецификация запроса (`spec`) — той же формы, что у виджета дашборда; выполняется тем же кодом, но по правам
 * ВЛАДЕЛЬЦА правила. Состояния: `ok`, `triggered`, `unverified` (проверить не удалось — это не «ок» и не «сработало»).
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<string, mixed> $spec
 * @property string $measure
 * @property string $operator
 * @property float $threshold
 * @property string $schedule_kind
 * @property string|null $schedule_time
 * @property list<string> $channels
 * @property bool $is_active
 * @property int $cooldown_minutes
 * @property Carbon|null $last_checked_at
 * @property string|null $last_state
 * @property string|null $last_known_state
 * @property float|null $last_value
 * @property string|null $last_error
 * @property Carbon|null $last_event_at
 */
final class AlertRule extends Model
{
    /** @use HasFactory<AlertRuleFactory> */
    use HasFactory;

    public const STATE_OK = 'ok';

    public const STATE_TRIGGERED = 'triggered';

    public const STATE_UNVERIFIED = 'unverified';

    public const CHANNEL_IN_APP = 'in_app';

    public const CHANNEL_MAIL = 'mail';

    public const OPERATORS = ['<', '<=', '>', '>=', '=', '!='];

    public const SCHEDULE_HOURLY = 'hourly';

    public const SCHEDULE_DAILY = 'daily';

    public const SCHEDULE_WEEKDAYS = 'weekdays';

    /** @var list<string> */
    protected $fillable = [
        'user_id', 'name', 'spec', 'measure', 'operator', 'threshold', 'schedule_kind', 'schedule_time', 'channels',
        'is_active', 'cooldown_minutes', 'last_checked_at', 'last_state', 'last_known_state', 'last_value', 'last_error', 'last_event_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'spec' => 'array',
            'threshold' => 'float',
            'channels' => 'array',
            'is_active' => 'boolean',
            'cooldown_minutes' => 'integer',
            'last_checked_at' => 'datetime',
            'last_value' => 'float',
            'last_event_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<AlertEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AlertEvent::class, 'rule_id')->orderByDesc('triggered_at')->orderByDesc('id');
    }

    public function sendsMail(): bool
    {
        return in_array(self::CHANNEL_MAIL, (array) $this->channels, true);
    }

    public function showsInApp(): bool
    {
        return in_array(self::CHANNEL_IN_APP, (array) $this->channels, true);
    }

    /**
     * Название состояния для страницы.
     */
    public function stateLabel(): string
    {
        return match ($this->last_state) {
            self::STATE_OK => 'Ок',
            self::STATE_TRIGGERED => 'Сработало',
            self::STATE_UNVERIFIED => 'Не проверено',
            default => 'Ещё не проверялось',
        };
    }
}
