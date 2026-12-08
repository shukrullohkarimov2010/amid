<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\ChatJob;
use App\Services\Agent\AgentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class ProcessChatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly ChatJob $chatJob,
    ) {}

    public function handle(AgentService $agent): void
    {
        $this->chatJob->update([
            'status' => 'processing',
            'started_at' => now(),
        ]);

        try {
            $response = $agent->processQuery(
                query: $this->chatJob->query,
                user: $this->chatJob->user,
            );

            $this->chatJob->update([
                'response' => $response->content,
                'metadata' => $response->metadata,
                'status' => 'completed',
                'execution_time_ms' => $response->executionTimeMs,
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Chat job failed', [
                'job_id' => $this->chatJob->id,
                'error' => $e->getMessage(),
            ]);

            $this->chatJob->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);
        }
    }
}
