<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\LoginHistory;
use App\Modules\Platform\Models\OtpChallenge;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\UserDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class MobileAuthController extends Controller
{
    public const ROLE_DASHBOARD_MAP = [
        'society_admin' => 'admin_committee',
        'chairman' => 'admin_committee',
        'secretary' => 'admin_committee',
        'committee_member' => 'admin_committee',
        'treasurer' => 'finance',
        'accountant' => 'finance',
        'security_supervisor' => 'security_gate',
        'security_guard' => 'security_gate',
        'resident' => 'resident',
        'tenant' => 'resident',
        'society_employee' => 'staff',
        'housekeeping_staff' => 'staff',
        'maintenance_staff' => 'staff',
    ];

    public function __construct(
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:180'],
            'password' => ['required', 'string'],
            'device_id' => ['nullable', 'string', 'max:120'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', Rule::in(['android', 'ios', 'web'])],
            'fcm_token' => ['nullable', 'string', 'max:512'],
            'push_token' => ['nullable', 'string', 'max:512'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        [$user, $maskedIdentifier] = $this->resolveUserByIdentifier($validated['identifier']);

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            $this->recordLoginHistory($user?->id, $maskedIdentifier, 'failed', 'invalid_credentials', $request);

            return ApiResponse::error('Invalid credentials.', 401, 'INVALID_CREDENTIALS');
        }

        if ($user->user_type === 'platform') {
            return ApiResponse::error(
                'Platform Super Admin accounts must sign in via the web admin panel.',
                403,
                'SUPER_ADMIN_WEB_ONLY'
            );
        }

        if (! $user->is_active) {
            $this->recordLoginHistory($user->id, $maskedIdentifier, 'inactive', 'account_inactive', $request);

            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        $memberships = $this->loadActiveMemberships($user);
        if ($memberships->isEmpty()) {
            return ApiResponse::error('No active society membership found.', 403, 'NO_SOCIETY_MEMBERSHIP');
        }

        if ($user->otp_enabled) {
            $challenge = $this->issueOtpChallenge($user, $request, $maskedIdentifier);

            return ApiResponse::success([
                'otp_required' => true,
                'challenge_id' => $challenge->id,
                'expires_at' => $challenge->expires_at->toIso8601String(),
            ], 'OTP verification required.');
        }

        return $this->issueAuthenticatedTokenResponse($user, $memberships, $validated, $maskedIdentifier, $request);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:180'],
        ]);

        [$user, $maskedIdentifier] = $this->resolveUserByIdentifier($validated['identifier']);

        if ($user !== null && $user->user_type === 'society' && $user->is_active && $this->loadActiveMemberships($user)->isNotEmpty()) {
            $this->issueOtpChallenge($user, $request, $maskedIdentifier);
        }

        // Anti-enumeration uniform response for public mobile OTP request
        return ApiResponse::success([
            'otp_sent' => true,
            'expires_in_seconds' => 300,
        ], 'If an eligible society account matches, a 6-digit verification OTP has been sent.');
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['required_without:challenge_id', 'nullable', 'string', 'max:180'],
            'challenge_id' => ['nullable', 'integer'],
            'otp' => ['required', 'digits:6'],
            'device_id' => ['nullable', 'string', 'max:120'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', Rule::in(['android', 'ios', 'web'])],
            'fcm_token' => ['nullable', 'string', 'max:512'],
            'push_token' => ['nullable', 'string', 'max:512'],
            'app_version' => ['nullable', 'string', 'max:32'],
        ]);

        $challengeQuery = OtpChallenge::query()
            ->where('purpose', 'mobile_login')
            ->whereNull('verified_at')
            ->latest('id');

        if (! empty($validated['challenge_id'])) {
            $challengeQuery->where('id', (int) $validated['challenge_id']);
            $user = null;
            $maskedIdentifier = 'challenge';
        } else {
            [$user, $maskedIdentifier] = $this->resolveUserByIdentifier((string) $validated['identifier']);
            if ($user === null) {
                return ApiResponse::error('Invalid or expired OTP.', 401, 'INVALID_OTP');
            }
            $challengeQuery->where('user_id', $user->id);
        }

        $challenge = $challengeQuery->first();
        if ($challenge === null || $challenge->isExpired()) {
            return ApiResponse::error('OTP expired or invalid.', 401, 'INVALID_OTP');
        }

        if ($challenge->hasExceededAttempts()) {
            return ApiResponse::error('Maximum OTP attempts exceeded. Please request a new OTP.', 429, 'OTP_LOCKED');
        }

        if (! Hash::check($validated['otp'], $challenge->code_hash)) {
            $challenge->increment('attempts');

            return ApiResponse::error('Invalid OTP.', 401, 'INVALID_OTP');
        }

        $user = $challenge->user;
        if ($user === null || $user->user_type === 'platform') {
            return ApiResponse::error('Platform Super Admin accounts must use the web panel.', 403, 'SUPER_ADMIN_WEB_ONLY');
        }
        if (! $user->is_active) {
            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        $memberships = $this->loadActiveMemberships($user);
        if ($memberships->isEmpty()) {
            return ApiResponse::error('No active society membership found.', 403, 'NO_SOCIETY_MEMBERSHIP');
        }

        $challenge->update(['verified_at' => now()]);

        return $this->issueAuthenticatedTokenResponse($user, $memberships, $validated, $maskedIdentifier, $request);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->user_type === 'platform') {
            return ApiResponse::error('Use platform endpoints for Super Admin profile.', 403, 'SUPER_ADMIN_WEB_ONLY');
        }

        $memberships = $this->loadActiveMemberships($user);

        return ApiResponse::success([
            'user' => $this->formatUserPayload($user, $memberships),
        ]);
    }

    public function selectSociety(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'society_id' => ['required', 'integer'],
            'device_id' => ['nullable', 'string', 'max:120'],
        ]);

        $membership = UserSociety::query()
            ->with(['society', 'role'])
            ->where('user_id', $user->id)
            ->where('society_id', (int) $validated['society_id'])
            ->where('status', 'active')
            ->first();

        if ($membership === null || $membership->society === null) {
            return ApiResponse::error('You do not belong to the requested society.', 403, 'TENANT_ACCESS_DENIED');
        }

        /** @var Society $society */
        $society = $membership->society;
        if (! $this->limitService->isSocietyOperational($society)) {
            return ApiResponse::error('Society is inactive or subscription has expired.', 403, 'SOCIETY_SUBSCRIPTION_INACTIVE');
        }

        if (! empty($validated['device_id'])) {
            UserDevice::query()
                ->where('user_id', $user->id)
                ->where('device_id', $validated['device_id'])
                ->update(['society_id' => $society->id, 'last_active_at' => now()]);
        }

        return ApiResponse::success([
            'active_society' => $this->formatSocietyMembership($user, $membership),
        ], 'Active society updated.');
    }

    public function registerDevice(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'device_id' => ['required', 'string', 'max:120'],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:120'],
            'fcm_token' => ['nullable', 'string', 'max:512'],
            'push_token' => ['nullable', 'string', 'max:512'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'society_id' => ['nullable', 'integer'],
        ]);

        $societyId = null;
        if (! empty($validated['society_id'])) {
            $hasMembership = $user->userSocieties()
                ->where('society_id', (int) $validated['society_id'])
                ->where('status', 'active')
                ->exists();
            if (! $hasMembership) {
                return ApiResponse::error('Invalid society assignment for device.', 403, 'TENANT_ACCESS_DENIED');
            }
            $societyId = (int) $validated['society_id'];
        }

        $device = UserDevice::query()->updateOrCreate(
            ['user_id' => $user->id, 'device_id' => $validated['device_id']],
            [
                'society_id' => $societyId,
                'platform' => $validated['platform'],
                'device_name' => $validated['device_name'] ?? null,
                'fcm_token' => $validated['fcm_token'] ?? $validated['push_token'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'last_active_at' => now(),
                'is_active' => true,
            ]
        );

        return ApiResponse::success(['device' => $device], 'Device registered.');
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $deviceId = $request->input('device_id');

        if ($user !== null) {
            if (is_string($deviceId) && $deviceId !== '') {
                UserDevice::query()
                    ->where('user_id', $user->id)
                    ->where('device_id', $deviceId)
                    ->update(['is_active' => false]);
            }

            $token = $user->currentAccessToken();
            if ($token !== null && method_exists($token, 'delete')) {
                $token->delete();
            }
        }

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    /**
     * @return array{0: ?User, 1: string}
     */
    private function resolveUserByIdentifier(string $rawIdentifier): array
    {
        $trimmed = trim($rawIdentifier);
        if (str_contains($trimmed, '@')) {
            $user = User::query()->where('email', strtolower($trimmed))->first();

            return [$user, IndianFormats::maskEmail($trimmed) ?? 'unknown'];
        }

        try {
            $normalized = IndianFormats::normalizeMobile($trimmed);
        } catch (\InvalidArgumentException) {
            return [null, 'invalid'];
        }

        $user = User::query()->where('phone', $normalized)->first();

        return [$user, IndianFormats::maskPhone($normalized) ?? 'unknown'];
    }

    private function issueOtpChallenge(User $user, Request $request, string $maskedIdentifier): OtpChallenge
    {
        return DB::transaction(function () use ($user, $request, $maskedIdentifier): OtpChallenge {
            OtpChallenge::query()
                ->where('user_id', $user->id)
                ->where('purpose', 'mobile_login')
                ->whereNull('verified_at')
                ->delete();

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

            $challenge = OtpChallenge::create([
                'user_id' => $user->id,
                'purpose' => 'mobile_login',
                'code_hash' => Hash::make($code),
                'attempts' => 0,
                'max_attempts' => 5,
                'expires_at' => now()->addMinutes(5),
                'ip_address' => $request->ip(),
            ]);

            $this->recordLoginHistory($user->id, $maskedIdentifier, 'otp_pending', null, $request);

            if (App::environment(['local', 'testing'])) {
                Log::info('JAGate Mobile OTP generated', ['user_id' => $user->id, 'otp' => $code]);
            }

            return $challenge;
        });
    }

    private function issueAuthenticatedTokenResponse(
        User $user,
        $memberships,
        array $validated,
        string $maskedIdentifier,
        Request $request,
    ): JsonResponse {
        $deviceName = trim((string) ($validated['device_name'] ?? 'jagate-mobile-app'));
        $token = $user->createToken($deviceName, ['society:access'])->plainTextToken;

        if (! empty($validated['device_id'])) {
            UserDevice::query()->updateOrCreate(
                ['user_id' => $user->id, 'device_id' => $validated['device_id']],
                [
                    'society_id' => $memberships->firstWhere('is_primary', true)?->society_id ?? $memberships->first()->society_id,
                    'platform' => $validated['platform'] ?? 'android',
                    'device_name' => $deviceName,
                    'fcm_token' => $validated['fcm_token'] ?? null,
                    'app_version' => $validated['app_version'] ?? null,
                    'last_active_at' => now(),
                    'is_active' => true,
                ]
            );
        }

        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        $this->recordLoginHistory($user->id, $maskedIdentifier, 'success', null, $request);
        $this->auditLogger->log(
            'mobile_auth.login',
            'mobile_auth',
            $user->id,
            $memberships->first()->society_id,
            User::class,
            $user->id,
            null,
            ['platform' => $validated['platform'] ?? 'android'],
            $request
        );

        return ApiResponse::success([
            'otp_required' => false,
            'token_type' => 'Bearer',
            'token' => $token,
            'user' => $this->formatUserPayload($user, $memberships),
        ], 'Signed in successfully.');
    }

    private function recordLoginHistory(?int $userId, string $identifier, string $status, ?string $reason, Request $request): void
    {
        LoginHistory::create([
            'user_id' => $userId,
            'identifier' => $identifier,
            'channel' => 'mobile_app',
            'status' => $status,
            'failure_reason' => $reason,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => now(),
        ]);
    }

    private function loadActiveMemberships(User $user)
    {
        return UserSociety::query()
            ->with(['society.latestSubscription.plan', 'role'])
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->get();
    }

    private function formatUserPayload(User $user, $memberships): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'timezone' => 'Asia/Kolkata',
            'currency' => 'INR',
            'societies' => $memberships->map(fn (UserSociety $m) => $this->formatSocietyMembership($user, $m))->values(),
        ];
    }

    private function formatSocietyMembership(User $user, UserSociety $membership): array
    {
        $society = $membership->society;
        $role = $society ? $user->resolveSocietyRole($society->id) : $membership->role;
        $roleSlug = $role?->slug ?? 'resident';
        $operational = $society !== null && $this->limitService->isSocietyOperational($society);

        return [
            'society_id' => $membership->society_id,
            'name' => $society?->name,
            'code' => $society?->code,
            'city' => $society?->city,
            'logo_url' => $society?->logo_path ? "/api/v1/files/society-logo/{$society->id}" : null,
            'role_slug' => $roleSlug,
            'role_name' => $role?->name ?? 'Resident',
            'dashboard_key' => self::ROLE_DASHBOARD_MAP[$roleSlug] ?? 'resident',
            'is_primary' => $membership->is_primary,
            'operational' => $operational,
            'permissions' => $society ? $user->getSocietyPermissionSlugs($society->id) : [],
        ];
    }
}

