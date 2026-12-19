<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ScheduledReportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Отчёт по расписанию: запрос выполняется под правами владельца, результат уходит ему в приложение и/или на почту.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property array<string, mixed> $spec
 * @property string $frequency
 * @property string $run_time
 * @property int|null $weekday
 * @property int|null $month_day
 * @property list<string> $channels
 * @property bool $is_active
 * @property Carbon|null $last_run_at
 * @property Carbon|null $created_at
 */
final class ScheduledReport extends Model
{
    /** @use HasFactory<ScheduledReportFactory> */
    use HasFactory;

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    /** @var list<string> */
    protected $fillable = ['user_id', 'name', 'spec', 'frequency', 'run_time', 'weekday', 'month_day', 'channels', 'is_active', 'last_run_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'spec' => 'array',
            'weekday' => 'integer',
            'month_day' => 'integer',
            'channels' => 'array',
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<ScheduledReportRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ScheduledReportRun::class, 'report_id')->orderByDesc('ran_at')->orderByDesc('id');
    }

    public function showsInApp(): bool
    {
        return in_array(AlertRule::CHANNEL_IN_APP, (array) $this->channels, true);
    }

    public function sendsMail(): bool
    {
        return in_array(AlertRule::CHANNEL_MAIL, (array) $this->channels, true);
    }
}
