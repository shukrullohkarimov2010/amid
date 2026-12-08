<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\DatabaseAccessStatus;
use App\Models\DatabaseAccessRequest;
use App\Models\User;

/**
 * Кто и что вправе делать с запросом на подключение базы.
 *
 * Видят запрос администратор и тот, кто его подал: чужие запросы
 * сотруднику не видны. Отвечает на запрос и отзывает подключение
 * только администратор.
 */
final class DatabaseAccessRequestPolicy
{
    public function view(User $user, DatabaseAccessRequest $request): bool
    {
        return $user->hasRole('admin') || $this->isAuthor($user, $request);
    }

    /** Отменить может только автор и только пока запрос ждёт решения. */
    public function cancel(User $user, DatabaseAccessRequest $request): bool
    {
        return $this->isAuthor($user, $request) && $request->status === DatabaseAccessStatus::Pending;
    }

    public function answer(User $user, DatabaseAccessRequest $request): bool
    {
        return $user->hasRole('admin');
    }

    public function revoke(User $user, DatabaseAccessRequest $request): bool
    {
        return $user->hasRole('admin');
    }

    private function isAuthor(User $user, DatabaseAccessRequest $request): bool
    {
        return (int) $request->requester_id === (int) $user->getKey();
    }
}
