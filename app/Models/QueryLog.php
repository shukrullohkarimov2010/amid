<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $query
 * @property string $response
 * @property string $source
 * @property int $execution_time_ms
 * @property array<string, mixed> $metadata
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $created_at
 */
class QueryLog extends Model
{
    protected $fillable = [
        'user_id',
        'query',
        'response',
        'source',
        'execution_time_ms',
        'metadata',
        'ip_address',
        'user_agent',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'execution_time_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public $timestamps = false;

    /**
     * Автор вопроса; null, если пользователь удалён.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
