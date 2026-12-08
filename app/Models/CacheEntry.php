<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $original_query
 * @property string $query_embedding
 * @property string $response
 * @property string $type
 * @property array<string, mixed> $metadata
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CacheEntry extends Model
{
    protected $fillable = [
        'original_query',
        'user_id',
        'query_embedding',
        'response',
        'type',
        'metadata',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * Accessor/mutator for the query_embedding column.
     * Converts between JSON string (DB) and array (PHP).
     *
     * @return Attribute<array<int, float>, array<int, float>>
     */
    protected function queryEmbedding(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): array => json_decode($value ?? '[]', true) ?: [],
            set: fn (array $value): string => json_encode($value),
        );
    }

    /**
     * Virtual accessor for embedding (reads from query_embedding column).
     *
     * Читателя у него сейчас нет: семантический кэш, ради которого он
     * заводился, был написан целиком и не подключён ни к одному маршруту —
     * его удалили как мёртвый код. Сама таблица осталась: её размер
     * показывает /api/v1/health, и она пригодится, если кэш вернут.
     *
     * @return Attribute<array<int, float>, never>
     */
    protected function embedding(): Attribute
    {
        return Attribute::make(
            get: fn (): array => json_decode($this->attributes['query_embedding'] ?? '[]', true) ?: [],
        );
    }

    /**
     * Scope for non-expired entries.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeActive($query)
    {
        return $query->where('expires_at', '>', now());
    }
}
