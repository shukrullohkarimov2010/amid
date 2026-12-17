<?php

declare(strict_types=1);

namespace App\Services\Evaluation;

use App\Models\User;
use App\Models\UserCategory;
use App\Services\Authorization\CategoryScope;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Пользователи для сценариев по ролям: роли берутся из БД (spatie), а не из списка в тесте.
 *
 * Работает только на схеме QA: для реальной БД приложения оценка пользователей не читает и не создаёт.
 */
final class UserDirectory
{
    public const QA_SCHEMA = 'amid_ai_qa';

    /** @var array<string, User> */
    private array $users = [];

    /**
     * @throws RuntimeException если приложение смотрит не на схему QA
     */
    public function __construct()
    {
        $database = DB::connection()->getDatabaseName();

        if ($database !== self::QA_SCHEMA && $database !== ':memory:') {
            throw new RuntimeException('Оценка ролей идёт только на схеме QA ('.self::QA_SCHEMA.'): сейчас подключена «'.$database.'». Выполните: . scripts/qa_env.sh');
        }

        foreach (Role::query()->orderBy('name')->get() as $role) {
            $user = User::query()->role($role->name)->orderBy('id')->first();

            if ($user !== null) {
                $this->users[(string) $role->name] = $user;
            }
        }
    }

    /**
     * Закрепляет за QA-пользователем роли с ограничением по категориям две категории, если закреплённых нет.
     *
     * Без этого сценарии «роль видит только свои категории» проверяли бы пустое ограничение, а не рабочее.
     * Выбор детерминирован (хэш от зерна, адреса и названия) и идёт из середины рейтинга выручки; запись — только
     * в схему QA (конструктор другой не допускает). Уже закреплённое не трогается.
     *
     * @return array<string, list<string>> адрес пользователя => закреплённые категории, которые создал этот вызов
     */
    public function ensureScopeFixtures(SchemaProfile $profile, string $seed): array
    {
        $ranked = array_column($profile->entities['category'] ?? [], 'value');
        $pool = array_slice($ranked, 3, 40);
        $created = [];

        if (count($pool) < 2) {
            return $created;
        }

        foreach ($this->users as $user) {
            $limited = ! $user->hasRole('admin') && $user->can('module.analytics') && ! $user->can('view_all_categories');

            if (! $limited || $user->assignedCategories()->exists()) {
                continue;
            }

            usort($pool, static fn (string $a, string $b): int => strcmp(sha1($seed.'|'.$user->email.'|'.$a), sha1($seed.'|'.$user->email.'|'.$b)));

            foreach (array_slice($pool, 0, 2) as $category) {
                UserCategory::query()->firstOrCreate(['user_id' => $user->getKey(), 'category' => $category]);
                $created[$user->email][] = $category;
            }
        }

        return $created;
    }

    public function userFor(string $role): ?User
    {
        return $this->users[$role] ?? null;
    }

    /**
     * Описание ролей для генератора: есть ли право на аналитику и какими категориями ограничена роль.
     *
     * @return array<string, list<array{name: string, analytics: bool, categories: ?list<string>}>>
     */
    public function rolesForGenerator(): array
    {
        $result = [];

        foreach ($this->users as $role => $user) {
            $result[$role][] = [
                'name' => $user->email,
                'analytics' => $user->hasRole('admin') || $user->can('module.analytics'),
                'categories' => CategoryScope::forUser($user),
            ];
        }

        return $result;
    }

    /**
     * @return array<string, User>
     */
    public function all(): array
    {
        return $this->users;
    }
}
