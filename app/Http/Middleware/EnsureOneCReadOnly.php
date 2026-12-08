<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

final class EnsureOneCReadOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('one-c/test')) {
            return $next($request);
        }

        $methodOverride = strtolower((string) $request->input('_method', ''));

        if (in_array($methodOverride, config('one-c.forbidden_http_methods', ['post', 'put', 'patch', 'delete']), true)) {
            Log::warning('1C READ-ONLY VIOLATION ATTEMPT', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'method' => $methodOverride,
                'url' => $request->fullUrl(),
                'ip' => $request->ip(),
                'timestamp' => now()->toIso8601String(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Операция запрещена: режим только для чтения.',
            ], 403);
        }

        return $next($request);
    }
}
