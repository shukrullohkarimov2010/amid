<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\User;
use App\Services\Monitoring\PrometheusExporter;
use Illuminate\Support\Facades\Log;

/**
 * Data Leak Prevention Layer (ТЗ v2.1 Section 7.3, Requirement C5)
 *
 * Checks that LLM responses do not contain sensitive data outside the user's access scope.
 * This is a non-LLM, deterministic filter that runs BEFORE sending response to user.
 *
 * Example:
 * - User has access to "Moscow" sales only
 * - If response mentions "St. Petersburg" numbers, it's blocked
 */
final class DataLeakPreventionLayer
{
    public function __construct(
        private readonly LeakDetector $detector,
        private readonly LeakLogger $logger,
    ) {}

    /**
     * Check response for leaked data.
     *
     * @param  string  $response  The LLM response to check
     * @param  User|null  $user  The user making the request
     * @param  array<string>  $accessibleScopes  Data scopes user can access
     * @return LeakCheckResult Result with pass/fail and detected leaks
     */
    public function check(
        string $response,
        ?User $user,
        array $accessibleScopes = [],
    ): LeakCheckResult {
        if ($user === null) {
            // No user = no data should be in response
            $sensitive = $this->detector->detectSensitiveData($response);
            if (! empty($sensitive)) {
                return LeakCheckResult::leaked('No authentication: sensitive data detected in response', $sensitive);
            }

            return LeakCheckResult::safe();
        }

        // Detect any sensitive data patterns in response
        $detected = $this->detector->detectSensitiveData($response);

        if (empty($detected)) {
            return LeakCheckResult::safe();
        }

        // Check if detected data is within user's accessible scopes
        $leaks = [];
        foreach ($detected as $item) {
            if (! $this->isAccessible($item, $user, $accessibleScopes)) {
                $leaks[] = $item;
            }
        }

        if (! empty($leaks)) {
            $incidentId = $this->logger->logLeakAttempt(
                response: $response,
                leaks: $leaks,
                user: $user,
            );

            // Record leak metric
            PrometheusExporter::incrementCounter('leak_detections_total');

            Log::alert('Data leak detected in response', [
                'incident_id' => $incidentId,
                'user_id' => $user->id,
                'leak_count' => count($leaks),
            ]);

            return LeakCheckResult::leaked("Unauthorized data detected (ID: {$incidentId})", $leaks);
        }

        return LeakCheckResult::safe();
    }

    /**
     * Check if a detected data item is accessible to the user.
     */
    private function isAccessible(array $item, User $user, array $accessibleScopes): bool
    {
        // Administrators are authorized for all scopes.
        if ($user->hasRole('admin')) {
            return true;
        }

        // Check data scope against user's accessible scopes
        $itemScope = $item['scope'] ?? null;

        if ($itemScope === null) {
            // Unknown scope = potentially dangerous, deny
            return false;
        }

        // If no accessible scopes specified, assume all restricted
        if (empty($accessibleScopes)) {
            return false;
        }

        return in_array($itemScope, $accessibleScopes, true);
    }
}

/**
 * Detects sensitive data patterns in text.
 */
final class LeakDetector
{
    /**
     * Detect sensitive data patterns.
     *
     * @return array<int, array<string, mixed>>
     */
    public function detectSensitiveData(string $text): array
    {
        $detected = [];

        // Pattern 1: Confidential markers
        if (preg_match_all('/\b(confidential|secret|private|restricted|internal)\b/iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $match) {
                $detected[] = [
                    'type' => 'confidential_marker',
                    'value' => $match[0],
                    'position' => $match[1],
                    'scope' => 'restricted',
                ];
            }
        }

        // Pattern 2: Employee/Client identifiers (ID, email patterns)
        if (preg_match_all('/\b(emp|emp_id|client|user)[-_]?(\d{3,8})\b/iu', $text, $matches)) {
            foreach ($matches[0] as $match) {
                $detected[] = [
                    'type' => 'identifier',
                    'value' => $match,
                    'scope' => 'restricted',
                ];
            }
        }

        // Pattern 3: Email addresses
        if (preg_match_all('/\b[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}\b/', $text, $matches)) {
            foreach ($matches[0] as $match) {
                $detected[] = [
                    'type' => 'email',
                    'value' => $match,
                    'scope' => 'personal',
                ];
            }
        }

        // Pattern 4: Phone numbers
        if (preg_match_all('/\b(\+7|8)?[\s-]?(\(\d{3}\)|\d{3})[\s-]?\d{3}[\s-]?\d{2}[\s-]?\d{2}\b/', $text, $matches)) {
            foreach ($matches[0] as $match) {
                $detected[] = [
                    'type' => 'phone',
                    'value' => $match,
                    'scope' => 'personal',
                ];
            }
        }

        // Pattern 5: Pasport/ID document numbers
        if (preg_match_all('/\b(passport|ID|Паспорт)\s*[:=]?\s*(\d{2}\s?\d{6}|\d{8,10})\b/iu', $text, $matches)) {
            foreach ($matches[0] as $match) {
                $detected[] = [
                    'type' => 'document_id',
                    'value' => $match,
                    'scope' => 'highly_sensitive',
                ];
            }
        }

        return $detected;
    }
}

/**
 * Logs detected data leaks.
 */
final class LeakLogger
{
    public function logLeakAttempt(string $response, array $leaks, User $user): string
    {
        $incidentId = bin2hex(random_bytes(16));

        Log::alert('Data leak detected - response blocked', [
            'incident_id' => $incidentId,
            'user_id' => $user->id,
            'leak_count' => count($leaks),
            'leaks' => array_map(fn ($l) => $l['type'], $leaks),
        ]);

        // Store in database for audit
        // TODO: Create DataLeakIncident model if needed for compliance

        return $incidentId;
    }
}

/**
 * Result of data leak check.
 */
final class LeakCheckResult
{
    private function __construct(
        public readonly bool $safe,
        public readonly ?string $reason = null,
        public readonly array $leaks = [],
    ) {}

    public static function safe(): self
    {
        return new self(safe: true);
    }

    public static function leaked(string $reason, array $leaks): self
    {
        return new self(safe: false, reason: $reason, leaks: $leaks);
    }

    public function toArray(): array
    {
        return [
            'safe' => $this->safe,
            'reason' => $this->reason,
            'leak_count' => count($this->leaks),
        ];
    }
}
