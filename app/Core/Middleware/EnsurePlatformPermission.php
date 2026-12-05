<?php

namespace App\Core\Middleware;

use App\Core\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null || $user->user_type !== 'platform' || ! $user->is_active) {
            return ApiResponse::error('Platform administrator access required.', 403, 'PLATFORM_ACCESS_DENIED');
        }

        if (! $user->hasPlatformPermission($permission)) {
            return ApiResponse::error('Insufficient platform permission.', 403, 'FORBIDDEN_PERMISSION');
        }

        return $next($request);
    }
}
