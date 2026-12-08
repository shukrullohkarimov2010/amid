<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VerificationIncident Model
 *
 * Stores records of data verification failures for audit trail and debugging.
 * (ТЗ v2.1 Section 7.1, Requirement A8)
 */
class VerificationIncident extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'user_id',
        'response',
        'violations',
        'tool_calls',
        'severity',
        'elapsed_ms',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'violations' => 'json',
        'tool_calls' => 'json',
        'elapsed_ms' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get incidents by severity.
     */
    public static function bySeverity(string $severity)
    {
        return static::where('severity', $severity)->latest();
    }

    /**
     * Get unresolved incidents.
     */
    public static function unresolved()
    {
        return static::whereNull('resolved_at')->latest();
    }
}
