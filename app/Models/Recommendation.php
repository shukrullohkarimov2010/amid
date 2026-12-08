<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Выданная рекомендация: что и где агент посоветовал, и по каким числам.
 *
 * Хранится не текст ответа, а разобранный совет: пара товар — магазин,
 * причина недобора, действие и числа на момент совета. Текст пересказать
 * можно, а перемерить — нет.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $product_name
 * @property string|null $sku
 * @property string|null $category
 * @property string $warehouse
 * @property string $cause
 * @property string $action
 * @property float $shortfall
 * @property float $fact
 * @property float $expected
 * @property string $period_start
 * @property string $period_end
 */
class Recommendation extends Model
{
    protected $fillable = [
        'user_id',
        'product_name',
        'sku',
        'category',
        'warehouse',
        'cause',
        'action',
        'shortfall',
        'fact',
        'expected',
        'period_start',
        'period_end',
    ];

    protected $casts = [
        'shortfall' => 'float',
        'fact' => 'float',
        'expected' => 'float',
        // Даты витрины — именно даты: приведение к datetime добавило бы
        // время, которого в них нет, и сдвинуло бы границу окна на часовой пояс.
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ключ пары для сопоставления с данными витрины. */
    public function pairKey(): string
    {
        return $this->product_name.'|'.$this->warehouse;
    }
}
