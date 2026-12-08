<?php

namespace App\Http\Controllers\Api;

use App\Services\Monitoring\PrometheusExporter;
use Illuminate\Http\Response;

class MetricsController
{
    /**
     * Export Prometheus metrics
     *
     * This endpoint is internal-only and should be restricted to monitoring systems
     * Typically accessed by: Prometheus scraper, monitoring dashboards
     */
    public function __invoke(): Response
    {
        $exporter = new PrometheusExporter;

        return response($exporter->export())
            ->header('Content-Type', 'text/plain; charset=UTF-8')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
