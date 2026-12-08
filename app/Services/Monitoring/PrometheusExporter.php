<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\Cache;

/**
 * Prometheus metrics exporter
 *
 * Exposes metrics in Prometheus text format
 * Usage: Available at /metrics endpoint (internal only)
 */
class PrometheusExporter
{
    private array $metrics = [];

    public function __construct()
    {
        $this->loadMetrics();
    }

    /**
     * Load all metrics from cache
     */
    private function loadMetrics(): void
    {
        // Counters
        $this->metrics['verification_checks_total'] = Cache::get('metric:verification_checks_total', 0);
        $this->metrics['verification_failures_total'] = Cache::get('metric:verification_failures_total', 0);
        $this->metrics['leak_detections_total'] = Cache::get('metric:leak_detections_total', 0);
        $this->metrics['queries_total'] = Cache::get('metric:queries_total', 0);
        $this->metrics['cache_hits_total'] = Cache::get('metric:cache_hits_total', 0);
        $this->metrics['cache_misses_total'] = Cache::get('metric:cache_misses_total', 0);

        // Gauges
        $this->metrics['verification_latency_ms'] = Cache::get('metric:verification_latency_ms', 0);
        $this->metrics['llm_latency_ms'] = Cache::get('metric:llm_latency_ms', 0);
        $this->metrics['active_connections'] = Cache::get('metric:active_connections', 0);

        // Verification failure breakdown
        $this->metrics['verification_high_severity'] = Cache::get('metric:verification_high_severity', 0);
        $this->metrics['verification_medium_severity'] = Cache::get('metric:verification_medium_severity', 0);
        $this->metrics['verification_low_severity'] = Cache::get('metric:verification_low_severity', 0);
    }

    /**
     * Export metrics in Prometheus text format
     */
    public function export(): string
    {
        $output = "# HELP verification_checks_total Total verification checks performed\n";
        $output .= "# TYPE verification_checks_total counter\n";
        $output .= "verification_checks_total {$this->metrics['verification_checks_total']}\n\n";

        $output .= "# HELP verification_failures_total Total verification failures\n";
        $output .= "# TYPE verification_failures_total counter\n";
        $output .= "verification_failures_total {$this->metrics['verification_failures_total']}\n\n";

        $output .= "# HELP verification_failure_severity Verification failures by severity\n";
        $output .= "# TYPE verification_failure_severity gauge\n";
        $output .= "verification_failure_severity{severity=\"high\"} {$this->metrics['verification_high_severity']}\n";
        $output .= "verification_failure_severity{severity=\"medium\"} {$this->metrics['verification_medium_severity']}\n";
        $output .= "verification_failure_severity{severity=\"low\"} {$this->metrics['verification_low_severity']}\n\n";

        $output .= "# HELP leak_detections_total Total data leaks detected\n";
        $output .= "# TYPE leak_detections_total counter\n";
        $output .= "leak_detections_total {$this->metrics['leak_detections_total']}\n\n";

        $output .= "# HELP queries_total Total queries processed\n";
        $output .= "# TYPE queries_total counter\n";
        $output .= "queries_total {$this->metrics['queries_total']}\n\n";

        $output .= "# HELP cache_hits_total Total cache hits\n";
        $output .= "# TYPE cache_hits_total counter\n";
        $output .= "cache_hits_total {$this->metrics['cache_hits_total']}\n\n";

        $output .= "# HELP cache_misses_total Total cache misses\n";
        $output .= "# TYPE cache_misses_total counter\n";
        $output .= "cache_misses_total {$this->metrics['cache_misses_total']}\n\n";

        $output .= "# HELP verification_latency_ms Average verification latency in milliseconds\n";
        $output .= "# TYPE verification_latency_ms gauge\n";
        $output .= "verification_latency_ms {$this->metrics['verification_latency_ms']}\n\n";

        $output .= "# HELP llm_latency_ms Average LLM inference latency in milliseconds\n";
        $output .= "# TYPE llm_latency_ms gauge\n";
        $output .= "llm_latency_ms {$this->metrics['llm_latency_ms']}\n\n";

        $output .= "# HELP active_connections Current number of active connections\n";
        $output .= "# TYPE active_connections gauge\n";
        $output .= "active_connections {$this->metrics['active_connections']}\n\n";

        $output .= "# HELP cache_hit_ratio Cache hit ratio (0.0-1.0)\n";
        $output .= "# TYPE cache_hit_ratio gauge\n";
        $total = $this->metrics['cache_hits_total'] + $this->metrics['cache_misses_total'];
        $ratio = $total > 0 ? $this->metrics['cache_hits_total'] / $total : 0;
        $output .= "cache_hit_ratio $ratio\n\n";

        return $output;
    }

    /**
     * Increment counter metric
     */
    public static function incrementCounter(string $metric, int $amount = 1): void
    {
        $current = Cache::get("metric:$metric", 0);
        Cache::forever("metric:$metric", $current + $amount);
    }

    /**
     * Set gauge metric
     */
    public static function setGauge(string $metric, float $value): void
    {
        Cache::forever("metric:$metric", $value);
    }

    /**
     * Get metric value
     */
    public static function getMetric(string $metric): int|float
    {
        return Cache::get("metric:$metric", 0);
    }
}
