<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Категория витрины, закреплённая за пользователем.
 *
 * @property int $id
 * @property int $user_id
 * @property string $category
 */
final class UserCategory extends Model
{
    /** @use HasFactory<UserCategoryFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['user_id', 'category'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
