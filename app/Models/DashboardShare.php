<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DashboardShareFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Открытие дашборда: пользователю ИЛИ роли целиком. `can_edit` — можно менять состав виджетов.
 *
 * Данные от записи не зависят: виджеты каждый раз считаются по правам того, кто смотрит.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property int|null $user_id
 * @property string|null $role_name
 * @property bool $can_edit
 */
final class DashboardShare extends Model
{
    /** @use HasFactory<DashboardShareFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['dashboard_id', 'user_id', 'role_name', 'can_edit'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['can_edit' => 'boolean'];
    }

    /** @return BelongsTo<Dashboard, $this> */
    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(Dashboard::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Относится ли запись к пользователю: лично ему или к одной из его ролей.
     */
    public function concerns(User $user): bool
    {
        if ($this->user_id !== null) {
            return (int) $this->user_id === (int) $user->getKey();
        }

        return $this->role_name !== null && $user->hasRole($this->role_name);
    }
}
