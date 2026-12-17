<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\ConversationExport;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\CategoryScope;
use App\Services\Tools\BaseTool;
use App\Services\Tools\ToolRegistry;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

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
     * Содержимое передаётся как есть, без урезания, поэтому передать диалог с данными можно только тому, кому эти
     * данные доступны по его собственным правам (ensureRecipientMayRead): иначе передача обходила бы роли. Урезать
     * переписку под получателя нельзя — числа сидят и в тексте ответов. Передача оставляет след: роли обеих сторон
     * пишутся в запись и в журнал приложения.
     *
     * @throws ValidationException если прав получателя не хватает; ничего не сохраняется
     */
    public function share(Conversation $conversation, User $sender, User $recipient): ConversationExport
    {
        $this->ensureRecipientMayRead($conversation, $sender, $recipient);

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
     * Проверить, что получатель вправе видеть то, что есть в диалоге.
     *
     * Диалог из одного текста (без вызовов инструментов, графиков и виджетов) и передача администратору разрешены всегда.
     * Иначе получателю должен быть доступен каждый использованный инструмент, а если его данные ограничены категориями,
     * отправитель должен быть ограничен их подмножеством: диалог без такого ограничения может содержать чужие категории.
     * Права берутся нынешние — и отправителя, и получателя.
     *
     * @throws ValidationException
     */
    private function ensureRecipientMayRead(Conversation $conversation, User $sender, User $recipient): void
    {
        if ($recipient->hasRole('admin')) {
            return;
        }

        $data = $this->dataIn($conversation);

        if (! $data['present']) {
            return;
        }

        $permissions = [];
        $tools = [];
        // Реестр берётся здесь, а не в конструкторе: сборка инструментов нужна только при проверке передачи.
        $registry = app(ToolRegistry::class);

        foreach ($data['tools'] as $name => $succeeded) {
            $tool = $registry->get((string) $name);

            if ($tool === null) {
                // Инструмент, которого уже нет: проверить права по нему нечем, а раз он отдавал данные — не передаём.
                if ($succeeded) {
                    $this->refuse($conversation, $sender, $recipient, 'unknown_tool', [(string) $name],
                        'В диалоге есть данные, права на которые проверить нельзя, поэтому передать его можно только администратору.');
                }

                continue;
            }

            $tools[] = $tool;

            if (! $tool->authorized($recipient)) {
                foreach ($tool->definition()->requiredPermissions as $permission) {
                    $permissions[$permission] = PermissionCatalog::label($permission);
                }

                $permissions = $permissions === [] ? [$name => 'раздел, закрытый для получателя'] : $permissions;
            }
        }

        // Графики и виджеты без единого вызова инструмента — всё равно цифры продаж.
        if ($data['tools'] === [] && ! $recipient->can('module.analytics')) {
            $permissions['module.analytics'] = PermissionCatalog::label('module.analytics');
        }

        if ($permissions !== []) {
            $this->refuse($conversation, $sender, $recipient, 'missing_permission', array_keys($permissions), sprintf(
                'Диалог не передан: у получателя нет доступа к данным, которые в нём есть (%s). Передайте его сотруднику с такими правами или обратитесь к администратору.',
                implode(', ', array_values($permissions)),
            ));
        }

        $scopes = [[CategoryScope::forUser($sender), CategoryScope::forUser($recipient)]];

        foreach ($tools as $tool) {
            if ($tool instanceof BaseTool) {
                $scopes[] = [$tool->allowedCategories($sender), $tool->allowedCategories($recipient)];
            }
        }

        // Область доступа сравнивается целиком (DATA-006): магазины — так же, как категории. Получатель, ограниченный
        // магазинами, не получает диалог отправителя, видевшего больше его магазинов (или всю сеть).
        $senderStores = AccessScope::forUser($sender)->stores;
        $recipientStores = AccessScope::forUser($recipient)->stores;

        if ($recipientStores !== null && ($senderStores === null || array_diff($senderStores, $recipientStores) !== [])) {
            $this->refuse($conversation, $sender, $recipient, 'category_scope', [],
                'Диалог не передан: получателю доступны только отдельные магазины, а в диалоге могут быть данные по другим. '
                .'Передать такой диалог можно тому, кому доступны все ваши магазины, или администратору.');
        }

        foreach ($scopes as [$senderCategories, $recipientCategories]) {
            if ($recipientCategories === null) {
                continue;
            }

            if ($senderCategories === null || array_diff($senderCategories, $recipientCategories) !== []) {
                $this->refuse($conversation, $sender, $recipient, 'category_scope', [],
                    'Диалог не передан: получателю доступны только отдельные категории товаров, а в диалоге могут быть данные по другим. '
                    .'Передать такой диалог можно тому, кому доступны все ваши категории, или администратору.');
            }
        }
    }

    /**
     * Какие данные есть в диалоге: вызовы инструментов, графики, виджеты.
     *
     * @return array{present: bool, tools: array<string, bool>} tools: имя инструмента — был ли у него успешный результат
     */
    private function dataIn(Conversation $conversation): array
    {
        $present = false;
        $tools = [];

        foreach ($conversation->messages()->get(['id', 'meta']) as $message) {
            $meta = is_array($message->meta) ? $message->meta : [];

            if (! empty($meta['chart']) || ! empty($meta['widgets'])) {
                $present = true;
            }

            foreach ((array) ($meta['tool_calls'] ?? []) as $call) {
                $present = true;
                $name = is_array($call) ? (string) ($call['name'] ?? '') : '';

                // Вызов без имени не опознать: он считается неизвестным инструментом с результатом.
                $result = is_array($call) ? ($call['result'] ?? null) : null;
                $succeeded = $name === '' || ! is_array($result) || ($result['success'] ?? true) !== false;
                $tools[$name] = ($tools[$name] ?? false) || $succeeded;
            }
        }

        return ['present' => $present, 'tools' => $tools];
    }

    /**
     * Отказать в передаче: след в журнале (без содержимого сообщений) и объяснение отправителю.
     *
     * @param  list<string>  $details  права или инструменты, из-за которых отказано
     *
     * @throws ValidationException
     */
    private function refuse(Conversation $conversation, User $sender, User $recipient, string $reason, array $details, string $message): never
    {
        Log::warning('Передача диалога отклонена: у получателя недостаточно прав', [
            'conversation_id' => $conversation->getKey(),
            'sender_id' => $sender->getKey(),
            'sender_role' => $this->rolesOf($sender),
            'recipient_id' => $recipient->getKey(),
            'recipient_role' => $this->rolesOf($recipient),
            'reason' => $reason,
            'details' => $details,
        ]);

        throw ValidationException::withMessages(['recipient_id' => $message]);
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
