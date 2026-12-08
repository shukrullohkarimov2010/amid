<?php

namespace Tests\Unit\Services\Verification;

use App\Services\Verification\NumericComparator;
use PHPUnit\Framework\TestCase;

class NumericComparatorTest extends TestCase
{
    private NumericComparator $comparator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->comparator = new NumericComparator;
    }

    public function test_perfect_match_returns_zero_discrepancy(): void
    {
        $expected = [100.0, 200.0, 300.0];
        $actual = [100.0, 200.0, 300.0];

        $result = $this->comparator->compare($expected, $actual, 0.01);

        $this->assertTrue($result['matches']);
        $this->assertEquals(0.0, $result['discrepancy']);
    }

    public function test_within_tolerance_passes(): void
    {
        $expected = [100.0];
        $actual = [100.5]; // 0.5% difference

        $result = $this->comparator->compare($expected, $actual, 0.01); // 1% tolerance

        $this->assertTrue($result['matches']);
    }

    public function test_exceeds_tolerance_fails(): void
    {
        $expected = [100.0];
        $actual = [102.0]; // 2% difference

        $result = $this->comparator->compare($expected, $actual, 0.01); // 1% tolerance

        $this->assertFalse($result['matches']);
    }

    public function test_different_counts_fails(): void
    {
        $expected = [100.0, 200.0];
        $actual = [100.0];

        $result = $this->comparator->compare($expected, $actual, 0.01);

        $this->assertFalse($result['matches']);
    }

    public function test_extra_numbers_in_actual_passes(): void
    {
        // LLM response may include contextual numbers from product names
        // (e.g. "400 мл") or warehouse codes (e.g. "S01") that are not
        // part of the tool result's significant numbers.
        $expected = [66.0, 59.0, 39.9, 253.0, 233.0];
        $actual = [1.0, 1.0, 400.0, 1.0, 66.0, 59.0, 39.9, 2.0, 253.0, 233.0];

        $result = $this->comparator->compare($expected, $actual, 0.01);

        $this->assertTrue($result['matches']);
    }

    public function test_calculates_discrepancy_correctly(): void
    {
        $expected = [100.0];
        $actual = [110.0]; // 10% difference

        $discrepancy = $this->comparator->calculateDiscrepancy($expected, $actual);

        $this->assertGreaterThan(0.0, $discrepancy);
        $this->assertLessThanOrEqual(1.0, $discrepancy);
    }

    public function test_empty_arrays_match(): void
    {
        $result = $this->comparator->compare([], [], 0.01);

        $this->assertTrue($result['matches']);
    }

    public function test_handles_zero_values(): void
    {
        $expected = [0.0, 100.0];
        $actual = [0.0, 100.0];

        $result = $this->comparator->compare($expected, $actual, 0.01);

        $this->assertTrue($result['matches']);
    }
}
