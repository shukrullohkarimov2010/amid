<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ScheduledReportRunFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Один запуск отчёта: статус, число строк, таблица для показа и след письма.
 *
 * @property int $id
 * @property int $report_id
 * @property Carbon $ran_at
 * @property string $status
 * @property int|null $rows_count
 * @property array<string, mixed>|null $result
 * @property Carbon|null $mail_sent_at
 * @property string|null $mail_error
 * @property string|null $error
 * @property bool $notify запуск по расписанию, о котором сказано владельцу на колокольчике
 * @property Carbon|null $read_at когда владелец увидел уведомление
 */
final class ScheduledReportRun extends Model
{
    /** @use HasFactory<ScheduledReportRunFactory> */
    use HasFactory;

    public const STATUS_OK = 'ok';

    public const STATUS_EMPTY = 'empty';

    public const STATUS_FORBIDDEN = 'forbidden';

    public const STATUS_UNVERIFIED = 'unverified';

    /** @var list<string> */
    protected $fillable = ['report_id', 'ran_at', 'status', 'rows_count', 'result', 'mail_sent_at', 'mail_error', 'error', 'notify', 'read_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ran_at' => 'datetime',
            'rows_count' => 'integer',
            'result' => 'array',
            'mail_sent_at' => 'datetime',
            'notify' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ScheduledReport, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(ScheduledReport::class, 'report_id');
    }

    /**
     * Запуски отчётов одного пользователя.
     *
     * @param  Builder<ScheduledReportRun>  $query
     * @return Builder<ScheduledReportRun>
     */
    public function scopeOfUser(Builder $query, User $user): Builder
    {
        return $query->whereHas('report', fn (Builder $report): Builder => $report->where('user_id', $user->getKey()));
    }

    /**
     * Название статуса для страницы.
     */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_OK => 'Готово',
            self::STATUS_EMPTY => 'Строк за период нет',
            self::STATUS_FORBIDDEN => 'Данные не открыты',
            default => 'Проверить не удалось',
        };
    }
}
