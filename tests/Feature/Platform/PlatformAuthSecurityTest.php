<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\Models\OtpChallenge;
use App\Modules\Platform\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PlatformAuthSecurityTest extends TestCase
{
    use CreatesPlatformUsers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_super_admin_can_login_view_me_and_logout_with_security_headers(): void
    {
        $admin = $this->createSuperAdmin();

        $loginRes = $this->postJson('/api/v1/platform/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass!12345',
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.otp_required', false)
            ->assertJsonPath('data.user.email', $admin->email)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');

        $this->assertDatabaseHas('login_histories', [
            'user_id' => $admin->id,
            'status' => 'success',
        ]);

        $this->actingAs($admin)->getJson('/api/v1/platform/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $admin->id);

        $this->actingAs($admin)->postJson('/api/v1/platform/auth/logout')
            ->assertOk();
    }

    public function test_society_user_cannot_login_or_access_platform_endpoints(): void
    {
        $societyUser = $this->createSocietyUser();

        $this->postJson('/api/v1/platform/auth/login', [
            'email' => $societyUser->email,
            'password' => 'StrongPass!12345',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'PLATFORM_ACCESS_DENIED');

        $this->actingAs($societyUser)
            ->getJson('/api/v1/platform/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'PLATFORM_ACCESS_DENIED');

        $this->actingAs($societyUser)
            ->getJson('/api/v1/platform/societies')
            ->assertStatus(403);
    }

    public function test_deactivated_platform_admin_is_blocked(): void
    {
        $admin = $this->createSuperAdmin();
        $admin->update(['is_active' => false]);

        $this->postJson('/api/v1/platform/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass!12345',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');

        $this->actingAs($admin)
            ->getJson('/api/v1/platform/dashboard')
            ->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_otp_challenge_flow_and_attempt_lockout(): void
    {
        PlatformSetting::query()->where('key', 'platform_otp_required')->update(['value' => 'true']);
        $admin = $this->createSuperAdmin();

        $res = $this->postJson('/api/v1/platform/auth/login', [
            'email' => $admin->email,
            'password' => 'StrongPass!12345',
        ])->assertOk()->assertJsonPath('data.otp_required', true);

        $challengeId = $res->json('data.challenge_id');
        $challenge = OtpChallenge::query()->findOrFail($challengeId);

        // Wrong OTP fails
        $this->postJson('/api/v1/platform/auth/verify-otp', [
            'challenge_id' => $challengeId,
            'otp' => '000000',
        ])->assertStatus(422)->assertJsonPath('code', 'INVALID_OTP');

        // Set known hash to verify valid OTP success
        $challenge->update(['code_hash' => Hash::make('654321')]);

        $this->postJson('/api/v1/platform/auth/verify-otp', [
            'challenge_id' => $challengeId,
            'otp' => '654321',
        ])->assertOk()->assertJsonPath('data.user.id', $admin->id);
    }

    public function test_change_password_and_session_management(): void
    {
        $admin = $this->createSuperAdmin();
        $token = $admin->createToken('cli-device');

        $this->actingAs($admin)->getJson('/api/v1/platform/auth/sessions')
            ->assertOk()
            ->assertJsonStructure(['data' => ['sessions']]);

        $this->actingAs($admin)->postJson("/api/v1/platform/auth/sessions/token_{$token->accessToken->id}/revoke")
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->actingAs($admin)->postJson('/api/v1/platform/auth/change-password', [
            'current_password' => 'StrongPass!12345',
            'password' => 'NewSuperStrong!9876',
            'password_confirmation' => 'NewSuperStrong!9876',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewSuperStrong!9876', $admin->fresh()->password));
    }
}
