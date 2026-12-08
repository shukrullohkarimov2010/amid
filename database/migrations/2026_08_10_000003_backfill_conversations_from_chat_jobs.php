<?php

use App\Models\Conversation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bring pre-conversation history into the new sidebar.
 *
 * Before conversations existed, every request was one standalone chat_jobs row
 * and the sidebar listed each of them as its own chat. That is exactly how they
 * are restored here: one conversation per completed job, holding the question
 * and the answer. No grouping is invented — nothing in the old data records
 * which requests belonged to the same thread.
 *
 * Safe to re-run: a job that already points at a conversation is skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        $legacyJobs = DB::table('chat_jobs')
            ->where('status', 'completed')
            ->whereNotNull('response')
            // Already migrated, or written by the current flow.
            ->whereNull('conversation_id')
            // A conversation needs an owner, and the owner must still exist.
            ->whereNotNull('user_id')
            ->whereIn('user_id', DB::table('users')->select('id'))
            ->orderBy('id')
            ->get();

        foreach ($legacyJobs as $job) {
            DB::transaction(function () use ($job): void {
                $askedAt = $job->created_at ?? now();
                $answeredAt = $job->completed_at ?? $askedAt;

                $conversationId = DB::table('conversations')->insertGetId([
                    'user_id' => $job->user_id,
                    'title' => Conversation::titleFrom($job->query),
                    'last_message_at' => $answeredAt,
                    'created_at' => $askedAt,
                    'updated_at' => $answeredAt,
                ]);

                DB::table('chat_messages')->insert([
                    [
                        'conversation_id' => $conversationId,
                        'user_id' => $job->user_id,
                        'role' => 'user',
                        'content' => $job->query,
                        'meta' => null,
                        'ip_address' => $job->ip_address,
                        'user_agent' => $job->user_agent,
                        'created_at' => $askedAt,
                        'updated_at' => $askedAt,
                    ],
                    [
                        'conversation_id' => $conversationId,
                        'user_id' => $job->user_id,
                        'role' => 'assistant',
                        'content' => $job->response,
                        'meta' => $job->metadata,
                        'ip_address' => null,
                        'user_agent' => null,
                        'created_at' => $answeredAt,
                        'updated_at' => $answeredAt,
                    ],
                ]);

                // Marks the job as migrated, which is what makes a re-run a no-op.
                DB::table('chat_jobs')->where('id', $job->id)->update([
                    'conversation_id' => $conversationId,
                ]);
            });
        }
    }

    public function down(): void
    {
        // Intentionally not reversed. The backfilled conversations are
        // indistinguishable from ones the user has since worked in — deleting
        // them on a rollback would destroy live chat history to undo a copy.
        // The originals in chat_jobs were never modified beyond the link column,
        // which the previous migration drops if the schema is rolled back.
    }
};
