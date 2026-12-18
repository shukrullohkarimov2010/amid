<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DashboardFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Постоянный дашборд пользователя.
 *
 * В самой записи — название и владелец. Состав виджетов хранится версиями (`DashboardVersion`): текущая — последняя
 * по номеру. В версии лежат спецификации виджетов, а не числа: при открытии виджеты считаются заново по правам смотрящего.
 *
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Dashboard extends Model
{
    /** @use HasFactory<DashboardFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['user_id', 'title', 'description'];

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<DashboardVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DashboardVersion::class)->orderByDesc('number');
    }

    /** @return HasOne<DashboardVersion, $this> */
    public function currentVersion(): HasOne
    {
        return $this->hasOne(DashboardVersion::class)->latestOfMany('number');
    }

    /** @return HasMany<DashboardShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(DashboardShare::class);
    }

    /**
     * Дашборды, которые пользователь вправе открыть: свои и открытые ему лично или его ролью.
     *
     * @param  Builder<Dashboard>  $query
     * @return Builder<Dashboard>
     */
    public function scopeAccessibleTo(Builder $query, User $user): Builder
    {
        $roles = $user->getRoleNames()->all();

        return $query->where(function (Builder $inner) use ($user, $roles): void {
            $inner->where('user_id', $user->getKey())
                ->orWhereHas('shares', function (Builder $share) use ($user, $roles): void {
                    $share->where(function (Builder $who) use ($user, $roles): void {
                        $who->where('user_id', $user->getKey())
                            ->orWhereIn('role_name', $roles);
                    });
                });
        });
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->getKey();
    }
}
