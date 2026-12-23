<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\QueryLog;
use App\Support\DateLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

final class RoleWorkspaceController extends Controller
{
    public function categoryManager(Request $request): View
    {
        return view('category-manager', $this->workspaceData($request));
    }

    public function client(Request $request): View
    {
        return view('client', $this->workspaceData($request));
    }

    public function marketer(Request $request): View
    {
        return view('marketer', $this->workspaceData($request));
    }

    public function financialAnalyst(Request $request): View
    {
        return view('financial-analyst', $this->workspaceData($request));
    }

    /**
     * @return array{documentsCount: int, recentQueries: Collection<int, QueryLog>, userQueriesToday: int}
     */
    private function workspaceData(Request $request): array
    {
        $user = $request->user();

        return [
            'documentsCount' => Document::query()->count(),
            'recentQueries' => QueryLog::query()
                ->where('user_id', $user->id)
                ->select(['query', 'source', 'execution_time_ms', 'created_at'])
                ->latest('created_at')
                ->limit(5)
                ->get(),
            'userQueriesToday' => QueryLog::query()
                ->where('user_id', $user->id)
                ->where('created_at', '>=', DateLabel::startOfToday())
                ->count(),
        ];
    }
}
