<?php

namespace App\Core\Middleware;

use App\Core\Support\ApiResponse;
use App\Core\Tenancy\TenantContext;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSocietyContext
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly SubscriptionLimitService $limitService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenantContext->clear();

        $user = $request->user();
        if ($user === null) {
            return ApiResponse::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
        }

        if (! $user->is_active) {
            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        $activeMemberships = UserSociety::query()
            ->with(['role', 'society'])
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get();

        if ($activeMemberships->isEmpty()) {
            return ApiResponse::error('No active society membership found.', 403, 'NO_SOCIETY_MEMBERSHIP');
        }

        $headerSocietyId = $request->header('X-Society-ID');
        if ($headerSocietyId !== null && $headerSocietyId !== '') {
            if (! ctype_digit((string) $headerSocietyId)) {
                return ApiResponse::error('Invalid X-Society-ID header.', 422, 'INVALID_SOCIETY_HEADER');
            }
            $membership = $activeMemberships->firstWhere('society_id', (int) $headerSocietyId);
            if ($membership === null) {
                return ApiResponse::error('You do not belong to the requested society.', 403, 'TENANT_ACCESS_DENIED');
            }
        } else {
            if ($activeMemberships->count() > 1) {
                return ApiResponse::error(
                    'Multiple societies assigned. Please select an active society via X-Society-ID.',
                    409,
                    'SOCIETY_SELECTION_REQUIRED'
                );
            }
            $membership = $activeMemberships->first();
        }

        /** @var Society|null $society */
        $society = $membership->society;
        if ($society === null || ! $this->limitService->isSocietyOperational($society)) {
            return ApiResponse::error('Society is inactive or subscription has expired.', 403, 'SOCIETY_SUBSCRIPTION_INACTIVE');
        }

        $this->tenantContext->set($society->id);
        $request->attributes->set('active_society', $society);
        $request->attributes->set('active_membership', $membership);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->tenantContext->clear();
    }
}
