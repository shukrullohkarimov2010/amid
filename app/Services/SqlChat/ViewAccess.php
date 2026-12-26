<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Authorization\RoleCategoryAccess;
use App\Support\PermissionCatalog;
use Illuminate\Support\Facades\Auth;

/**
 * Что открыто роли в SQL-чате. Каждое представление относится к разделу на странице «Роли и права», а раздел задаёт
 * и само право, и категории, выбранные для него.
 *
 * Остатки, движения, списания, перемещения и пересчёты — «Остатки и склады»; справочник товаров сам по себе —
 * «Номенклатура»; остальное — «Аналитика продаж». Справочники товаров и магазинов рядом с другими данными отдельного
 * права не требуют. Проводки, касса, банк и налоги ни к одному разделу не относятся: их видит только администратор.
 */
final class ViewAccess
{
    public const ANALYTICS = 'module.analytics';

    public const NOMENCLATURE = 'module.nomenclature';

    public const WAREHOUSE = 'module.warehouse';

    public const WAREHOUSE_VIEWS = [
        'stock', 'stock_coverage', 'writeoffs', 'transfers', 'stock_movements', 'recounts', 'inventory_counts', 'stock_surpluses', 'pending_differences',
        'transfer_orders', 'warehouse_orders', 'assembly', 'accounting_writeoffs', 'accounting_transfers', 'material_issues',
        'retail_inbound_surplus', 'expected_goods', 'organization_stock', 'organization_movements',
    ];

    /** Закупки и перемещения одной таблицей: нужны оба права. */
    private const MIXED_VIEWS = ['store_supplies'];

    /** Свойства товара без продаж и остатков. */
    private const PRODUCT_VIEWS = ['barcodes', 'packaging', 'product_segments'];

    /**
     * Деньги компании: оплата труда, расчёты с владельцами, касса, банк и налоги. Права для них на странице ролей нет,
     * поэтому открыты только администратору.
     */
    public const ADMIN_VIEWS = [
        'ledger', 'cash_in_documents', 'cash_in_lines', 'cash_out_documents', 'cash_out_lines', 'retail_cash_in', 'retail_cash_out',
        'bank_receipts', 'bank_receipt_lines', 'cash_in_transit', 'cash_movements', 'cash_register_money', 'input_vat', 'vat_sales_book',
    ];

    private const DICTIONARY_VIEWS = ['products', 'stores'];

    private static ?User $actor = null;

    /**
     * Чей вопрос выполняется: в очереди вошедшего пользователя нет. null — снова вошедший пользователь.
     */
    public static function actingAs(?User $user): void
    {
        self::$actor = $user;
    }

    public static function actor(): ?User
    {
        $user = self::$actor ?? Auth::user();

        return $user instanceof User ? $user : null;
    }

    public static function hasAnyData(User $user): bool
    {
        return $user->hasRole('admin') || $user->can(self::ANALYTICS) || $user->can(self::NOMENCLATURE) || $user->can(self::WAREHOUSE);
    }

    /**
     * Права, по которым читаются эти представления.
     *
     * @param  list<string>  $views
     * @return list<string>
     */
    public static function permissionsFor(array $views): array
    {
        $facts = array_diff($views, self::DICTIONARY_VIEWS);

        if ($facts === []) {
            return in_array('products', $views, true) ? [self::NOMENCLATURE] : [];
        }

        return array_values(array_unique(array_merge(...array_values(array_map(static fn (string $view): array => match (true) {
            in_array($view, self::MIXED_VIEWS, true) => [self::ANALYTICS, self::WAREHOUSE],
            in_array($view, self::WAREHOUSE_VIEWS, true) => [self::WAREHOUSE],
            in_array($view, self::PRODUCT_VIEWS, true) => [self::NOMENCLATURE],
            default => [self::ANALYTICS],
        }, $facts)))));
    }

    /**
     * @param  list<string>  $views
     */
    public static function allows(?User $user, array $views): bool
    {
        if ($user === null || $user->hasRole('admin')) {
            return true;
        }

        if (array_intersect($views, self::ADMIN_VIEWS) !== []) {
            return false;
        }

        foreach (self::permissionsFor($views) as $permission) {
            if (! $user->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $views
     * @param  bool  $forAnswer  запрос ответа на вопрос, а не служебная проверка названий: только тогда чтение одного
     *                           справочника товаров требует права «Номенклатура» и хотя бы одной открытой категории
     * @param  AccessScope|null  $scope  область пользователя — для проверки, что категории вообще остались
     *
     * @throws SqlAccessDeniedException
     */
    public static function assert(?User $user, array $views, bool $forAnswer = false, ?AccessScope $scope = null): void
    {
        if ($user === null || $user->hasRole('admin')) {
            return;
        }

        if (! self::hasAnyData($user)) {
            throw SqlAccessDeniedException::noAnalytics();
        }

        if (array_intersect($views, self::ADMIN_VIEWS) !== []) {
            throw SqlAccessDeniedException::adminOnly();
        }

        if (! $forAnswer && array_diff($views, self::DICTIONARY_VIEWS) === []) {
            return;
        }

        foreach (self::permissionsFor($views) as $permission) {
            if (! $user->can($permission)) {
                throw SqlAccessDeniedException::noPermission(PermissionCatalog::label($permission));
            }
        }

        // Пустой список категорий дал бы «нет данных», хотя данные есть: человеку нужно сказать про доступ.
        if ($forAnswer && $scope !== null && self::permissionsFor($views) !== [] && self::scope($user, $views, $scope)->categories === []) {
            throw SqlAccessDeniedException::noCategories();
        }
    }

    /**
     * Область пользователя, суженная категориями, выбранными для прав этих представлений. Категории права «Аналитика
     * продаж» и закреплённые за пользователем уже в самой области (CategoryScope).
     *
     * @param  list<string>  $views
     */
    public static function scope(?User $user, array $views, AccessScope $scope): AccessScope
    {
        if ($user === null || $user->hasRole('admin')) {
            return $scope;
        }

        $categories = $scope->categories;

        foreach (self::permissionsFor($views) as $permission) {
            $limit = $permission === self::ANALYTICS ? null : RoleCategoryAccess::forUser($user, $permission);

            if ($limit !== null) {
                $categories = $categories === null ? $limit : array_values(array_intersect($categories, $limit));
            }
        }

        return new AccessScope($categories, $scope->stores);
    }
}
