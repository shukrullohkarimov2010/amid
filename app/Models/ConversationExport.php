<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Диалог, переданный одним пользователем другому.
 *
 * Хранит снимок переписки на момент передачи: сообщения вместе с meta,
 * где лежат график и виджеты каждого ответа. Пересчитать их заново нельзя —
 * витрина к моменту открытия уже другая, и числа под теми же словами
 * разошлись бы с тем, что обсуждали.
 *
 * @property int $id
 * @property int|null $conversation_id
 * @property int $sender_id
 * @property int $recipient_id
 * @property string $title
 * @property string|null $sender_role
 * @property string|null $recipient_role
 * @property array<string, mixed> $payload
 * @property Carbon|null $revoked_at
 * @property Carbon|null $read_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ConversationExport extends Model
{
    protected $fillable = [
        'conversation_id',
        'sender_id',
        'recipient_id',
        'title',
        'sender_role',
        'recipient_role',
        'payload',
        'revoked_at',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'revoked_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, ConversationExport> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** @return BelongsTo<User, ConversationExport> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /** @return BelongsTo<Conversation, ConversationExport> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }

    /**
     * Отметить, что получатель открыл диалог.
     *
     * Отметку ставит только получатель: отправитель заходит в свою же
     * передачу, чтобы вспомнить, что именно он отправил, и это не значит,
     * что её увидел адресат. Первый просмотр не переписывается вторым —
     * отправителя интересует, дошло ли, а не когда открывали в последний раз.
     */
    public function markReadBy(User $user): void
    {
        if ($this->isRead() || (int) $this->recipient_id !== (int) $user->getKey()) {
            return;
        }

        $this->forceFill(['read_at' => now()])->save();
    }

    /**
     * Сообщения снимка.
     *
     * Возвращаются в том виде, в каком легли: роль, текст, meta с графиком
     * и виджетами, время. Ничего не досчитывается — снимок неизменен
     * по устройству.
     *
     * @return list<array<string, mixed>>
     */
    public function messages(): array
    {
        $messages = $this->payload['messages'] ?? [];

        return is_array($messages) ? array_values($messages) : [];
    }

    /**
     * Переданные этому пользователю и не отозванные.
     *
     * @param  Builder<ConversationExport>  $query
     * @return Builder<ConversationExport>
     */
    public function scopeReceivedBy(Builder $query, User $user): Builder
    {
        return $query->where('recipient_id', $user->getKey())->whereNull('revoked_at');
    }

    /**
     * @param  Builder<ConversationExport>  $query
     * @return Builder<ConversationExport>
     */
    public function scopeSentBy(Builder $query, User $user): Builder
    {
        return $query->where('sender_id', $user->getKey());
    }
}
