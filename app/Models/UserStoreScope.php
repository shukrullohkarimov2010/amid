<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserStoreScopeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Уровень иерархии магазинов, доступный пользователю.
 *
 * @property int $id
 * @property int $user_id
 * @property string $scope_type network|region|city|group|store
 * @property string $scope_ref
 */
final class UserStoreScope extends Model
{
    /** @use HasFactory<UserStoreScopeFactory> */
    use HasFactory;

    public const TYPE_NETWORK = 'network';

    public const TYPE_REGION = 'region';

    public const TYPE_CITY = 'city';

    public const TYPE_GROUP = 'group';

    public const TYPE_STORE = 'store';

    /** @var list<string> */
    public const TYPES = [self::TYPE_NETWORK, self::TYPE_REGION, self::TYPE_CITY, self::TYPE_GROUP, self::TYPE_STORE];

    /** @var list<string> */
    protected $fillable = ['user_id', 'scope_type', 'scope_ref'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
