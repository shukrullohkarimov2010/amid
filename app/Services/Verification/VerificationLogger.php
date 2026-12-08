<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Models\User;
use App\Models\VerificationIncident;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;

/**
 * Logs verification incidents for audit trail.
 * Stores detailed information about verification failures for debugging and compliance.
 */
final class VerificationLogger
{
    /**
     * Log successful verification.
     */
    public function logSuccess(
        string $response,
        array $toolCalls,
        ?User $user,
        int $elapsedTimeMs,
    ): void {
        Log::info('Data verification passed', [
            'user_id' => $user?->id,
            'tool_calls_count' => count($toolCalls),
            'response_length' => strlen($response),
            'elapsed_ms' => $elapsedTimeMs,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Log verification violation and create incident record.
     *
     * @return string The incident ID
     */
    public function logViolation(
        string $response,
        array $toolCalls,
        array $violations,
        ?User $user,
        int $elapsedTimeMs,
    ): string {
        $incidentId = Uuid::uuid4()->toString();

        // Store incident in database for audit trail
        VerificationIncident::create([
            'id' => $incidentId,
            'user_id' => $user?->id,
            'response' => $response,
            'violations' => json_encode($violations, JSON_UNESCAPED_UNICODE),
            'tool_calls' => json_encode(
                array_map(fn ($tc) => [
                    'name' => $tc->name,
                    'result' => $tc->result,
                ], $toolCalls),
                JSON_UNESCAPED_UNICODE
            ),
            'severity' => $this->calculateMaxSeverity($violations),
            'elapsed_ms' => $elapsedTimeMs,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        // Alert
        Log::alert('Data verification FAILED', [
            'incident_id' => $incidentId,
            'user_id' => $user?->id,
            'violation_count' => count($violations),
            'max_severity' => $this->calculateMaxSeverity($violations),
            'timestamp' => now()->toIso8601String(),
        ]);

        return $incidentId;
    }

    /**
     * Get the maximum severity from violations.
     */
    private function calculateMaxSeverity(array $violations): string
    {
        $severities = array_map(fn ($v) => $v['severity'] ?? 'LOW', $violations);
        $severityOrder = ['HIGH' => 2, 'MEDIUM' => 1, 'LOW' => 0];

        return array_reduce($severities, function ($max, $current) use ($severityOrder) {
            return ($severityOrder[$current] ?? 0) > ($severityOrder[$max] ?? 0) ? $current : $max;
        }, 'LOW');
    }
}
