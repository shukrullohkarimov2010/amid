<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatJob;
use App\Services\Agent\AgentService;
use App\Services\Agent\LanguageDetector;
use App\Services\Agent\VerifiedLine;
use App\Services\Authorization\AccessibleScopes;
use App\Services\Security\DataLeakPreventionLayer;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class ChatJobController extends Controller
{
    public function __construct() {}

    public function store(
        Request $request,
        AgentService $agent,
        DataVerificationLayer $verifier,
        DataLeakPreventionLayer $leakPrevention,
        AccessibleScopes $scopes,
        VerifiedLine $verifiedLine,
    ): JsonResponse {
        $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:4000'],
        ]);

        $user = $request->user();

        $job = ChatJob::create([
            'user_id' => $user?->id,
            'query' => $request->input('query'),
            'status' => 'queued',
            'position' => 0,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        try {
            $response = $agent->processQuery(
                query: $job->query,
                user: $job->user,
            );

            // Те же два рубежа, что и у /chat/ask и потока: сверка чисел с данными инструментов и защита от
            // утечки. Этот вход их пропускал — ответ уходил клиенту прямо из модели.
            $verification = $verifier->verify(
                response: $response->content,
                toolCalls: $response->metadata['tool_calls'] ?? [],
                user: $user,
                userQuery: $job->query,
            );

            $leakCheck = $verification->passed
                ? $leakPrevention->check(response: $response->content, user: $user, accessibleScopes: $user ? $scopes->for($user) : [])
                : null;

            if (! $verification->passed || ! $leakCheck?->safe) {
                Log::critical('Ответ задания очереди заблокирован проверкой', [
                    'job_id' => $job->id,
                    'user_id' => $user?->id,
                    'incident_id' => $verification->incidentId,
                    'leak_reason' => $leakCheck?->reason,
                ]);

                $job->update([
                    'status' => 'failed',
                    'error_message' => $verification->passed ? 'Data leak prevention: '.$leakCheck?->reason : 'Data verification failed: '.$verification->incidentId,
                    'completed_at' => now(),
                ]);

                return response()->json([
                    'job_id' => $job->id,
                    'status' => 'failed',
                    'error_message' => 'Ответ не прошёл проверку данных. Попробуйте ещё раз или обратитесь в поддержку.',
                ], 422);
            }

            $answer = $response->source === AgentService::SOURCE_RECEIPT_COUNT
                ? $response->content
                : $verifiedLine->forLanguage($response->metadata['language'] ?? (new LanguageDetector)->detect((string) $job->query))->appendTo($response->content, $response->metadata['tool_calls'] ?? []);

            $job->update([
                'response' => $answer,
                'metadata' => $response->metadata,
                'status' => 'completed',
                'execution_time_ms' => $response->executionTimeMs,
                'completed_at' => now(),
            ]);

            return response()->json([
                'job_id' => $job->id,
                'status' => 'completed',
                'response' => $answer,
            ], 202);
        } catch (\Throwable $e) {
            Log::error('Chat processing failed', [
                'job_id' => $job->id,
                'error' => $e->getMessage(),
            ]);

            $job->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            // Текст исключения остаётся в записи задания и в журнале: клиенту
            // он не нужен, а путь к файлу или кусок SQL в ответе — утечка.
            return response()->json([
                'job_id' => $job->id,
                'status' => 'failed',
                'error_message' => 'Не удалось обработать запрос. Попробуйте ещё раз.',
            ], 500);
        }
    }

    public function show(Request $request, ChatJob $chatJob): JsonResponse
    {
        $user = $request->user();

        if ($chatJob->user_id !== $user?->id && ! $user?->hasRole('admin')) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        return response()->json([
            'id' => $chatJob->id,
            'status' => $chatJob->status,
            'position' => 0,
            'response' => $chatJob->status === 'completed' ? $chatJob->response : null,
            // Сырой текст ошибки лежит в записи для разбора, а наружу не идёт.
            'error_message' => $chatJob->status === 'failed' ? 'Не удалось обработать запрос. Попробуйте ещё раз.' : null,
            'execution_time_ms' => $chatJob->execution_time_ms,
            'metadata' => $chatJob->metadata,
            'started_at' => $chatJob->started_at?->toIso8601String(),
            'completed_at' => $chatJob->completed_at?->toIso8601String(),
            'created_at' => $chatJob->created_at?->toIso8601String(),
        ]);
    }
}
