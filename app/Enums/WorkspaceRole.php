<?php

declare(strict_types=1);

namespace App\Enums;

enum WorkspaceRole: string
{
    case Admin = 'admin';
    case CategoryManager = 'category-manager';
    case Client = 'client';
    case Marketer = 'marketer';
    case FinancialAnalyst = 'financial-analyst';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Администратор',
            self::CategoryManager => 'Категорийный менеджер',
            self::Client => 'Заказчик',
            self::Marketer => 'Маркетолог',
            self::FinancialAnalyst => 'Финансовый аналитик',
        };
    }

    /** Русские названия ролей по их внутренним именам («category-manager, client»); незнакомая роль остаётся как есть. */
    public static function titlesFor(string $names): string
    {
        return implode(', ', array_map(static fn (string $name): string => self::tryFrom(trim($name))?->label() ?? trim($name), explode(',', $names)));
    }

    public function routeName(): string
    {
        return match ($this) {
            self::Admin => 'dashboard',
            self::CategoryManager => 'workspace.category-manager',
            self::Client => 'workspace.client',
            self::Marketer => 'workspace.marketer',
            self::FinancialAnalyst => 'workspace.financial-analyst',
        };
    }

    /**
     * @return array<int, self>
     */
    public static function publicRegistrationRoles(): array
    {
        // Открытая регистрация выдаёт только роли, разрешённые настройкой
        // auth.public_registration_roles. Пустая или неверная настройка не
        // открывает ничего лишнего: остаётся роль заказчика, роль администратора
        // не выдаётся никогда.
        $allowed = (array) config('auth.public_registration_roles', ['client']);

        $roles = array_values(array_filter(
            [self::CategoryManager, self::Client, self::Marketer, self::FinancialAnalyst],
            static fn (self $role): bool => in_array($role->value, $allowed, true),
        ));

        return $roles === [] ? [self::Client] : $roles;
    }
}
