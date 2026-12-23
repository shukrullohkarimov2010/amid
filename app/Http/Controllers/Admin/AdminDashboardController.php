<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatRequestLog;
use App\Models\Department;
use App\Models\User;
use App\Support\DateLabel;
use Illuminate\View\View;

final class AdminDashboardController extends Controller
{
    public function __invoke(): View
    {
        return view('admin.dashboard', [
            'stats' => [
                'users' => User::query()->count(),
                'departments' => Department::query()->count(),
                'requests_today' => ChatRequestLog::query()->where('created_at', '>=', DateLabel::startOfToday())->count(),
                'requests_total' => ChatRequestLog::query()->count(),
            ],
            'users' => User::query()->with(['department', 'roles'])->latest()->limit(8)->get(),
            'departments' => Department::query()->withCount('users')->orderBy('name')->get(),
            'requests' => ChatRequestLog::query()->with(['department', 'user'])->latest()->limit(10)->get(),
        ]);
    }
}
