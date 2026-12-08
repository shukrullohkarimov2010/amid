<?php

declare(strict_types=1);

namespace App\Services\Verification;

/**
 * DTO for verification results.
 * Contains pass/fail status, incident ID, and violation details.
 */
final class DataVerificationResult
{
    private function __construct(
        public readonly bool $passed,
        public readonly ?string $incidentId = null,
        public readonly ?string $response = null,
        public readonly array $violations = [],
    ) {}

    public static function passed(string $response): self
    {
        return new self(
            passed: true,
            response: $response,
        );
    }

    public static function failed(
        string $incidentId,
        array $violations,
        string $response,
    ): self {
        return new self(
            passed: false,
            incidentId: $incidentId,
            response: $response,
            violations: $violations,
        );
    }

    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'incident_id' => $this->incidentId,
            'violations_count' => count($this->violations),
            'violations' => $this->violations,
        ];
    }
}
