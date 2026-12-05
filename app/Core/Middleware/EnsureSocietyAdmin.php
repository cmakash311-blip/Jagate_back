<?php

namespace App\Core\Middleware;

use App\Core\Support\ApiResponse;
use App\Modules\Platform\Models\UserSociety;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSocietyAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var UserSociety|null $membership */
        $membership = $request->attributes->get('active_membership');

        if ($membership === null || $membership->role?->slug !== 'society_admin') {
            return ApiResponse::error('Society administrator permission required.', 403, 'SOCIETY_ADMIN_REQUIRED');
        }

        return $next($request);
    }
}
