<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $document_id
 * @property int $index
 * @property string $content
 * @property string $embedding
 * @property Carbon|null $created_at
 */
class DocumentChunk extends Model
{
    protected $fillable = [
        'document_id',
        'index',
        'content',
        'embedding',
    ];

    protected function casts(): array
    {
        return [
            'index' => 'integer',
            'document_id' => 'integer',
        ];
    }

    public $timestamps = false;

    /**
     * @return BelongsTo<Document, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /**
     * Get the embedding as an array.
     *
     * @return array<int, float>
     */
    public function getEmbeddingAttribute(string $value): array
    {
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Set the embedding from an array.
     *
     * @param  array<int, float>  $value
     */
    public function setEmbeddingAttribute(array $value): void
    {
        $this->attributes['embedding'] = json_encode($value);
    }
}
