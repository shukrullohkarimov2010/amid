<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;

/**
 * Области данных, которые пользователь вправе видеть в ответе, — для проверки ответа на утечку.
 *
 * Правило одно на все входы в чат: в диалоге, в запросе «спросить» и в задании очереди. Раньше оно жило
 * закрытым методом одного контроллера, и остальные входы проверяли ответ не теми областями — или не проверяли вовсе.
 */
final class AccessibleScopes
{
    /**
     * @return list<string>
     */
    public function for(User $user): array
    {
        if ($user->hasRole('admin')) {
            return ['*'];
        }

        $scopes = [];

        if ($user->hasRole('category-manager')) {
            $scopes[] = 'all_regions';
            $scopes[] = 'inventory';
        } elseif ($user->hasAnyRole(['marketer', 'financial-analyst'])) {
            $scopes[] = 'all_regions';
            $scopes[] = 'sales';
        } else {
            $scopes[] = $user->region ?? 'default';
        }

        if ($user->can('view_all_sales')) {
            $scopes[] = 'sales';
        }

        if ($user->can('view_all_warehouses')) {
            $scopes[] = 'inventory';
        }

        return array_values(array_unique($scopes));
    }
}
