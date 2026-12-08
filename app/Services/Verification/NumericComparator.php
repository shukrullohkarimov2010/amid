<?php

declare(strict_types=1);

namespace App\Services\Verification;

/**
 * Compares numerical values with tolerance for rounding.
 */
final class NumericComparator
{
    /**
     * Compare two sets of numbers.
     *
     * @param  array<float|int>  $expected  Numbers from tool result
     * @param  array<float|int>  $actual  Numbers from LLM response
     * @param  float  $tolerance  Acceptable relative difference (0.01 = 1%)
     */
    public function compare(
        array $expected,
        array $actual,
        float $tolerance = 0.01,
    ): NumericComparisonResult {
        // If no numbers to compare, pass
        if (empty($expected) && empty($actual)) {
            return NumericComparisonResult::match(0.0);
        }

        if (empty($actual)) {
            return NumericComparisonResult::match(0.0);
        }

        $expectedValues = array_values(array_map('floatval', $expected));
        $actualValues = array_values(array_map('floatval', $actual));

        // Check that every expected number is present in the actual response.
        // Extra numbers in the LLM response (e.g. from product names like
        // "400 мл" or warehouse codes like "S01") are allowed — they are
        // contextual, not data values that need verification.
        $unmatchedExpected = 0;

        foreach ($expectedValues as $expectedValue) {
            $found = false;
            foreach ($actualValues as $actualValue) {
                $difference = $expectedValue == 0.0
                    ? abs($actualValue)
                    : abs($actualValue - $expectedValue) / abs($expectedValue);

                if ($difference <= $tolerance) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                $unmatchedExpected++;
            }
        }

        $discrepancy = $unmatchedExpected / count($expectedValues);

        if ($unmatchedExpected === 0) {
            return NumericComparisonResult::match($discrepancy);
        }

        return NumericComparisonResult::noMatch(
            discrepancy: $discrepancy,
            reason: 'The response is missing expected numeric values from the tool result.',
        );
    }

    /**
     * Calculate relative discrepancy between two number sets.
     * Returns 0.0-1.0 where 0 = perfect match, 1.0 = completely different.
     */
    public function calculateDiscrepancy(array $expected, array $actual, float $tolerance = 0.01): float
    {
        $count = max(count($expected), count($actual));

        if ($count === 0) {
            return 0.0;
        }

        // If counts differ significantly, penalize
        $countMismatch = abs(count($expected) - count($actual)) / $count;

        // Compare each number
        $sum = 0.0;
        $compared = 0;

        for ($i = 0; $i < count($expected); $i++) {
            $exp = $expected[$i] ?? 0;
            $act = $actual[$i] ?? 0;

            if ($exp == 0 && $act == 0) {
                continue;
            }

            // Relative difference: |actual - expected| / |expected|
            if ($exp != 0) {
                $diff = abs($act - $exp) / abs($exp);
            } else {
                // If expected is 0 but actual is not, 100% discrepancy
                $diff = ($act != 0) ? 1.0 : 0.0;
            }

            $sum += min($diff, 1.0); // Cap at 1.0
            $compared++;
        }

        $avgDiscrepancy = $compared > 0 ? $sum / $compared : 1.0;

        // Combine count mismatch and value discrepancy
        return ($avgDiscrepancy + $countMismatch) / 2;
    }
}

/**
 * Result of numeric comparison.
 */
final class NumericComparisonResult implements \ArrayAccess
{
    private function __construct(
        public readonly bool $matches,
        public readonly float $discrepancy,
        public readonly ?string $reason = null,
    ) {}

    public static function match(float $discrepancy): self
    {
        return new self(matches: true, discrepancy: $discrepancy);
    }

    public static function noMatch(float $discrepancy, string $reason): self
    {
        return new self(matches: false, discrepancy: $discrepancy, reason: $reason);
    }

    public function offsetExists(mixed $offset): bool
    {
        return in_array($offset, ['matches', 'discrepancy', 'reason'], true);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return match ($offset) {
            'matches' => $this->matches,
            'discrepancy' => $this->discrepancy,
            'reason' => $this->reason,
            default => null,
        };
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('Comparison results are immutable.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('Comparison results are immutable.');
    }
}
