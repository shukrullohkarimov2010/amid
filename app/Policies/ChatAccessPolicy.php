<?php

namespace App\Policies;

use App\Models\Department;
use App\Models\User;

final class ChatAccessPolicy
{
    public function view(User $user, Department $department): bool
    {
        return $user->hasRole('admin') || $user->department_id === $department->id;
    }
}
