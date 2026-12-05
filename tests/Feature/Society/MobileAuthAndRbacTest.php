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

    public function test_assigning_user_rejects_conflicting_phone_and_protects_primary_admin(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('PROT', 'admin@prot.in');

        // Reusing Primary Admin's phone with a different email must return 422 and never demote primary admin
        $this->actingAs($fix['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Yankit Resident',
            'email' => 'yankit@prot.in',
            'phone' => $fix['admin']->phone,
            'role_slug' => 'resident',
            'password' => 'ResidentPass!123',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PHONE_ALREADY_REGISTERED');

        // Attempting to change Primary Admin's role via /society/users must be rejected
        $this->actingAs($fix['admin'])->postJson('/api/v1/society/users', [
            'name' => $fix['admin']->name,
            'email' => $fix['admin']->email,
            'phone' => $fix['admin']->phone,
            'role_slug' => 'resident',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PRIMARY_ADMIN_IMMUTABLE');

        $this->assertTrue($fix['admin']->fresh()->hasSocietyPermission($fix['society']->id, 'society.users.manage'));
    }

    public function test_registering_resident_with_login_password_enables_mobile_login_and_password_reset(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('RESL', 'admin@resl.in');
        $bldg = Building::create([
            'society_id' => $fix['society']->id,
            'name' => 'Wing A',
            'code' => 'WA',
            'type' => 'wing',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $fix['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'WA-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'vacant',
            'ownership_type' => 'freehold',
        ]);

        // Register resident + create mobile app login password in a single request
        $resCreate = $this->actingAs($fix['admin'])->postJson('/api/v1/society/residents', [
            'flat_id' => $flat->id,
            'resident_type' => 'owner',
            'name' => 'Yankit Patel',
            'mobile' => '9876540011',
            'email' => 'yankit@resl.in',
            'login_password' => 'MobilePass!123',
        ])->assertCreated();

        $userId = $resCreate->json('data.user_id');
        $this->assertNotNull($userId);

        $this->app['auth']->forgetGuards();

        // Resident logs in on mobile using Password mode
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+919876540011',
            'password' => 'MobilePass!123',
            'platform' => 'android',
        ])->assertOk()
            ->assertJsonPath('data.user.societies.0.role_slug', 'resident')
            ->assertJsonPath('data.user.societies.0.dashboard_key', 'resident');

        // Admin resets member password via PATCH /society/users/{membershipId}
        $membershipId = \App\Modules\Platform\Models\UserSociety::query()
            ->where('user_id', $userId)
            ->where('society_id', $fix['society']->id)
            ->value('id');

        $this->actingAs($fix['admin'])->patchJson("/api/v1/society/users/{$membershipId}", [
            'password' => 'NewMobilePass!456',
        ])->assertOk();

        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'yankit@resl.in',
            'password' => 'NewMobilePass!456',
            'platform' => 'android',
        ])->assertOk();
    }

    public function test_resident_create_login_and_email_fallback_link_mobile_flat(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('LNKT', 'admin@lnkt.in');
        $bldg = Building::create([
            'society_id' => $fix['society']->id,
            'name' => 'Tower B',
            'code' => 'TB',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $fix['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'TB-202',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'vacant',
            'ownership_type' => 'freehold',
        ]);

        // 1. Register resident without password first
        $resCreate = $this->actingAs($fix['admin'])->postJson('/api/v1/society/residents', [
            'flat_id' => $flat->id,
            'resident_type' => 'owner',
            'name' => 'Kiran Patel',
            'mobile' => '9876500112',
            'email' => 'kiran@lnkt.in',
        ])->assertCreated();

        $residentId = (int) $resCreate->json('data.id');

        // Simulate move-out & create-login reactivation + auto-link
        $this->actingAs($fix['admin'])->postJson("/api/v1/society/residents/{$residentId}/status", [
            'account_status' => 'moved_out',
        ])->assertOk();

        $this->actingAs($fix['admin'])->postJson("/api/v1/society/residents/{$residentId}/create-login", [
            'email' => 'kiran@lnkt.in',
            'mobile' => '9876500112',
            'password' => 'KiranPass!123',
        ])->assertOk()
            ->assertJsonPath('data.account_status', 'active');

        $this->app['auth']->forgetGuards();

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'kiran@lnkt.in',
            'password' => 'KiranPass!123',
            'platform' => 'android',
        ])->assertOk();

        $token = $loginRes->json('data.token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/dashboard')
            ->assertOk()
            ->assertJsonPath('data.summary.my_flats.0.flat_number', 'TB-202');

        // Verify push_token alias works on device registration
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/devices/register', [
                'device_id' => 'pixel-test-1',
                'platform' => 'android',
                'push_token' => 'fcm-sample-999',
            ])->assertOk()
            ->assertJsonPath('data.device.fcm_token', 'fcm-sample-999');

        // Assign a guard and test walk-in visitor + delivery + notification inbox flow
        $guardRes = $this->actingAs($fix['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Gate Guard',
            'email' => 'guard@lnkt.in',
            'phone' => '9876500199',
            'role_slug' => 'security_guard',
            'password' => 'GuardPass!123',
        ])->assertCreated();
        $guardUser = \App\Models\User::findOrFail($guardRes->json('data.user_id'));

        $entryRes = $this->actingAs($guardUser)->postJson('/api/v1/society/visitors/check-in', [
            'flat_id' => $flat->id,
            'name' => 'Courier Guest',
            'phone' => '9876599900',
            'visitor_type' => 'guest',
        ])->assertCreated();
        $entryId = (int) $entryRes->json('data.id');

        // Reset actingAs guard so Sanctum authenticates resident Bearer token cleanly
        $this->app['auth']->forgetGuards();

        // Resident sees unread visitor arrival notification via FCM-capable UserDevice dispatch
        $notifList = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/notifications')
            ->assertOk();
        $this->assertGreaterThanOrEqual(1, $notifList->json('data.unread_count'));

        // Resident approves visitor -> Guard gets notified
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/society/visitors/{$entryId}/approve")
            ->assertOk();

        // Guard logs delivery & collects without requiring explicit collected_by_name
        $delRes = $this->actingAs($guardUser)->postJson('/api/v1/society/deliveries', [
            'flat_id' => $flat->id,
            'courier_company' => 'Amazon',
            'delivery_agent_name' => 'Ravi',
            'package_type' => 'parcel',
            'leave_at_gate' => true,
        ])->assertCreated();
        $deliveryId = (int) $delRes->json('data.id');

        $this->actingAs($guardUser)->postJson("/api/v1/society/deliveries/{$deliveryId}/collect")
            ->assertOk()
            ->assertJsonPath('data.status', 'collected_at_gate');

        $this->app['auth']->forgetGuards();

        // Mark all notifications read for resident
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/society/notifications/read-all')
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/society/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
    }

    public function test_vapid_web_push_key_subscription_and_rfc8291_encryption(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('VPID', 'admin@vpid.in');

        // 1. Fetch auto-generated VAPID public key
        $keyRes = $this->actingAs($fix['admin'])
            ->getJson('/api/v1/society/push/vapid-key')
            ->assertOk();
        $vapidPub = (string) $keyRes->json('data.public_key');
        $this->assertGreaterThanOrEqual(80, strlen($vapidPub));

        // Calling again returns the same persisted keypair
        $this->actingAs($fix['admin'])
            ->getJson('/api/v1/society/push/vapid-key')
            ->assertOk()
            ->assertJsonPath('data.public_key', $vapidPub);

        // 2. Generate valid subscriber P-256 ECDH key + 16-byte auth secret and subscribe
        $vapidSvc = app(\App\Modules\Integrations\Services\WebPushVapidService::class);
        $keys = $vapidSvc->getOrGenerateKeypair();

        // Generate valid P-256 peer point via OpenSSL with same config lookup
        $subEncrypted = $vapidSvc->encryptPayload(
            json_encode(['title' => 'Visitor at Gate', 'body' => 'Approve entry'], JSON_THROW_ON_ERROR),
            $keys['public_key'],
            $vapidSvc->base64UrlEncode(random_bytes(16))
        );
        $this->assertGreaterThan(86, strlen($subEncrypted)); // 86-byte aes128gcm header + ciphertext

        $jwt = $vapidSvc->buildVapidJwt('https://fcm.googleapis.com', $keys['private_pem']);
        $this->assertCount(3, explode('.', $jwt));

        // 3. Register and unsubscribe browser VAPID subscription via API
        $endpoint = 'https://updates.push.services.mozilla.com/wpush/v2/sample-token-123';
        $this->actingAs($fix['admin'])
            ->postJson('/api/v1/society/push/subscribe', [
                'endpoint' => $endpoint,
                'keys' => [
                    'p256dh' => $keys['public_key'],
                    'auth' => $vapidSvc->base64UrlEncode(random_bytes(16)),
                ],
            ])->assertCreated();

        $this->assertDatabaseHas('web_push_subscriptions', [
            'user_id' => $fix['admin']->id,
            'society_id' => $fix['society']->id,
            'is_active' => true,
        ]);

        $this->actingAs($fix['admin'])
            ->postJson('/api/v1/society/push/unsubscribe', ['endpoint' => $endpoint])
            ->assertOk();

        $this->assertDatabaseHas('web_push_subscriptions', [
            'user_id' => $fix['admin']->id,
            'is_active' => false,
        ]);
    }
}

