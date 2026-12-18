<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledReportRun>
 */
class ScheduledReportRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_id' => ScheduledReport::factory(),
            'ran_at' => now(),
            'status' => ScheduledReportRun::STATUS_OK,
            'rows_count' => 3,
            'result' => null,
            'mail_sent_at' => null,
            'mail_error' => null,
            'error' => null,
        ];
    }
}
