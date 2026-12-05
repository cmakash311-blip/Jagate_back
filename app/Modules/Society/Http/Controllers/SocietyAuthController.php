<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\LoginHistory;
use App\Modules\Platform\Models\UserSociety;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class SocietyAuthController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:180'], // email or +91 mobile
            'password' => ['required', 'string'],
        ]);

        $rawIdentifier = trim($validated['identifier']);
        $userQuery = User::query();

        if (str_contains($rawIdentifier, '@')) {
            $userQuery->where('email', strtolower($rawIdentifier));
            $maskedIdentifier = IndianFormats::maskEmail($rawIdentifier) ?? 'unknown';
        } else {
            try {
                $normalized = IndianFormats::normalizeMobile($rawIdentifier);
            } catch (\InvalidArgumentException) {
                return ApiResponse::error('Invalid credentials.', 401, 'INVALID_CREDENTIALS');
            }
            $userQuery->where('phone', $normalized);
            $maskedIdentifier = IndianFormats::maskPhone($normalized) ?? 'unknown';
        }

        $user = $userQuery->first();
        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            LoginHistory::create([
                'user_id' => $user?->id,
                'identifier' => $maskedIdentifier,
                'channel' => 'society_web',
                'status' => 'failed',
                'failure_reason' => 'invalid_credentials',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            return ApiResponse::error('Invalid credentials.', 401, 'INVALID_CREDENTIALS');
        }

        if (! $user->is_active) {
            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        $memberships = $this->loadActiveMemberships($user);
        if ($memberships->isEmpty()) {
            return ApiResponse::error('No active society membership found.', 403, 'NO_SOCIETY_MEMBERSHIP');
        }

        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        LoginHistory::create([
            'user_id' => $user->id,
            'identifier' => $maskedIdentifier,
            'channel' => 'society_web',
            'status' => 'success',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => now(),
        ]);

        $this->auditLogger->log('society_auth.login', 'society_auth', $user->id, $memberships->first()->society_id, User::class, $user->id, null, null, $request);

        return ApiResponse::success([
            'user' => $this->formatUser($user, $memberships),
        ], 'Signed in successfully.');
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $memberships = $this->loadActiveMemberships($user);

        return ApiResponse::success([
            'user' => $this->formatUser($user, $memberships),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user !== null) {
            $token = $user->currentAccessToken();
            if ($token !== null && method_exists($token, 'delete')) {
                $token->delete();
            }
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    private function loadActiveMemberships(User $user)
    {
        return UserSociety::query()
            ->with(['society:id,name,code,city,state,status,is_active', 'role:id,name,slug'])
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get();
    }

    private function formatUser(User $user, $memberships): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'societies' => $memberships->map(fn (UserSociety $m) => [
                'society_id' => $m->society_id,
                'name' => $m->society?->name,
                'code' => $m->society?->code,
                'city' => $m->society?->city,
                'role' => $m->role?->slug,
                'role_name' => $m->role?->name,
                'is_primary' => $m->is_primary,
            ])->values(),
        ];
    }
}
