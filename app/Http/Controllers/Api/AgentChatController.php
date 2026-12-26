<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTO\ToolCall as ToolCallDTO;
use App\Enums\AnswerStatus;
use App\Exceptions\DataSourceUnavailableException;
use App\Exceptions\LlmConnectionException;
use App\Http\Controllers\Controller;
use App\Models\ChatJob;
use App\Models\Conversation;
use App\Models\QueryLog;
use App\Models\User;
use App\Services\Agent\AgentResponse;
use App\Services\Agent\AgentService;
use App\Services\Agent\AnswerStatusResolver;
use App\Services\Agent\LanguageChoice;
use App\Services\Agent\LanguageDetector;
use App\Services\Agent\VerifiedLine;
use App\Services\Authorization\AccessibleScopes;
use App\Services\Chat\ConversationService;
use App\Services\Chat\DashboardCommands;
use App\Services\Chat\WidgetCommands;
use App\Services\Llm\LlmRouter;
use App\Services\Security\DataLeakPreventionLayer;
use App\Services\Verification\DataVerificationLayer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API Chat Controller — использует AgentService для ответов через LLM.
 * Не требует 1С или department_id у пользователя.
 */
final class AgentChatController extends Controller
{
    /** Сколько секунд замок «один ответ на пользователя» живёт, если процесс оборвался. */
    private const STREAM_LOCK_SECONDS = 300;

    public function __construct(
        private readonly AgentService $agent,
        private readonly DataVerificationLayer $verifier,
        private readonly DataLeakPreventionLayer $leakPrevention,
        private readonly ConversationService $conversations,
        private readonly LlmRouter $llm,
        private readonly VerifiedLine $verifiedLine,
        private readonly DashboardCommands $dashboardCommands,
        private readonly WidgetCommands $widgetCommands = new WidgetCommands,
    ) {}

    /**
     * Отправить запрос ассистенту (API) — полный ответ.
     */
    public function ask(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'query' => ['required', 'string', 'min:1', 'max:4000'],
                'stream' => ['sometimes', 'boolean'],
                'options' => ['sometimes', 'array'],
                // Период, выбранный пользователем на панели виджетов: точные даты, а не слова.
                'options.period_override' => ['sometimes', 'array'],
                'options.period_override.start' => ['required_with:options.period_override', 'date_format:Y-m-d'],
                'options.period_override.end' => ['required_with:options.period_override', 'date_format:Y-m-d', 'after_or_equal:options.period_override.start'],
                // Подсказки, уже показанные под прошлыми ответами: чтобы не предлагать их подряд.
                // Язык ответа, выбранный человеком: допустимые значения отбирает LanguageChoice::valid, прочие отбрасываются.
                'options.language' => ['sometimes', 'nullable'],
                'options.shown_suggestions' => ['sometimes', 'array', 'max:12'],
                'options.shown_suggestions.*' => ['string', 'max:300'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'error' => 'Ошибка валидации',
                'details' => $e->errors(),
            ], 422);
        }

        $query = $validated['query'];
        $user = $request->user();
        $options = $validated['options'] ?? [];
        // Кадр диалога берётся только из сохранённого ответа; присланный клиентом отбрасывается.
        unset($options['frame'], $options['previous_ranking'], $options['sql_turns']);

        // Быстрого пути мимо агента здесь нет намеренно. Он отправлял любой
        // вопрос со словом «сколько» или «склад» прямо в поиск по номенклатуре
        // 1С, поисковой строкой служил весь текст вопроса, и ответ не проходил
        // ни планировщика, ни разбора периода: «сколько выручка за июль»
        // получала «нет данных» при полной витрине.
        $previousLimit = (int) ini_get('max_execution_time');
        try {
            set_time_limit(config('chat.request_timeout_seconds'));
            $response = $this->agent->processQuery(
                query: $query,
                user: $user,
                options: $options,
            );

            // Верификация числовых данных
            $toolCalls = $response->metadata['tool_calls'] ?? [];
            $toolCalls = [...$toolCalls, ...$this->webEvidenceCalls($response->metadata['web_evidence'] ?? null)];
            $verification = $this->verifier->verify(
                response: $response->content,
                toolCalls: $toolCalls,
                user: $user,
                // Числа из самого вопроса («за 99999999999 дней») — не выдумка.
                userQuery: $query,
            );

            if (! $verification->passed) {
                Log::critical('Верификация данных заблокировала ответ', [
                    'incident_id' => $verification->incidentId,
                    'user_id' => $user?->id,
                ]);

                return response()->json([
                    'error' => 'Верификация данных не пройдена. Попробуйте снова или обратитесь в поддержку.',
                    'status' => AnswerStatus::TechnicalError->value,
                    'incident_id' => $verification->incidentId,
                ], 422);
            }

            // Проверка утечки данных
            $leakCheck = $this->leakPrevention->check(
                response: $response->content,
                user: $user,
                accessibleScopes: $user ? $this->getAccessibleScopes($user) : [],
            );

            if (! $leakCheck->safe) {
                Log::alert('Защита от утечки данных заблокировала ответ', [
                    'reason' => $leakCheck->reason,
                    'user_id' => $user?->id,
                ]);

                return response()->json([
                    'error' => 'Ответ содержит неавторизованные данные. Заблокировано службой безопасности.',
                    'status' => AnswerStatus::Forbidden->value,
                ], 422);
            }

            // Логирование запроса
            $this->logQuery($request, $response);

            $payload = $response->toArray();
            // Строка добавляется после проверок: её составило приложение из самих запросов, а не модель.
            if ($response->source !== AgentService::SOURCE_RECEIPT_COUNT) {
                $payload['content'] = $this->verifiedLine->forLanguage($response->metadata['language'] ?? (new LanguageDetector)->detect($query))->appendTo($response->content, $response->metadata['tool_calls'] ?? []);
            }

            return response()->json($payload);

        } catch (LlmConnectionException $e) {
            Log::error('LLM connection failed', ['user_id' => $user?->id, 'error' => $e->getMessage()]);

            return response()->json([
                'code' => 'llm_unavailable',
                'status' => AnswerStatus::SourceUnavailable->value,
                'error' => 'Языковая модель временно недоступна. Повторите попытку позже.',
            ], 503);
        } catch (DataSourceUnavailableException $e) {
            Log::error('Data source unavailable', ['user_id' => $user?->id, 'error' => $e->getMessage()]);

            return response()->json([
                'code' => 'datasource_unavailable',
                'status' => AnswerStatus::SourceUnavailable->value,
                'error' => DataSourceUnavailableException::userMessage(),
            ], 503);
        } catch (\Throwable $e) {
            Log::error('Ошибка обработки агента', [
                'user_id' => $user?->id,
                'query' => substr($query, 0, 200),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'Не удалось обработать запрос. Попробуйте ещё раз.',
                'status' => AnswerStatus::TechnicalError->value,
                'message' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } finally {
            set_time_limit($previousLimit);
        }
    }

    /**
     * Отправить запрос ассистенту со стримингом (SSE).
     * Ответ возвращается по токенам как в ChatGPT.
     */
    /**
     * Текст из интернета как источник чисел для проверки ответа аналитика.
     *
     * Агент-аналитик называет цифры рынка («дискаунтеры выросли на 17%») из найденного текста, а не из результатов базы.
     * Без этого вторая проверка не находила их среди результатов инструментов и блокировала ответ целиком.
     *
     * @return list<ToolCallDTO>
     */
    private function webEvidenceCalls(mixed $text): array
    {
        if (! is_string($text) || trim($text) === '') {
            return [];
        }

        return [new ToolCallDTO(
            id: uniqid('web_', true),
            name: 'web_research',
            arguments: [],
            result: ['success' => true, 'data' => ['text' => $text]],
        )];
    }

    public function stream(Request $request): StreamedResponse|JsonResponse
    {
        try {
            $validated = $request->validate([
                'query' => ['required', 'string', 'min:1', 'max:4000'],
                'conversation_id' => ['nullable', 'integer'],
                'model' => ['nullable', 'string', 'max:32'],
                'options' => ['sometimes', 'array'],
                // Период, выбранный пользователем на панели виджетов: точные даты, а не слова.
                'options.period_override' => ['sometimes', 'array'],
                'options.period_override.start' => ['required_with:options.period_override', 'date_format:Y-m-d'],
                'options.period_override.end' => ['required_with:options.period_override', 'date_format:Y-m-d', 'after_or_equal:options.period_override.start'],
                // Подсказки, уже показанные под прошлыми ответами: чтобы не предлагать их подряд.
                // Язык ответа, выбранный человеком: допустимые значения отбирает LanguageChoice::valid, прочие отбрасываются.
                'options.language' => ['sometimes', 'nullable'],
                'options.shown_suggestions' => ['sometimes', 'array', 'max:12'],
                'options.shown_suggestions.*' => ['string', 'max:300'],
            ]);
        } catch (ValidationException $e) {
            return response()->stream(function () use ($e): void {
                echo "event: error\ndata: ".json_encode([
                    'error' => 'Ошибка валидации',
                    'details' => $e->errors(),
                ], JSON_UNESCAPED_UNICODE)."\n\n";
            }, 422, [
                'Content-Type' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ]);
        }

        // Модель на этот вопрос выбирает пользователь в шапке чата. Недоступная (например, облачная без ключа)
        // отвергается явно: молчаливая подмена другой моделью отправила бы данные туда, куда человек не выбирал.
        try {
            $this->llm->select($validated['model'] ?? null);
        } catch (\InvalidArgumentException) {
            return response()->json([
                'code' => 'model_unavailable',
                'error' => 'Выбранная модель недоступна. Выберите другую в шапке чата.',
            ], 422);
        }

        $query = $validated['query'];
        $user = $request->user();
        $options = $validated['options'] ?? [];
        // Кадр диалога берётся только из сохранённого ответа; присланный клиентом отбрасывается.
        unset($options['frame'], $options['previous_ranking'], $options['sql_turns']);
        $ipAddress = $request->ip();
        $userAgent = $request->userAgent();

        // Один активный ответ на пользователя. Сервер обрабатывает запросы к модели по одному,
        // и один человек, отправивший десять вопросов подряд, занимал его на две с половиной
        // минуты: проверочный запрос другого пользователя ждал столько же. Второй вопрос
        // до окончания первого отвечается отказом, а не очередью. Замок берётся до создания
        // диалога: отказанный вопрос не оставляет после себя ни диалога, ни задания.
        // Замок с временем жизни, чтобы оборванный процесс не запер пользователя навсегда.
        $lock = Cache::lock('chat-stream:user:'.($user?->id ?? $ipAddress), self::STREAM_LOCK_SECONDS);

        if (! $lock->get()) {
            // JSON, а не поток событий: страница чата при любом не-200 читает из тела поле error,
            // а текст «event: error …» разобрать как JSON нельзя, и человек видел бы
            // безликое «Не удалось обработать запрос».
            return response()->json([
                'code' => 'chat_busy',
                'error' => 'Предыдущий вопрос ещё обрабатывается. Дождитесь ответа и задайте следующий.',
            ], 429, ['Retry-After' => '5']);
        }

        try {
            $conversation = $this->conversations->resolve($user, $validated['conversation_id'] ?? null, $query);

            // «Убери график» — команда интерфейсу, а не вопрос к данным. Её
            // исполняет код до агента: слово «удали» не должно дойти до защиты
            // от запросов на запись и получить отказ, а модель не должна
            // «убирать» виджет одними словами, оставляя его на экране.
            // «Собери дашборд…» — тоже действие, а не вопрос к данным: создаёт дашборд код, под правами спросившего.
            $command = $user !== null ? $this->dashboardCommands->handle($user, $query) : null;
            $command ??= $this->widgetCommands->handle($conversation, $query);

            if ($command !== null) {
                $lock->release();

                return $this->widgetCommandResponse($conversation, $user, $query, $command, $ipAddress, $userAgent);
            }

            // Read the context before appending the new question, or it lands twice.
            $options['history'] = $this->conversations->context($conversation);
            $options['previous_ranking'] = $this->conversations->lastRanking($conversation);
            // Запросы прошлых ходов движка SQL: «а за октябрь?» продолжает их, а не разбирается по словам.
            $options['sql_turns'] = $this->conversations->sqlTurns($conversation);

            // Язык, который человек выбрал словами («отвечай по-английски»), держится до конца разговора.
            $options['language'] = LanguageChoice::valid($options['language'] ?? null) ?? $this->conversations->lastLanguageChoice($conversation);

            if (config('chat.dialogue_state')) {
                $frame = $this->conversations->lastFrame($conversation);

                if ($frame !== null) {
                    $options['frame'] = $frame;
                }
            }

            // Ветка видит больше обычного чата: окно и сводка; обычному чату лимит не передаётся.
            if ($this->conversations->isBranch($conversation)) {
                $options['history_limit'] = ConversationService::BRANCH_CONTEXT_MESSAGES + 1;
            }
            $this->conversations->append($conversation, $user, 'user', $query, null, $ipAddress, $userAgent);

            $chatJob = ChatJob::create([
                'user_id' => $user?->id,
                'conversation_id' => $conversation->getKey(),
                'query' => $query,
                'status' => 'processing',
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'started_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $lock->release();

            throw $e;
        }

        return response()->stream(function () use ($chatJob, $conversation, $query, $user, $options, $lock): void {
            $fullContent = '';
            $metadata = [];
            $dialogueFrame = null;
            $ranking = null;
            $webEvidence = null;
            $verifiedLine = '';

            // Закрытая вкладка не должна прерывать сценарий на полуслове: PHP обрывает
            // скрипт при записи в закрытое соединение, и задание оставалось бы «processing»
            // навсегда, а замок — до конца срока. Обрыв проверяется явно, ниже.
            ignore_user_abort(true);

            // Announce the thread first so the client can bind to it — and keep
            // binding — even if generation later fails.
            echo "event: conversation\ndata: ".json_encode([
                'conversation_id' => $conversation->getKey(),
                'title' => $conversation->title,
            ], JSON_UNESCAPED_UNICODE)."\n\n";

            $previousLimit = (int) ini_get('max_execution_time');
            try {
                set_time_limit(config('chat.request_timeout_seconds'));
                // Flush every write straight to the client. We deliberately do
                // NOT call ob_end_flush() here: destroying the caller's output
                // buffer would swallow the whole stream for anyone who wrapped
                // us in one. The explicit ob_flush()/flush() pair below already
                // pushes each event out as soon as it is echoed.
                ob_implicit_flush(true);

                // Stream the response
                foreach ($this->agent->streamQuery($query, $user, $options) as $event) {
                    if (str_starts_with($event, 'event: token')) {
                        $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

                        if (is_array($payload) && is_string($payload['token'] ?? null)) {
                            $fullContent .= $payload['token'];
                        }
                    }

                    // Замена показанного текста целиком: клиент вытесняет им
                    // уже выведенные токены, поэтому в историю идёт именно он.
                    // Копить одни токены значило хранить текст ДО проверки —
                    // после перезагрузки страницы в переписке стоял бы другой.
                    if (str_starts_with($event, 'event: replace')) {
                        $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);

                        if (is_array($payload) && is_string($payload['replace'] ?? null)) {
                            $fullContent = $payload['replace'];
                        }
                    }

                    if (str_starts_with($event, 'event: done')) {
                        $payload = json_decode(substr($event, strpos($event, 'data: ') + 6), true);
                        $metadata = is_array($payload) ? $payload : [];

                        // Текст из интернета нужен только проверке ниже; клиенту он не отдаётся.
                        $webEvidence = $metadata['web_evidence'] ?? null;
                        unset($metadata['web_evidence']);

                        // Кадр диалога — служебное состояние: клиенту не отдаётся, пишется в сообщение ассистента.
                        $dialogueFrame = $metadata['frame'] ?? null;
                        $ranking = $metadata['ranking'] ?? null;
                        unset($metadata['frame'], $metadata['ranking']);

                        // «Проверено: …» идёт перед done отдельным токеном. В $fullContent не входит: проверка ниже
                        // сверяет только то, что написала модель.
                        if (! in_array($metadata['source'] ?? null, ['clarification', AgentService::SOURCE_RECEIPT_COUNT], true)) {
                            $verifiedLine = $this->verifiedLine->forLanguage($metadata['language'] ?? (new LanguageDetector)->detect($query))->tailFor($metadata['tool_calls'] ?? [], $fullContent);

                            if ($verifiedLine !== '') {
                                echo "event: token\ndata: ".json_encode(['token' => "\n\n".$verifiedLine], JSON_UNESCAPED_UNICODE)."\n\n";
                            }
                        }

                        // Подпись под ответом называет модель, которая отвечала, а не слово «llm».
                        if (is_array($payload)) {
                            $metadata['llm'] = $this->llm->selected();
                            // Кнопке «В дашборд» нужны вопрос и сводный запрос ответа — и только они. Без них кнопка появлялась
                            // лишь после перезагрузки страницы, когда ответ читается из сохранённого сообщения. Целый кадр
                            // остаётся служебным: клиенту уходит копия, а в сообщение пишется нетронутый $metadata.
                            $clientFrame = self::frameForSaveButton($dialogueFrame);
                            $event = 'event: done
data: '.json_encode($clientFrame === null ? $metadata : $metadata + ['frame' => $clientFrame], JSON_UNESCAPED_UNICODE).'

';
                        }
                    }

                    echo $event;
                    if (ob_get_level()) {
                        ob_flush();
                    }
                    flush();

                    // Клиент ушёл: дальше работать некому. Остановка здесь не отменяет вызов
                    // модели, который уже идёт, но не даёт сценарию тратить время на следующие
                    // шаги, а заданию — остаться «processing».
                    if (connection_aborted()) {
                        $chatJob->update([
                            'status' => 'failed',
                            'error_message' => 'Client disconnected',
                            'completed_at' => now(),
                        ]);

                        return;
                    }
                }

                // CRITICAL: Verify the complete response after streaming.
                // Tokens were already sent for UX, but if verification fails,
                // we notify the client and mark the job as failed.
                $toolCalls = array_map(
                    static fn (array $tc): ToolCallDTO => new ToolCallDTO(
                        id: $tc['id'] ?? uniqid('tool_', true),
                        name: $tc['name'] ?? 'unknown',
                        arguments: $tc['arguments'] ?? [],
                        result: $tc['result'] ?? null,
                    ),
                    $metadata['tool_calls'] ?? [],
                );
                $toolCalls = [...$toolCalls, ...$this->webEvidenceCalls($webEvidence)];
                $verification = $this->verifier->verify(
                    response: $fullContent,
                    toolCalls: $toolCalls,
                    user: $user,
                    userQuery: $query,
                );

                if (! $verification->passed) {
                    Log::critical('Верификация данных заблокировала стриминговый ответ', [
                        'incident_id' => $verification->incidentId,
                        'user_id' => $user?->id,
                        'chat_job_id' => $chatJob->getKey(),
                        'violations' => $verification->violations,
                    ]);

                    $chatJob->update([
                        'status' => 'failed',
                        'error_message' => 'Data verification failed: '.$verification->incidentId,
                        'completed_at' => now(),
                    ]);

                    // Determine a user-friendly message based on the violation reason.
                    $friendlyMessage = 'Верификация данных не пройдена. Попробуйте снова или обратитесь в поддержку.';
                    foreach ($verification->violations as $violation) {
                        $reason = $violation['reason'] ?? '';
                        if (str_contains($reason, 'untrusted source') || str_contains($reason, 'unavailable')) {
                            $friendlyMessage = 'Источник данных временно недоступен. Повторите попытку позже.';
                            break;
                        }
                    }

                    echo $this->statusEvent(
                        $friendlyMessage === 'Верификация данных не пройдена. Попробуйте снова или обратитесь в поддержку.' ? AnswerStatus::TechnicalError : AnswerStatus::SourceUnavailable,
                        'verification_failed',
                    );
                    echo "event: verification_failed\ndata: ".json_encode([
                        'error' => $friendlyMessage,
                        'incident_id' => $verification->incidentId,
                    ], JSON_UNESCAPED_UNICODE)."\n\n";

                    return;
                }

                // Check for data leaks
                $leakCheck = $this->leakPrevention->check(
                    response: $fullContent,
                    user: $user,
                    accessibleScopes: $user ? $this->getAccessibleScopes($user) : [],
                );

                if (! $leakCheck->safe) {
                    Log::alert('Защита от утечки данных заблокировала стриминговый ответ', [
                        'reason' => $leakCheck->reason,
                        'user_id' => $user?->id,
                        'chat_job_id' => $chatJob->getKey(),
                    ]);

                    $chatJob->update([
                        'status' => 'failed',
                        'error_message' => 'Data leak prevention: '.$leakCheck->reason,
                        'completed_at' => now(),
                    ]);

                    echo $this->statusEvent(AnswerStatus::Forbidden, 'leak_prevention');
                    echo "event: verification_failed\ndata: ".json_encode([
                        'error' => 'Ответ содержит неавторизованные данные. Заблокировано службой безопасности.',
                    ], JSON_UNESCAPED_UNICODE)."\n\n";

                    return;
                }

                if ($verifiedLine !== '') {
                    $fullContent = rtrim($fullContent)."\n\n".$verifiedLine;
                }

                $chatJob->update([
                    'response' => $fullContent,
                    'metadata' => $metadata,
                    'status' => 'completed',
                    'execution_time_ms' => $metadata['execution_time_ms'] ?? null,
                    'completed_at' => now(),
                ]);

                // Only a verified, leak-checked answer is written to the thread —
                // anything the checks rejected must never come back as context.
                $this->conversations->append($conversation, $user, 'assistant', $fullContent, $metadata + array_filter(['frame' => $dialogueFrame, 'ranking' => $ranking]));
            } catch (LlmConnectionException $e) {
                Log::error('LLM connection failed during stream', [
                    'user_id' => $user?->id,
                    'query' => substr($query, 0, 200),
                    'error' => $e->getMessage(),
                ]);

                $chatJob->update([
                    'status' => 'failed',
                    'error_message' => 'LLM unavailable: '.$e->getMessage(),
                    'completed_at' => now(),
                ]);

                echo $this->statusEvent(AnswerStatus::SourceUnavailable, 'llm_unavailable');
                echo "event: error\ndata: ".json_encode([
                    'code' => 'llm_unavailable',
                    'error' => 'Языковая модель временно недоступна. Повторите попытку позже.',
                ], JSON_UNESCAPED_UNICODE)."\n\n";
            } catch (DataSourceUnavailableException $e) {
                Log::error('Data source unavailable during stream', [
                    'user_id' => $user?->id,
                    'query' => substr($query, 0, 200),
                    'error' => $e->getMessage(),
                ]);

                $chatJob->update([
                    'status' => 'failed',
                    'error_message' => 'Data source unavailable: '.$e->getMessage(),
                    'completed_at' => now(),
                ]);

                echo $this->statusEvent(
                    AnswerStatusResolver::forResult(['success' => false, 'code' => 'data_source_unavailable', 'reason' => method_exists($e, 'reason') ? $e->reason() : null]) ?? AnswerStatus::SourceUnavailable,
                    'datasource_unavailable',
                );
                echo "event: error\ndata: ".json_encode([
                    'code' => 'datasource_unavailable',
                    'error' => DataSourceUnavailableException::userMessage(),
                ], JSON_UNESCAPED_UNICODE)."\n\n";
            } catch (\Throwable $e) {
                Log::error('Ошибка стриминга агента', [
                    'user_id' => $user?->id,
                    'query' => substr($query, 0, 200),
                    'error' => $e->getMessage(),
                ]);

                $chatJob->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'completed_at' => now(),
                ]);

                echo $this->statusEvent(AnswerStatus::TechnicalError, 'internal_error');
                echo "event: error\ndata: ".json_encode([
                    'code' => 'internal_error',
                    'error' => 'Произошла ошибка. Мы уже разбираемся.',
                    'message' => config('app.debug') ? $e->getMessage() : null,
                ], JSON_UNESCAPED_UNICODE)."\n\n";
            } finally {
                set_time_limit($previousLimit);
                $lock->release();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Ответ на команду управления виджетами тем же потоком событий, что и обычный.
     *
     * Клиент разбирает один состав события, поэтому здесь те же conversation,
     * start, token и done. В done уходит обновлённый набор виджетов: панель
     * перерисовывается им, а после перезагрузки страницы то же состояние
     * берётся из сохранённого сообщения.
     *
     * @param  array{reply: string, widgets: list<array<string, mixed>>, hidden: list<array<string, mixed>>, changed: bool, source?: string}  $command
     */
    private function widgetCommandResponse(
        Conversation $conversation,
        User $user,
        string $query,
        array $command,
        ?string $ipAddress,
        ?string $userAgent,
    ): StreamedResponse {
        $this->conversations->append($conversation, $user, 'user', $query, null, $ipAddress, $userAgent);

        // Без изменений — вопрос или «такого нет»: виджеты в событии не
        // повторяются, иначе панель перерисовалась бы теми же данными и
        // потеряла бы то, что читатель в ней открыл.
        $metadata = [
            'execution_time_ms' => 0,
            'total_tool_calls' => 0,
            'source' => $command['source'] ?? 'widgets',
            'status' => AnswerStatus::Ok->value,
            'is_data_query' => false,
            'tool_calls' => [],
            'chart' => null,
            'widgets' => $command['changed'] ? $command['widgets'] : [],
            'suggestions' => [],
            ...($command['changed'] ? ['widgets_hidden' => $command['hidden'], 'widgets_replaced' => true] : []),
        ];

        ChatJob::create([
            'user_id' => $user->id,
            'conversation_id' => $conversation->getKey(),
            'query' => $query,
            'response' => $command['reply'],
            'metadata' => $metadata,
            'status' => 'completed',
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $this->conversations->append($conversation, $user, 'assistant', $command['reply'], $metadata);

        return response()->stream(function () use ($conversation, $query, $command, $metadata): void {
            $emit = static function (string $event, array $data): void {
                echo 'event: '.$event."\ndata: ".json_encode($data, JSON_UNESCAPED_UNICODE)."\n\n";

                if (ob_get_level()) {
                    ob_flush();
                }

                flush();
            };

            $emit('conversation', ['conversation_id' => $conversation->getKey(), 'title' => $conversation->title]);
            $emit('start', ['query' => $query]);
            $emit('token', ['token' => $command['reply']]);
            $emit('status', ['status' => AnswerStatus::Ok->value]);
            $emit('done', $metadata);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }

    /**
     * Часть кадра диалога, которую получает страница: вопрос и сводный запрос для кнопки «В дашборд».
     * Дашборд повторяет только сводные запросы; у ответа другого устройства кнопки нет, и кадр клиенту не нужен.
     *
     * @return array{question: string, plan: array{tool: string, arguments: array<string, mixed>}}|null
     */
    private static function frameForSaveButton(mixed $frame): ?array
    {
        $plan = is_array($frame) ? ($frame['plan'] ?? null) : null;

        if (! is_array($plan) || ($plan['tool'] ?? null) !== 'run_pivot_query' || ! is_array($plan['arguments'] ?? null)) {
            return null;
        }

        return ['question' => (string) ($frame['question'] ?? ''), 'plan' => ['tool' => 'run_pivot_query', 'arguments' => $plan['arguments']]];
    }

    private function logQuery(Request $request, AgentResponse $response): void
    {
        try {
            QueryLog::create([
                'user_id' => $response->userId,
                'query' => substr($response->query, 0, 1000),
                'response' => substr($response->content, 0, 5000),
                'source' => $response->source,
                'execution_time_ms' => $response->executionTimeMs,
                'metadata' => $response->metadata,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Не удалось записать лог запроса', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Событие потока `status` (контракт C6): машинный статус для случаев, которых сам агент не видел.
     */
    private function statusEvent(AnswerStatus $status, string $code): string
    {
        return "event: status\ndata: ".json_encode(['status' => $status->value, 'code' => $code], JSON_UNESCAPED_UNICODE)."\n\n";
    }

    /**
     * Получить доступные области данных для пользователя.
     *
     * @return list<string>
     */
    private function getAccessibleScopes(User $user): array
    {
        return (new AccessibleScopes)->for($user);
    }
}
