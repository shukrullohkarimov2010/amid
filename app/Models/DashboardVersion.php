<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\DashboardVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Версия дашборда: упорядоченный список спецификаций виджетов. Сохранённая версия не правится — любое изменение
 * состава создаёт новую (номер на единицу больше), а восстановление старой — это новая версия-копия.
 *
 * @property int $id
 * @property int $dashboard_id
 * @property int $number
 * @property list<array<string, mixed>> $widgets
 * @property string|null $note
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class DashboardVersion extends Model
{
    /** @use HasFactory<DashboardVersionFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['dashboard_id', 'number', 'widgets', 'note', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'widgets' => 'array',
        ];
    }

    /** @return BelongsTo<Dashboard, $this> */
    public function dashboard(): BelongsTo
    {
        return $this->belongsTo(Dashboard::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
