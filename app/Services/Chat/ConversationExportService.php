<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationExport;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Передача диалога другому пользователю.
 *
 * Снимает переписку целиком — вместе с графиками и виджетами, которые уже
 * лежат в `meta` каждого ответа, — и кладёт получателю. Ничего не
 * пересчитывается и модель не вызывается: и то и другое дало бы под теми же
 * словами другие числа.
 */
final class ConversationExportService
{
    /**
     * Ролей у пользователя может быть несколько; для журнала берём все.
     */
    private function rolesOf(User $user): ?string
    {
        $roles = method_exists($user, 'getRoleNames')
            ? $user->getRoleNames()->all()
            : [];

        return $roles === [] ? null : implode(', ', $roles);
    }

    /**
     * Передать диалог.
     *
     * Содержимое передаётся как есть, без урезания по правам получателя, —
     * это решение владельца системы, и отвечает за передачу отправитель.
     * Поэтому передача обязана оставлять след: роли обеих сторон пишутся
     * в запись и в журнал приложения. Без следа разобраться, кто и кому
     * открыл числа вне своей роли, будет уже не по чему.
     */
    public function share(Conversation $conversation, User $sender, User $recipient): ConversationExport
    {
        $messages = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->orderBy('id')
            ->get()
            ->map(fn (ChatMessage $message): array => [
                'role' => $message->role,
                'content' => $message->content,
                // meta уходит целиком: там chart и widgets, собранные
                // из результатов инструментов, — то самое, что получатель
                // увидит на панели показателей.
                'meta' => $message->meta,
                'created_at' => $message->created_at?->toIso8601String(),
            ])
            ->all();

        $export = ConversationExport::query()->create([
            'conversation_id' => $conversation->getKey(),
            'sender_id' => $sender->getKey(),
            'recipient_id' => $recipient->getKey(),
            'title' => $conversation->title,
            'sender_role' => $this->rolesOf($sender),
            'recipient_role' => $this->rolesOf($recipient),
            'payload' => [
                'messages' => $messages,
                'shared_at' => now()->toIso8601String(),
                'source_conversation_id' => $conversation->getKey(),
            ],
        ]);

        Log::info('Диалог передан другому пользователю', [
            'export_id' => $export->getKey(),
            'conversation_id' => $conversation->getKey(),
            'sender_id' => $sender->getKey(),
            'sender_role' => $export->sender_role,
            'recipient_id' => $recipient->getKey(),
            'recipient_role' => $export->recipient_role,
            'messages' => count($messages),
        ]);

        return $export;
    }

    /**
     * Отозвать передачу.
     *
     * Снимок не удаляется: журнал обязан помнить, что передача была,
     * — иначе отзыв стирал бы и сам факт, ради следа которого всё
     * и записывается.
     */
    public function revoke(ConversationExport $export): void
    {
        if ($export->isRevoked()) {
            return;
        }

        $export->forceFill(['revoked_at' => now()])->save();

        Log::info('Передача диалога отозвана', [
            'export_id' => $export->getKey(),
            'sender_id' => $export->sender_id,
            'recipient_id' => $export->recipient_id,
        ]);
    }
}
