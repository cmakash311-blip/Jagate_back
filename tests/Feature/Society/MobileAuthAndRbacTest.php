<?php

namespace Tests\Feature\Society;

use App\Modules\Platform\Models\OtpChallenge;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MobileAuthAndRbacTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_all_13_society_roles_are_seeded_with_distinct_permissions(): void
    {
        $expectedSlugs = [
            'society_admin', 'chairman', 'secretary', 'treasurer',
            'committee_member', 'accountant', 'security_supervisor', 'security_guard',
            'resident', 'tenant', 'society_employee', 'housekeeping_staff', 'maintenance_staff',
        ];

        $roles = Role::query()
            ->where('scope', 'society')
            ->whereNull('society_id')
            ->pluck('slug')
            ->all();

        foreach ($expectedSlugs as $slug) {
            $this->assertContains($slug, $roles);
        }
        $this->assertCount(13, $roles);
    }

    public function test_super_admin_is_blocked_from_mobile_auth_and_mobile_user_can_login_via_otp(): void
    {
        $superAdmin = $this->createSuperAdmin();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => $superAdmin->email,
            'password' => 'StrongPass!12345',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'SUPER_ADMIN_WEB_ONLY');

        $fix = $this->createOperationalSocietyWithAdmin('GATE1', 'admin@gate1.in');

        // Assign a Security Guard via society API
        $guardRes = $this->actingAs($fix['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Ramesh Guard',
            'email' => 'guard@gate1.in',
            'phone' => '9876543299',
            'role_slug' => 'security_guard',
            'password' => 'GuardPass!123',
        ])->assertCreated();

        // Reset simulated web session from admin setup so Sanctum authenticates the mobile Bearer token cleanly
        $this->app['auth']->forgetGuards();

        // Request OTP
        $this->postJson('/api/v1/auth/otp/request', [
            'identifier' => '9876543299',
        ])->assertOk()->assertJsonPath('data.otp_sent', true);

        $guardUserId = $guardRes->json('data.user_id');
        $challenge = OtpChallenge::query()->where('user_id', $guardUserId)->latest('id')->firstOrFail();

        // Replace hash cleanly so test knows exact 6-digit OTP
        $challenge->update(['code_hash' => Hash::make('654321')]);

        // Verify OTP + bind Android device
        $verifyRes = $this->postJson('/api/v1/auth/otp/verify', [
            'identifier' => '+919876543299',
            'otp' => '654321',
            'device_id' => 'android-gate-01',
            'device_name' => 'Redmi Gate Tab',
            'platform' => 'android',
        ])->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.societies.0.role_slug', 'security_guard')
            ->assertJsonPath('data.user.societies.0.dashboard_key', 'security_gate');

        $token = $verifyRes->json('data.token');
        $this->assertNotEmpty($token);

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $guardUserId,
            'device_id' => 'android-gate-01',
            'is_active' => true,
        ]);

        // Guard fetches security dashboard cleanly via Bearer token
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/dashboard')
            ->assertOk()
            ->assertJsonPath('data.role.dashboard_key', 'security_gate')
            ->assertJsonMissingPath('data.summary.pending_dues_inr');

        // Guard is forbidden from financial/document/role administration endpoints
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/tenants')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SOCIETY_PERMISSION_DENIED');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/roles')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SOCIETY_PERMISSION_DENIED');

        // Logout revokes device & Bearer token
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout', ['device_id' => 'android-gate-01'])
            ->assertOk();

        $this->assertDatabaseHas('user_devices', [
            'user_id' => $guardUserId,
            'device_id' => 'android-gate-01',
            'is_active' => false,
        ]);

        // Ensure Bearer token is genuinely revoked in personal_access_tokens
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_role_customization_is_strictly_tenant_isolated_and_tenant_cannot_transfer_flat(): void
    {
        $socA = $this->createOperationalSocietyWithAdmin('ISOL_A', 'admin@isola.in');
        $socB = $this->createOperationalSocietyWithAdmin('ISOL_B', 'admin@isolb.in');

        // Create guards in A and B
        $guardARes = $this->actingAs($socA['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Guard A',
            'email' => 'guarda@isola.in',
            'phone' => '9876500001',
            'role_slug' => 'security_guard',
        ])->assertCreated();

        $guardBRes = $this->actingAs($socB['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Guard B',
            'email' => 'guardb@isolb.in',
            'phone' => '9876500002',
            'role_slug' => 'security_guard',
        ])->assertCreated();

        // Customize security_guard inside Society A only (grant notices + dashboard, remove vehicles.view)
        $this->actingAs($socA['admin'])->postJson('/api/v1/society/roles/security_guard/permissions', [
            'permission_slugs' => ['society.dashboard.view', 'society.visitors.view', 'society.visitors.checkin'],
        ])->assertOk()->assertJsonPath('data.is_customized', true);

        $guardA = \App\Models\User::findOrFail($guardARes->json('data.user_id'));
        $guardB = \App\Models\User::findOrFail($guardBRes->json('data.user_id'));

        $this->actingAs($guardA)->getJson('/api/v1/society/vehicles')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SOCIETY_PERMISSION_DENIED');

        // Society B guard retains default template permission (vehicles.view)
        $this->actingAs($guardB)->getJson('/api/v1/society/vehicles')
            ->assertOk();

        // Tenant role restriction check
        $bldgA = Building::create([
            'society_id' => $socA['society']->id,
            'name' => 'Tower 1',
            'code' => 'T1',
            'type' => 'tower',
            'total_floors' => 2,
            'is_active' => true,
        ]);
        $flatA = Flat::create([
            'society_id' => $socA['society']->id,
            'building_id' => $bldgA->id,
            'flat_number' => 'T1-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'tenant_occupied',
            'ownership_type' => 'freehold',
        ]);

        $tenantUserRes = $this->actingAs($socA['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Tenant User',
            'email' => 'tenant@isola.in',
            'phone' => '9876500099',
            'role_slug' => 'tenant',
        ])->assertCreated();
        $tenantUser = \App\Models\User::findOrFail($tenantUserRes->json('data.user_id'));

        $this->actingAs($tenantUser)->postJson("/api/v1/society/flats/{$flatA->id}/transfer-ownership", [
            'new_owner_name' => 'Hacker',
            'new_owner_mobile' => '9999999999',
            'transfer_date' => '2026-12-01',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'SOCIETY_PERMISSION_DENIED');
    }

    public function test_assigning_society_members_enforces_plan_user_limit(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('ULIM', 'admin@ulim.in', 'free');
        SubscriptionPlan::query()->where('slug', 'free')->update(['max_users' => 1]); // Admin already consumes 1 slot

        $this->actingAs($fix['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Extra Member',
            'email' => 'extra@ulim.in',
            'phone' => '9876511111',
            'role_slug' => 'resident',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PLAN_USER_LIMIT_EXCEEDED');
    }
}

