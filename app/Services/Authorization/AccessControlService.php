<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Access Control Service (Control Plane)
 *
 * ТЗ v2.1 Section 7.2 — Module B
 *
 * Authorization decisions are made ENTIRELY outside the LLM.
 * The model never decides who can access what data.
 * This service acts as the control plane, separate from the data plane (LLM).
 */
final class AccessControlService
{
    /**
     * Check if a user has a specific permission.
     */
    public function check(?User $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->can($permission);
    }

    /**
     * Check if a user has access to a specific module.
     *
     * ТЗ 5.2 — S3: RBAC at module level.
     *
     * @param  string  $module  Module name (e.g., 'nomenclature', 'analytics', 'warehouse', 'knowledge_base')
     */
    public function canAccessModule(?User $user, string $module): bool
    {
        if ($user === null) {
            return false;
        }

        // Administrators have access to all modules.
        if ($user->hasRole('admin')) {
            return true;
        }

        return $user->can("module.{$module}");
    }

    /**
     * Область, в которой лежит личный файл: читает его только владелец.
     */
    public const PRIVATE_SCOPE = 'private';

    /**
     * Модули, чьими именами названы области документов.
     *
     * Документ с областью «analytics» читает тот, кому открыт модуль analytics.
     * Область «knowledge_base» — обычный регламент, он открыт всем, у кого есть
     * сама база знаний.
     *
     * @var list<string>
     */
    private const MODULE_SCOPES = ['knowledge_base', 'nomenclature', 'analytics', 'warehouse'];

    /**
     * Сузить выборку документов до тех, что читатель вправе видеть.
     *
     * Область документа записывалась при индексации и нигде не проверялась:
     * помеченный закрытым документ читали все роли, а личный файл одного
     * пользователя находился поиском у другого. Проверка стоит здесь, в одном
     * месте, потому что читают документы по-разному — поиск по смыслу,
     * список и показ по идентификатору, — и забытый вход обходит остальные.
     *
     * Читатель null — внутренний вызов без пользователя (консоль, очередь):
     * он видит всё, как и прежде. Личный файл не читает никто, кроме
     * владельца, и администратор тоже: файл загружен для разговора владельца.
     *
     * @param  Builder<Document>|Builder<DocumentChunk>|\Illuminate\Database\Query\Builder  $query
     */
    public function restrictToReadableDocuments($query, ?User $reader, string $table = 'documents'): void
    {
        if ($reader === null) {
            return;
        }

        $scopes = $this->readableScopes($reader);

        $query->where(function ($visible) use ($scopes, $reader, $table): void {
            if ($scopes === null) {
                $visible->where("{$table}.access_scope", '<>', self::PRIVATE_SCOPE);
            } else {
                $visible->whereIn("{$table}.access_scope", $scopes);
            }

            $visible->orWhere(function ($own) use ($reader, $table): void {
                $own->where("{$table}.access_scope", self::PRIVATE_SCOPE)
                    ->where("{$table}.created_by", $reader->id);
            });
        });
    }

    /**
     * Вправе ли читатель видеть документ целиком.
     */
    public function canReadDocument(?User $reader, Document $document): bool
    {
        if ($reader === null) {
            return false;
        }

        $scope = (string) $document->access_scope;

        if ($scope === self::PRIVATE_SCOPE) {
            return (int) $document->created_by === (int) $reader->id;
        }

        $scopes = $this->readableScopes($reader);

        return $scopes === null || in_array($scope, $scopes, true);
    }

    /**
     * Области, доступные читателю; null — все, кроме личных.
     *
     * @return list<string>|null
     */
    private function readableScopes(User $reader): ?array
    {
        if ($reader->hasRole('admin')) {
            return null;
        }

        // Документы области «analytics» — отчёты и регламенты по всем данным, а не по категориям. Читателю,
        // чьи данные ограничены закреплёнными категориями, они закрыты, даже если модуль аналитики ему открыт.
        $restricted = CategoryScope::restricts($reader);

        return array_values(array_filter(
            self::MODULE_SCOPES,
            fn (string $module): bool => $reader->can("module.{$module}") && ! ($restricted && $module === 'analytics'),
        ));
    }

    /**
     * Filter data based on user's role (Row-Level Security).
     *
     * ТЗ 7.3 — В.2: Results filtered by role.
     *
     * @template T of array<string, mixed>
     *
     * @param  T  $data  The data to filter
     * @param  User|null  $user  The current user
     * @param  string  $scope  The data scope (e.g., 'sales', 'inventory', 'pricing')
     * @return T The filtered data
     */
    public function applyRowLevelSecurity(array $data, ?User $user, string $scope): array
    {
        if ($user === null) {
            return [];
        }

        // Administrators and category managers see all operational data.
        if ($user->hasAnyRole(['admin', 'category-manager'])) {
            return $data;
        }

        // Regular users see only their department's data
        if ($scope === 'sales' && ! $user->can('view_all_sales')) {
            return array_filter($data, fn (array $row): bool => ($row['department_id'] ?? null) === $user->department_id);
        }

        if ($scope === 'inventory' && ! $user->can('view_all_warehouses')) {
            return array_filter($data, fn (array $row): bool => ($row['warehouse_id'] ?? null) === $user->warehouse_id);
        }

        return $data;
    }

    /**
     * Log an access control event for audit.
     *
     * ТЗ 5.2 — S5: Audit logging.
     *
     * @param  array<string, mixed>  $context
     */
    public function logAccess(?User $user, string $action, string $resource, bool $granted, array $context = []): void
    {
        Log::info('Access control', [
            'user_id' => $user?->id,
            'user_name' => $user?->name,
            'action' => $action,
            'resource' => $resource,
            'granted' => $granted,
            'ip' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'context' => $context,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Get the available modules for a user based on their role.
     *
     * @return array<int, string>
     */
    public function getAvailableModules(?User $user): array
    {
        if ($user === null) {
            return ['chat']; // Only basic chat for unauthenticated
        }

        $modules = [];

        if ($user->can('module.nomenclature')) {
            $modules[] = 'nomenclature';
        }
        if ($user->can('module.analytics')) {
            $modules[] = 'analytics';
        }
        if ($user->can('module.warehouse')) {
            $modules[] = 'warehouse';
        }
        if ($user->can('module.knowledge_base')) {
            $modules[] = 'knowledge_base';
        }

        // Everyone can use chat
        $modules[] = 'chat';

        return $modules;
    }
}
