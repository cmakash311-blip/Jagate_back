<?php

namespace App\Core\Middleware;

use App\Core\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
        }

        if (! $user->is_active) {
            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        if ($user->user_type !== 'platform') {
            return ApiResponse::error('Platform administrator access required.', 403, 'PLATFORM_ACCESS_DENIED');
        }

        if (! $user->hasAnyPlatformRole()) {
            return ApiResponse::error('No active platform role assigned.', 403, 'NO_PLATFORM_ROLE');
        }

        return $next($request);
    }
}
