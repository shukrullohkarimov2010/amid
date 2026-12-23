<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Services\Chat\ConversationService;
use App\Services\SqlChat\SalesAdviceWidgets;
use App\Support\PlainTerms;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Chat thread management for the web UI sidebar.
 *
 * Every query is scoped to the authenticated user, so a foreign or unknown id
 * is indistinguishable from a missing one (404) — the sidebar never learns
 * that somebody else's conversation exists.
 */
final class ConversationController extends Controller
{
    /** Threads listed in the sidebar. */
    private const PER_PAGE = 100;

    /** Characters of the last reply shown as the card subtitle. */
    private const PREVIEW_LENGTH = 90;

    /** Префикс названия ветки. */
    private const BRANCH_PREFIX = 'Ветка · ';

    /** Длина названия в колонке conversations.title. */
    private const TITLE_MAX_LENGTH = 255;

    /** Сообщений за одну вставку при копировании ветки. */
    private const BRANCH_CHUNK = 500;

    /** Сколько чатов пользователь может закрепить. */
    private const MAX_PINNED = 20;

    public function __construct(private readonly ConversationService $conversations) {}

    public function index(Request $request): JsonResponse
    {
        $threads = Conversation::query()
            ->ownedBy($request->user())
            ->recentFirst()
            ->limit(self::PER_PAGE)
            ->get();

        // Одним запросом на весь список, без N+1.
        $branchIds = array_flip($this->conversations->branchConversationIds($threads->modelKeys()));

        $conversations = $threads->map(fn (Conversation $conversation): array => [
            'id' => $conversation->getKey(),
            'title' => $conversation->title,
            'updated_at' => ($conversation->last_message_at ?? $conversation->created_at)?->toIso8601String(),
            'pinned_at' => $conversation->pinned_at?->toIso8601String(),
            'is_branch' => isset($branchIds[$conversation->getKey()]),
        ]);

        return $this->json(['conversations' => $conversations->all()]);
    }

    public function show(Request $request, string $conversation, SalesAdviceWidgets $adviceWidgets): JsonResponse
    {
        $thread = $this->findOrFail($request, $conversation);
        $messages = $thread->messages()->get();

        return $this->json([
            'conversation' => [
                'id' => $thread->getKey(),
                'title' => $thread->title,
                'branch' => $this->branchInfo($request, $messages),
            ],
            'messages' => $messages->map(fn (ChatMessage $message): array => [
                'id' => $message->getKey(),
                'role' => $message->role,
                // Старые ответы могли сохраниться с именами колонок; вопрос человека не меняется.
                'content' => $message->role === 'assistant' ? PlainTerms::clean($message->content) : $message->content,
                'meta' => PlainTerms::meta($adviceWidgets->forHistory($message->meta)),
                'created_at' => $message->created_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function update(Request $request, string $conversation): JsonResponse
    {
        $thread = $this->findOrFail($request, $conversation);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:1', 'max:255'],
        ]);

        $thread->update(['title' => trim($validated['title'])]);

        return $this->json([
            'conversation' => [
                'id' => $thread->getKey(),
                'title' => $thread->title,
            ],
        ]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        // Messages go with it via the cascading foreign key.
        $this->findOrFail($request, $conversation)->delete();

        return $this->json(['deleted' => 1]);
    }

    /**
     * Empty a thread but keep it: the title and the row stay, only the messages go.
     */
    public function clearMessages(Request $request, string $conversation): JsonResponse
    {
        $cleared = $this->findOrFail($request, $conversation)->messages()->delete();

        return $this->json(['cleared' => $cleared]);
    }

    /**
     * Ответвить диалог: новый диалог с копией переписки до выбранного ответа
     * ассистента включительно. Исходный диалог не меняется.
     */
    public function branch(Request $request, string $conversation): JsonResponse
    {
        $source = $this->findOrFail($request, $conversation);

        $validated = $request->validate([
            'message_id' => [
                'required',
                'integer',
                Rule::exists('chat_messages', 'id')
                    ->where('conversation_id', $source->getKey())
                    ->where('role', 'assistant'),
            ],
        ], [
            'message_id.exists' => 'Ответвить можно только от ответа ассистента из этого диалога.',
        ]);

        $user = $request->user();
        $title = $this->branchTitle($source->title);
        $copied = 0;

        $branch = DB::transaction(function () use ($source, $user, $title, $validated, &$copied): Conversation {
            $branch = Conversation::query()->create([
                'user_id' => $user->id,
                'title' => $title,
                'last_message_at' => now(),
            ]);

            $source->messages()
                ->where('id', '<=', (int) $validated['message_id'])
                ->chunkById(self::BRANCH_CHUNK, function ($messages) use ($branch, $source, $user, &$copied): void {
                    foreach ($messages as $message) {
                        // Копия — отдельная строка; ip и user agent исходных реплик не переносятся.
                        // Метка ветки поверх прежнего meta; при ветвлении от ветки источник перезаписывается.
                        $meta = is_array($message->meta) ? $message->meta : [];
                        $meta['branch_copy'] = true;
                        $meta['branch_source'] = [
                            'id' => $source->getKey(),
                            'title' => $source->title,
                            'message_id' => $message->getKey(),
                        ];

                        $copy = new ChatMessage([
                            'conversation_id' => $branch->getKey(),
                            'user_id' => $user->id,
                            'role' => $message->role,
                            'content' => $message->content,
                            'meta' => $meta,
                        ]);
                        $copy->created_at = $message->created_at;
                        $copy->updated_at = $message->updated_at ?? $message->created_at;
                        $copy->save();
                        $copied++;
                    }
                });

            return $branch;
        });

        $response = $this->json([
            'conversation' => [
                'id' => $branch->getKey(),
                'title' => $branch->title,
                'updated_at' => $branch->last_message_at?->toIso8601String(),
            ],
            'copied' => $copied,
            'branch' => [
                'from_id' => $source->getKey(),
                'from_title' => $source->title,
                'copied' => $copied,
            ],
        ]);

        return $response->setStatusCode(201);
    }

    /**
     * Закрепить или открепить диалог. Повторное закрепление обновляет время
     * и поднимает чат выше остальных закреплённых.
     */
    public function pin(Request $request, string $conversation): JsonResponse
    {
        $thread = $this->findOrFail($request, $conversation);

        if (! Conversation::supportsPinning()) {
            return $this->json([
                'message' => 'Закрепление недоступно: примените миграции базы данных.',
                'code' => 'pinning_unavailable',
            ])->setStatusCode(409);
        }

        $validated = $request->validate([
            'pinned' => ['required', 'boolean'],
        ]);

        if ($validated['pinned']) {
            $alreadyPinned = Conversation::query()
                ->ownedBy($request->user())
                ->whereNotNull('pinned_at')
                ->whereKeyNot($thread->getKey())
                ->count();

            if ($alreadyPinned >= self::MAX_PINNED) {
                throw ValidationException::withMessages([
                    'pinned' => 'Можно закрепить не больше '.self::MAX_PINNED.' чатов.',
                ]);
            }
        }

        // Закрепление не считается правкой диалога: updated_at остаётся прежним.
        $thread->timestamps = false;
        $thread->forceFill(['pinned_at' => $validated['pinned'] ? now() : null])->save();

        return $this->json([
            'conversation' => [
                'id' => $thread->getKey(),
                'title' => $thread->title,
                'pinned_at' => $thread->pinned_at?->toIso8601String(),
            ],
        ]);
    }

    public function destroyAll(Request $request): JsonResponse
    {
        $deleted = Conversation::query()->ownedBy($request->user())->delete();

        return $this->json(['deleted' => $deleted]);
    }

    /**
     * Сведения о ветке для шапки диалога: null для обычного чата.
     *
     * from_id отдаётся, только если исходный диалог ещё существует и принадлежит
     * этому же пользователю; иначе null (баннер без ссылки, чужой id не раскрывается).
     *
     * @param  Collection<int, ChatMessage>  $messages
     * @return array{from_id: int|null, from_title: string, copied: int}|null
     */
    private function branchInfo(Request $request, Collection $messages): ?array
    {
        $copies = $messages->filter(fn (ChatMessage $message): bool => is_array($message->meta)
            && ($message->meta['branch_copy'] ?? false) === true);

        if ($copies->isEmpty()) {
            return null;
        }

        $source = $copies->first()->meta['branch_source'] ?? null;
        $source = is_array($source) ? $source : [];
        $sourceId = isset($source['id']) && is_int($source['id']) ? $source['id'] : null;

        $reachable = $sourceId !== null
            && Conversation::query()->ownedBy($request->user())->whereKey($sourceId)->exists();

        return [
            'from_id' => $reachable ? $sourceId : null,
            'from_title' => is_string($source['title'] ?? null) ? $source['title'] : '',
            'copied' => $copies->count(),
        ];
    }

    /**
     * Название ветки: «Ветка · » + название исходного, без повторного префикса.
     */
    private function branchTitle(string $sourceTitle): string
    {
        $title = trim($sourceTitle);

        if (! str_starts_with($title, self::BRANCH_PREFIX)) {
            $title = self::BRANCH_PREFIX.$title;
        }

        // Str::limit дописывает многоточие сверх длины, поэтому режем с запасом на него.
        return mb_strlen($title) > self::TITLE_MAX_LENGTH
            ? Str::limit($title, self::TITLE_MAX_LENGTH - 3)
            : $title;
    }

    /**
     * Look the thread up by hand rather than via route model binding: binding
     * would 404 only on a missing row, and still resolve somebody else's.
     */
    private function findOrFail(Request $request, string $conversation): Conversation
    {
        return Conversation::query()
            ->ownedBy($request->user())
            ->findOrFail($conversation);
    }

    /**
     * Answer with an explicit Content-Length.
     *
     * Without it the body is only terminated by the connection closing, which
     * leaves the browser reading a response it cannot tell is finished — the
     * request shows up as a clean 200 while the client still waits on the body.
     *
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload): JsonResponse
    {
        $response = response()->json($payload);

        return $response->header('Content-Length', (string) strlen($response->getContent()));
    }
}
