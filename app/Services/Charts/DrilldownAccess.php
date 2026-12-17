<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\Models\User;
use App\Services\Authorization\AccessScope;

/**
 * Область доступа окон детализации (клик по строке таблицы: «по магазинам», «чего не хватает», «что залежалось»).
 *
 * Окна считает витрина запросом, а не языковая модель, поэтому права действуют на самом запросе: область пользователя
 * (категории и магазины, контракт C2) берётся один раз на обращение и ставится вокруг расчёта явно, а не угадывается
 * из текущего запроса. Название магазина приходит от клиента: назвать чужой магазин значит получить отказ, а не пустой
 * перечень, который читался бы как «в магазине всего хватает».
 *
 * Право `module.analytics` здесь не проверяется намеренно: окно «по магазинам» открыто для ролей без аналитики по
 * решению пользователя (D-012, вопрос Q9 = Б). Сужают только категории и магазины.
 */
final class DrilldownAccess
{
    public const OUTSIDE_STORES_MESSAGE = 'Этот магазин вне вашей области доступа. Это не значит, что в нём нет данных: обратитесь к администратору, если он должен быть вам виден.';

    /**
     * Область пользователя; при заданных категориях (их вычислил инструмент остатков поверх закреплённых) — с ними.
     *
     * @param  list<string>|null  $categories
     */
    public static function scope(?User $user, ?array $categories = null): AccessScope
    {
        return $categories === null ? AccessScope::forUser($user) : AccessScope::of($user, $categories);
    }

    /**
     * Входит ли названный магазин в область. Без ограничения по магазинам доступны все.
     */
    public static function storeAllowed(AccessScope $scope, string $store): bool
    {
        return $scope->stores === null || in_array($store, $scope->stores, true);
    }

    /**
     * Что сообщить окну об ограничении: окно не должно выдавать часть данных за целое.
     *
     * @return array{limited: bool, stores_count: ?int, categories_count: ?int}
     */
    public static function describe(AccessScope $scope): array
    {
        return [
            'limited' => $scope->isRestricted(),
            'stores_count' => $scope->stores === null ? null : count($scope->stores),
            'categories_count' => $scope->categories === null ? null : count($scope->categories),
        ];
    }
}
