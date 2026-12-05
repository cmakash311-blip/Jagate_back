<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\LoginHistory;
use App\Modules\Platform\Models\OtpChallenge;
use App\Modules\Platform\Models\PlatformSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;

class PlatformAuthController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:180'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! Hash::check($validated['password'], $user->password)) {
            LoginHistory::create([
                'user_id' => $user?->id,
                'identifier' => IndianFormats::maskEmail($email) ?? 'unknown',
                'channel' => 'platform_web',
                'status' => 'failed',
                'failure_reason' => 'invalid_credentials',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            return ApiResponse::error('Invalid email or password.', 401, 'INVALID_CREDENTIALS');
        }

        if (! $user->is_active) {
            LoginHistory::create([
                'user_id' => $user->id,
                'identifier' => IndianFormats::maskEmail($email) ?? 'unknown',
                'channel' => 'platform_web',
                'status' => 'inactive',
                'failure_reason' => 'account_deactivated',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            return ApiResponse::error('Your account has been deactivated.', 403, 'ACCOUNT_INACTIVE');
        }

        if ($user->user_type !== 'platform' || ! $user->hasAnyPlatformRole()) {
            LoginHistory::create([
                'user_id' => $user->id,
                'identifier' => IndianFormats::maskEmail($email) ?? 'unknown',
                'channel' => 'platform_web',
                'status' => 'failed',
                'failure_reason' => 'not_platform_admin',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            return ApiResponse::error('Access restricted to platform administrators.', 403, 'PLATFORM_ACCESS_DENIED');
        }

        $otpRequired = (bool) PlatformSetting::getTypedValue('platform_otp_required', false) || $user->otp_enabled;
        if ($otpRequired) {
            $challenge = $this->issueOtpChallenge($user, 'platform_login', $request);

            LoginHistory::create([
                'user_id' => $user->id,
                'identifier' => IndianFormats::maskEmail($email) ?? 'unknown',
                'channel' => 'platform_web',
                'status' => 'otp_pending',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'created_at' => now(),
            ]);

            return ApiResponse::success([
                'otp_required' => true,
                'challenge_id' => $challenge->id,
                'expires_at' => $challenge->expires_at->toIso8601String(),
            ], 'OTP verification required.');
        }

        return $this->completeLogin($user, $request);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'integer'],
            'otp' => ['required', 'string', 'digits:6'],
        ]);

        $challenge = OtpChallenge::query()
            ->with('user')
            ->where('id', $validated['challenge_id'])
            ->where('purpose', 'platform_login')
            ->whereNull('verified_at')
            ->first();

        if ($challenge === null || $challenge->expires_at->isPast()) {
            return ApiResponse::error('OTP challenge is invalid or expired.', 422, 'OTP_EXPIRED');
        }

        if ($challenge->attempts >= $challenge->max_attempts) {
            return ApiResponse::error('Maximum OTP attempts exceeded.', 429, 'OTP_LOCKED');
        }

        if (! Hash::check($validated['otp'], $challenge->code_hash)) {
            $challenge->increment('attempts');

            return ApiResponse::error('Invalid OTP code.', 422, 'INVALID_OTP');
        }

        $user = $challenge->user;
        if ($user === null || ! $user->is_active || $user->user_type !== 'platform') {
            return ApiResponse::error('Account is unavailable.', 403, 'ACCOUNT_INACTIVE');
        }

        $challenge->update(['verified_at' => now()]);

        return $this->completeLogin($user, $request);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success([
            'user' => $this->formatPlatformUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user !== null) {
            $this->auditLogger->log('auth.logout', 'platform_auth', $user->id, null, User::class, $user->id, null, null, $request);

            // Revoke personal access token if used
            $currentToken = $user->currentAccessToken();
            if ($currentToken !== null && method_exists($currentToken, 'delete')) {
                $currentToken->delete();
            }
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            return ApiResponse::error('Current password is incorrect.', 422, 'INVALID_CURRENT_PASSWORD');
        }

        $user->update([
            'password' => Hash::make($validated['password']),
            'password_changed_at' => now(),
        ]);

        // Revoke API tokens and other DB sessions
        $user->tokens()->delete();
        if ($request->hasSession()) {
            $currentSessionId = $request->session()->getId();
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $currentSessionId)
                ->delete();
        }

        $this->auditLogger->log('auth.password_changed', 'platform_auth', $user->id, null, User::class, $user->id, null, null, $request);

        return ApiResponse::success(null, 'Password updated successfully.');
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:180'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::query()
            ->where('email', $email)
            ->where('user_type', 'platform')
            ->where('is_active', true)
            ->first();

        if ($user !== null) {
            $this->issueOtpChallenge($user, 'password_reset', $request);
            $this->auditLogger->log('auth.password_reset_requested', 'platform_auth', $user->id, null, User::class, $user->id, null, null, $request);
        }

        // Always return generic response to prevent account enumeration
        return ApiResponse::success(null, 'If the account exists, a verification OTP has been dispatched.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:180'],
            'otp' => ['required', 'string', 'digits:6'],
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::query()
            ->where('email', $email)
            ->where('user_type', 'platform')
            ->where('is_active', true)
            ->first();

        if ($user === null) {
            return ApiResponse::error('Invalid reset request.', 422, 'INVALID_RESET');
        }

        $challenge = OtpChallenge::query()
            ->where('user_id', $user->id)
            ->where('purpose', 'password_reset')
            ->whereNull('verified_at')
            ->latest('id')
            ->first();

        if ($challenge === null || $challenge->expires_at->isPast()) {
            return ApiResponse::error('Reset OTP is invalid or expired.', 422, 'OTP_EXPIRED');
        }

        if ($challenge->attempts >= $challenge->max_attempts) {
            return ApiResponse::error('Maximum OTP attempts exceeded.', 429, 'OTP_LOCKED');
        }

        if (! Hash::check($validated['otp'], $challenge->code_hash)) {
            $challenge->increment('attempts');

            return ApiResponse::error('Invalid OTP code.', 422, 'INVALID_OTP');
        }

        $challenge->update(['verified_at' => now()]);
        $user->update([
            'password' => Hash::make($validated['password']),
            'password_changed_at' => now(),
        ]);

        // Invalidate all active sessions & tokens on password reset
        $user->tokens()->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        $this->auditLogger->log('auth.password_reset_completed', 'platform_auth', $user->id, null, User::class, $user->id, null, null, $request);

        return ApiResponse::success(null, 'Password reset successful. Please sign in again.');
    }

    public function sessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;

        $dbSessions = DB::table('sessions')
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($s) => [
                'id' => 'web_'.$s->id,
                'raw_id' => $s->id,
                'type' => 'web_session',
                'ip_address' => $s->ip_address,
                'user_agent' => $s->user_agent,
                'last_activity_at' => date('c', (int) $s->last_activity),
                'is_current' => $currentSessionId !== null && $s->id === $currentSessionId,
            ]);

        $tokens = $user->tokens()
            ->orderByDesc('last_used_at')
            ->get(['id', 'name', 'last_used_at', 'expires_at', 'created_at'])
            ->map(fn ($t) => [
                'id' => 'token_'.$t->id,
                'raw_id' => (string) $t->id,
                'type' => 'api_token',
                'name' => $t->name,
                'last_activity_at' => ($t->last_used_at ?? $t->created_at)?->toIso8601String(),
                'expires_at' => $t->expires_at?->toIso8601String(),
                'is_current' => false,
            ]);

        return ApiResponse::success([
            'sessions' => $dbSessions->concat($tokens)->values(),
        ]);
    }

    public function revokeSession(Request $request, string $sessionKey): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (str_starts_with($sessionKey, 'web_')) {
            $sessionId = substr($sessionKey, 4);
            DB::table('sessions')->where('user_id', $user->id)->where('id', $sessionId)->delete();
        } elseif (str_starts_with($sessionKey, 'token_')) {
            $tokenId = (int) substr($sessionKey, 6);
            $user->tokens()->where('id', $tokenId)->delete();
        } else {
            return ApiResponse::error('Invalid session identifier.', 422, 'INVALID_SESSION');
        }

        $this->auditLogger->log('auth.session_revoked', 'platform_auth', $user->id, null, User::class, $user->id, null, ['session_key' => $sessionKey], $request);

        return ApiResponse::success(null, 'Session revoked.');
    }

    public function loginHistory(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));

        $query = LoginHistory::query()->orderByDesc('created_at');
        if (! $user->hasPlatformPermission('platform.audit_logs.view')) {
            $query->where('user_id', $user->id);
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    private function completeLogin(User $user, Request $request): JsonResponse
    {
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
            'identifier' => IndianFormats::maskEmail($user->email) ?? 'unknown',
            'channel' => 'platform_web',
            'status' => 'success',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => now(),
        ]);

        $this->auditLogger->log('auth.login', 'platform_auth', $user->id, null, User::class, $user->id, null, null, $request);

        return ApiResponse::success([
            'otp_required' => false,
            'user' => $this->formatPlatformUser($user->fresh()),
        ], 'Signed in successfully.');
    }

    private function issueOtpChallenge(User $user, string $purpose, Request $request): OtpChallenge
    {
        $code = (string) random_int(100000, 999999);
        $expiryMinutes = (int) PlatformSetting::getTypedValue('otp_expiry_minutes', 10);

        $challenge = OtpChallenge::create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'max_attempts' => 5,
            'expires_at' => now()->addMinutes(max(1, $expiryMinutes)),
            'ip_address' => $request->ip(),
        ]);

        // Log only masked notice in non-prod; real SMS/Email provider integration added in Phase 11
        Log::info('Platform OTP challenge generated', [
            'user_id' => $user->id,
            'purpose' => $purpose,
            'challenge_id' => $challenge->id,
        ]);

        return $challenge;
    }

    private function formatPlatformUser(User $user): array
    {
        $roles = $user->platformRoles()->get(['roles.id', 'roles.name', 'roles.slug']);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_type' => $user->user_type,
            'is_active' => $user->is_active,
            'otp_enabled' => $user->otp_enabled,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'roles' => $roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'slug' => $r->slug])->values(),
            'permissions' => $user->getPlatformPermissionSlugs(),
        ];
    }
}
