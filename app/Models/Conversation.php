<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A single chat thread, owned by one user and holding an ordered list of messages.
 *
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property Carbon|null $last_message_at
 * @property Carbon|null $pinned_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use HasFactory;

    /** Longest auto-generated title before it gets an ellipsis. */
    private const TITLE_LENGTH = 60;

    /** Кэш на запрос: есть ли колонка pinned_at (миграцию могли ещё не применить). */
    private static ?bool $pinningSupported = null;

    protected $fillable = [
        'user_id',
        'title',
        'last_message_at',
        'pinned_at',
    ];

    protected function casts(): array
    {
        return [
            'last_message_at' => 'datetime',
            'pinned_at' => 'datetime',
        ];
    }

    /**
     * Применена ли миграция закрепления. Пока нет — чат работает, а закрепление недоступно.
     */
    public static function supportsPinning(): bool
    {
        return self::$pinningSupported ??= Schema::hasColumn((new self)->getTable(), 'pinned_at');
    }

    /**
     * Сбросить кэш проверки колонки (после смены схемы, в тестах).
     */
    public static function forgetPinningSupport(): void
    {
        self::$pinningSupported = null;
    }

    /**
     * Derive a sidebar title from the first user message, the way ChatGPT does.
     */
    public static function titleFrom(string $query): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $query) ?? '');

        return $title === ''
            ? 'Новый чат'
            : Str::limit($title, self::TITLE_LENGTH);
    }

    /**
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /**
     * Newest activity first, falling back to creation time for empty threads.
     *
     * @param  Builder<Conversation>  $query
     * @return Builder<Conversation>
     */
    public function scopeRecentFirst(Builder $query): Builder
    {
        return $query->orderByRaw('COALESCE(last_message_at, created_at) DESC')->orderByDesc('id');
    }

    /** @return BelongsTo<User, Conversation> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<ChatMessage> */
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class)->orderBy('id');
    }
}
