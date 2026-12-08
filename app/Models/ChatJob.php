<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ChatJobFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property int|null $conversation_id
 * @property string $query
 * @property string|null $response
 * @property array<string, mixed>|null $metadata
 * @property string $status
 * @property string|null $error_message
 * @property int $position
 * @property int|null $execution_time_ms
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ChatJob extends Model
{
    /** @use HasFactory<ChatJobFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'conversation_id',
        'query',
        'response',
        'metadata',
        'status',
        'error_message',
        'position',
        'execution_time_ms',
        'ip_address',
        'user_agent',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
