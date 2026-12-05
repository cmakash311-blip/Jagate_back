<?php

namespace App\Core\Middleware;

use App\Core\Support\ApiResponse;
use App\Modules\Platform\Models\Society;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSocietyPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        /** @var Society|null $society */
        $society = $request->attributes->get('active_society');

        if ($user === null || $society === null) {
            return ApiResponse::error('Active society context required.', 403, 'TENANT_CONTEXT_MISSING');
        }

        $allowed = explode('|', $permission);
        foreach ($allowed as $slug) {
            if ($user->hasSocietyPermission($society->id, trim($slug))) {
                return $next($request);
            }
        }

        return ApiResponse::error(
            "Insufficient society permissions ({$permission}).",
            403,
            'SOCIETY_PERMISSION_DENIED'
        );
    }
}

