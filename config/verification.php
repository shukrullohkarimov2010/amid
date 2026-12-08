<?php

/**
 * Data Verification Configuration
 * (ТЗ v2.1 Section 7.1 - Requirements A7/A8)
 */
return [
    /**
     * Tolerance for numeric comparisons.
     * Example: 0.01 = 1% tolerance
     * If discrepancy between expected and actual > tolerance, response is blocked
     */
    'numeric_tolerance' => (float) env('VERIFICATION_NUMERIC_TOLERANCE', 0.01),

    /**
     * Tools that produce numerical output requiring verification
     */
    'numerical_tools' => [
        'get_sales_analytics',
        'get_inventory',
        'search_nomenclature',
    ],

    /**
     * Enable/disable verification layer
     */
    'enabled' => env('VERIFICATION_ENABLED', true),

    /**
     * Severity threshold for automatic alerts
     * Values: 'LOW', 'MEDIUM', 'HIGH'
     * Incidents at or above this threshold trigger alerts
     */
    'alert_threshold' => env('VERIFICATION_ALERT_THRESHOLD', 'MEDIUM'),

    /**
     * Retention period for incident logs (days)
     */
    'incident_retention_days' => (int) env('VERIFICATION_INCIDENT_RETENTION', 90),
];
