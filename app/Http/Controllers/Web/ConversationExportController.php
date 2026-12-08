<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\ConversationExport;
use App\Models\User;
use App\Services\Chat\ConversationExportService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Передача диалога другому пользователю и чтение переданного.
 *
 * Всё, что читается, ограничено участниками передачи: чужая запись
 * неотличима от несуществующей (404), и перебор идентификаторов
 * не сообщает даже о том, что передача была.
 */
final class ConversationExportController extends Controller
{
    use AuthorizesRequests;

    /** Сколько передач показывать в списке. */
    private const PER_PAGE = 100;

    /** Сколько человек предлагать в подсказке получателей. */
    private const RECIPIENT_SUGGESTIONS = 20;

    /** Короче этого поиск получателей не выполняется. */
    private const MIN_RECIPIENT_QUERY = 2;

    public function __construct(private readonly ConversationExportService $exports) {}

    /**
     * Кому можно передать: все, кроме себя.
     *
     * Поиск идёт по имени и почте. Список не раскрывает ничего, чего
     * не видно в интерфейсе и так, но и не выдаётся целиком — подсказка
     * ограничена и требует запроса.
     */
    public function recipients(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));

        // Пустой запрос не выдаёт никого. Раньше он возвращал первых двадцать
        // пользователей по алфавиту — а регистрация открыта, и любой вошедший
        // перебирал так имена и почты всех сотрудников.
        if (mb_strlen($query) < self::MIN_RECIPIENT_QUERY) {
            return $this->json(['recipients' => [], 'needs_query' => true]);
        }

        $users = User::query()
            ->whereKeyNot($request->user()?->getKey())
            ->when($query !== '', function ($builder) use ($query): void {
                $builder->where(function ($inner) use ($query): void {
                    $inner->where('name', 'like', '%'.$query.'%')
                        ->orWhere('email', 'like', '%'.$query.'%');
                });
            })
            ->orderBy('name')
            ->limit(self::RECIPIENT_SUGGESTIONS)
            ->get(['id', 'name', 'email']);

        return $this->json([
            'recipients' => $users->map(fn (User $user): array => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
            ])->all(),
        ]);
    }

    /**
     * Передать диалог.
     */
    public function store(Request $request, string $conversation): JsonResponse
    {
        $sender = $request->user();

        $thread = Conversation::query()
            ->ownedBy($sender)
            ->whereKey($conversation)
            ->firstOrFail();

        $validated = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        if ((int) $validated['recipient_id'] === (int) $sender->getKey()) {
            throw ValidationException::withMessages([
                'recipient_id' => 'Нельзя передать диалог самому себе.',
            ]);
        }

        // Пустой диалог передавать нечего: получатель увидел бы карточку
        // без единого сообщения и не понял бы, что ему прислали.
        if ($thread->messages()->whereIn('role', ['user', 'assistant'])->doesntExist()) {
            throw ValidationException::withMessages([
                'conversation' => 'В этом диалоге пока нет сообщений.',
            ]);
        }

        $recipient = User::query()->findOrFail($validated['recipient_id']);
        $export = $this->exports->share($thread, $sender, $recipient);

        return $this->json([
            'export' => [
                'id' => $export->getKey(),
                'title' => $export->title,
                'recipient' => $recipient->name,
                'recipient_email' => $recipient->email,
                'messages' => count($export->messages()),
                // Только что переданное прочитанным быть не может —
                // отправителю это говорится сразу, чтобы «отправлено»
                // и «увидели» не сливались в одно.
                'read' => false,
                'url' => route('shared.show', $export),
                'list_url' => route('shared.index'),
            ],
        ], 201);
    }

    /** Переданные мне и переданные мной. */
    public function index(Request $request): View
    {
        $user = $request->user();

        $received = ConversationExport::query()
            ->receivedBy($user)
            ->with('sender:id,name,email')
            ->latest('created_at')
            ->limit(self::PER_PAGE)
            ->get();

        $sent = ConversationExport::query()
            ->sentBy($user)
            ->with('recipient:id,name,email')
            ->latest('created_at')
            ->limit(self::PER_PAGE)
            ->get();

        return view('shared.index', [
            'received' => $received,
            'sent' => $sent,
        ]);
    }

    /** Читать переданный диалог. */
    public function show(Request $request, ConversationExport $export): View
    {
        $this->authorize('view', $export);

        // Отметка о просмотре ставится здесь и только получателю: она
        // отвечает отправителю на вопрос «дошло ли», а его собственный
        // заход в свою же передачу на этот вопрос не отвечает.
        $export->markReadBy($request->user());

        return view('shared.show', [
            'export' => $export->load(['sender:id,name,email', 'recipient:id,name,email']),
        ]);
    }

    /** Отозвать передачу. */
    public function destroy(Request $request, ConversationExport $export): JsonResponse
    {
        $this->authorize('revoke', $export);

        $this->exports->revoke($export);

        return $this->json(['revoked' => true]);
    }

    /**
     * Длина ответа проставляется явно — так же, как у списка диалогов:
     * без неё часть клиентов читает поток до таймаута.
     *
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        $response = response()->json($payload, $status);

        return $response->header('Content-Length', (string) strlen((string) $response->getContent()));
    }
}
