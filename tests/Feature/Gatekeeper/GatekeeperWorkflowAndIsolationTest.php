<?php

namespace Tests\Feature\Gatekeeper;

use App\Models\User;
use App\Modules\Gatekeeper\Models\Visitor;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class GatekeeperWorkflowAndIsolationTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_visitor_walkin_pass_approval_checkout_blacklist_and_offline_sync(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('GK1', 'admin@gk1.in');

        $bldg = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Tower A',
            'code' => 'A',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flat1 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'A-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $flat2 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'A-102',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        // Assign guard + resident1 + resident2 users
        $guardUserId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Gate Guard',
            'email' => 'guard@gk1.in',
            'phone' => '9876541001',
            'role_slug' => 'security_guard',
        ])->assertCreated()->json('data.user_id');
        $guard = User::findOrFail($guardUserId);

        $res1UserId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Flat 101 Owner',
            'email' => 'res1@gk1.in',
            'phone' => '9876541002',
            'role_slug' => 'resident',
        ])->assertCreated()->json('data.user_id');
        $resident1 = User::findOrFail($res1UserId);

        $res2UserId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Flat 102 Owner',
            'email' => 'res2@gk1.in',
            'phone' => '9876541003',
            'role_slug' => 'resident',
        ])->assertCreated()->json('data.user_id');
        $resident2 = User::findOrFail($res2UserId);

        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $resident1->id,
            'flat_id' => $flat1->id,
            'resident_type' => 'owner',
            'name' => 'Flat 101 Owner',
            'mobile' => '+919876541002',
            'email' => 'res1@gk1.in',
            'verification_status' => 'verified',
            'account_status' => 'active',
            'is_primary_contact' => true,
        ]);
        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $resident2->id,
            'flat_id' => $flat2->id,
            'resident_type' => 'owner',
            'name' => 'Flat 102 Owner',
            'mobile' => '+919876541003',
            'verification_status' => 'verified',
            'account_status' => 'active',
            'is_primary_contact' => true,
        ]);

        // Create Gate + start & end Guard Shift
        $gateId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/gates', [
            'name' => 'Main Gate',
            'code' => 'MG1',
            'gate_type' => 'main',
        ])->assertCreated()->json('data.id');

        $shiftId = $this->actingAs($guard)->postJson('/api/v1/society/guard-shifts/start', [
            'gate_id' => $gateId,
            'shift_name' => 'morning',
        ])->assertCreated()->json('data.id');

        // Privacy check: guard flat lookup must NOT leak resident mobile/email
        $flatLookupRes = $this->actingAs($guard)->getJson('/api/v1/society/gate/flats')->assertOk();
        $flatLookupRes->assertJsonPath('data.flats.0.occupant_display_name', 'Flat 101 Owner')
            ->assertJsonMissingPath('data.flats.0.mobile')
            ->assertJsonMissingPath('data.flats.0.email');

        // Guard logs walk-in visitor -> pending_approval
        $entryId = $this->actingAs($guard)->postJson('/api/v1/society/visitors/check-in', [
            'gate_id' => $gateId,
            'flat_id' => $flat1->id,
            'name' => 'Suresh Guest',
            'phone' => '9988776655',
            'visitor_type' => 'guest',
            'purpose' => 'Family visit',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending_approval')
            ->json('data.id');

        // Resident 2 (different flat) CANNOT approve Resident 1's visitor
        $this->actingAs($resident2)->postJson("/api/v1/society/visitors/{$entryId}/approve")
            ->assertStatus(403)
            ->assertJsonPath('code', 'FLAT_ACCESS_DENIED');

        // Resident 1 approves -> visitor status becomes inside
        $this->actingAs($resident1)->postJson("/api/v1/society/visitors/{$entryId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'inside');

        // Guard checks out visitor -> exited
        $this->actingAs($guard)->postJson("/api/v1/society/visitors/{$entryId}/check-out")
            ->assertOk()
            ->assertJsonPath('data.status', 'exited');

        // Resident 1 issues single-use guest pass
        $passRes = $this->actingAs($resident1)->postJson('/api/v1/society/visitor-passes', [
            'flat_id' => $flat1->id,
            'visitor_name' => 'Courier Guest',
            'visitor_phone' => '9811100022',
            'valid_until' => now()->addHours(6)->toIso8601String(),
        ])->assertCreated();
        $passCode = $passRes->json('data.pass_code');

        // Resident 2 cannot issue pass for Resident 1's flat
        $this->actingAs($resident2)->postJson('/api/v1/society/visitor-passes', [
            'flat_id' => $flat1->id,
            'visitor_name' => 'Unauthorized',
            'valid_until' => now()->addHours(6)->toIso8601String(),
        ])->assertStatus(403);

        // Guard verifies single-use pass -> auto-approved inside; second use blocked
        $this->actingAs($guard)->postJson('/api/v1/society/visitors/check-in', [
            'gate_id' => $gateId,
            'pass_code' => $passCode,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'inside')
            ->assertJsonPath('data.entry_mode', 'qr_pass');

        $this->actingAs($guard)->postJson('/api/v1/society/visitors/check-in', [
            'gate_id' => $gateId,
            'pass_code' => $passCode,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PASS_INVALID_OR_EXPIRED');

        // Blacklist check blocks visitor
        Visitor::withoutGlobalScope('society')
            ->where('society_id', $soc['society']->id)
            ->where('phone', '+919988776655')
            ->update(['is_blacklisted' => true]);

        $this->actingAs($guard)->postJson('/api/v1/society/visitors/check-in', [
            'gate_id' => $gateId,
            'flat_id' => $flat1->id,
            'name' => 'Suresh Guest',
            'phone' => '9988776655',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VISITOR_BLACKLISTED');

        // Offline sync idempotency
        $batchPayload = [
            'entries' => [[
                'client_offline_id' => 'off-1001',
                'flat_id' => $flat1->id,
                'name' => 'Offline Plumber',
                'phone' => '9765432109',
                'visitor_type' => 'service',
                'entered_at' => now()->subMinutes(10)->toIso8601String(),
            ]],
        ];

        $this->actingAs($guard)->postJson('/api/v1/society/visitors/offline-sync', $batchPayload)
            ->assertOk()
            ->assertJsonPath('data.synced_count', 1);

        $this->actingAs($guard)->postJson('/api/v1/society/visitors/offline-sync', $batchPayload)
            ->assertOk()
            ->assertJsonPath('data.synced_count', 0)
            ->assertJsonPath('data.skipped_duplicates', 1);

        // Close guard shift with handover notes
        $this->actingAs($guard)->postJson("/api/v1/society/guard-shifts/{$shiftId}/end", [
            'handover_notes' => 'All clear',
            'incidents_count' => 0,
        ])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_deliveries_domestic_help_and_vehicle_gate_tracking(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('GK2', 'admin@gk2.in');

        $bldg = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Tower B',
            'code' => 'B',
            'type' => 'tower',
            'total_floors' => 2,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'B-201',
            'flat_type' => '3BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        Vehicle::create([
            'society_id' => $soc['society']->id,
            'flat_id' => $flat->id,
            'vehicle_number' => 'MH12CD5555',
            'vehicle_type' => 'car',
            'is_active' => true,
        ]);

        $guard = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'B Guard',
                'email' => 'guard@gk2.in',
                'phone' => '9876542001',
                'role_slug' => 'security_guard',
            ])->assertCreated()->json('data.user_id')
        );

        // Delivery log -> collect
        $delivId = $this->actingAs($guard)->postJson('/api/v1/society/deliveries', [
            'flat_id' => $flat->id,
            'courier_company' => 'Swiggy Instamart',
            'delivery_agent_name' => 'Ajay',
            'package_type' => 'grocery',
            'leave_at_gate' => true,
        ])->assertCreated()->assertJsonPath('data.status', 'at_gate')->json('data.id');

        $this->actingAs($guard)->postJson("/api/v1/society/deliveries/{$delivId}/collect", [
            'collected_by_name' => 'Flat Member',
        ])->assertOk()->assertJsonPath('data.status', 'collected_at_gate');

        // Domestic help register (admin) -> check-in & check-out (guard)
        $workerId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/domestic-help', [
            'name' => 'Sunita Devi',
            'phone' => '9822211100',
            'category' => 'maid',
            'assigned_flat_ids' => [$flat->id],
        ])->assertCreated()->json('data.id');

        $this->actingAs($guard)->postJson("/api/v1/society/domestic-help/{$workerId}/check-in", [
            'flat_id' => $flat->id,
        ])->assertCreated()->assertJsonPath('data.status', 'inside');

        $this->actingAs($guard)->postJson("/api/v1/society/domestic-help/{$workerId}/check-out")
            ->assertOk()->assertJsonPath('data.status', 'exited');

        // Vehicle entry automatically links registered resident car -> exit
        $vehLogId = $this->actingAs($guard)->postJson('/api/v1/society/vehicle-logs/entry', [
            'vehicle_number' => 'mh 12 cd 5555',
        ])->assertCreated()
            ->assertJsonPath('data.driver_type', 'resident')
            ->assertJsonPath('data.flat_id', $flat->id)
            ->json('data.id');

        $this->actingAs($guard)->postJson("/api/v1/society/vehicle-logs/{$vehLogId}/exit")
            ->assertOk()->assertJsonPath('data.status', 'exited');
    }

    public function test_strict_cross_society_tenant_isolation_for_gatekeeper_entities(): void
    {
        $socA = $this->createOperationalSocietyWithAdmin('GKA', 'admin@gka.in');
        $socB = $this->createOperationalSocietyWithAdmin('GKB', 'admin@gkb.in');

        $bldgB = Building::create([
            'society_id' => $socB['society']->id,
            'name' => 'B Tower',
            'code' => 'BT',
            'type' => 'tower',
            'total_floors' => 2,
            'is_active' => true,
        ]);
        $flatB = Flat::create([
            'society_id' => $socB['society']->id,
            'building_id' => $bldgB->id,
            'flat_number' => 'BT-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'vacant',
            'ownership_type' => 'freehold',
        ]);

        $entryBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/visitors/check-in', [
            'flat_id' => $flatB->id,
            'name' => 'B Secret Visitor',
            'phone' => '9876599999',
        ])->assertCreated()->json('data.id');

        $passBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/visitor-passes', [
            'flat_id' => $flatB->id,
            'visitor_name' => 'B Guest',
            'valid_until' => now()->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        $delivBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/deliveries', [
            'flat_id' => $flatB->id,
            'courier_company' => 'BlueDart',
            'delivery_agent_name' => 'Ravi',
            'package_type' => 'parcel',
        ])->assertCreated()->json('data.id');

        $workerBId = $this->actingAs($socB['admin'])->postJson('/api/v1/society/domestic-help', [
            'name' => 'B Cook',
            'phone' => '9876588888',
            'category' => 'cook',
        ])->assertCreated()->json('data.id');

        // Society A admin cannot read or act on ANY Society B gatekeeper entity
        $this->actingAs($socA['admin'])->getJson('/api/v1/society/visitors')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($socA['admin'])->postJson("/api/v1/society/visitors/{$entryBId}/approve")->assertStatus(404);
        $this->actingAs($socA['admin'])->postJson("/api/v1/society/visitors/{$entryBId}/check-out")->assertStatus(404);
        $this->actingAs($socA['admin'])->postJson("/api/v1/society/visitor-passes/{$passBId}/cancel")->assertStatus(404);
        $this->actingAs($socA['admin'])->postJson("/api/v1/society/deliveries/{$delivBId}/collect", ['collected_by_name' => 'X'])->assertStatus(404);
        $this->actingAs($socA['admin'])->postJson("/api/v1/society/domestic-help/{$workerBId}/check-in")->assertStatus(404);
    }

    public function test_visitor_delivery_and_notice_events_trigger_in_app_notifications(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('NTF1', 'admin@ntf1.in');
        $bldg = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Tower N',
            'code' => 'TN',
            'type' => 'tower',
            'total_floors' => 2,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'TN-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        $resCreate = $this->actingAs($soc['admin'])->postJson('/api/v1/society/residents', [
            'flat_id' => $flat->id,
            'resident_type' => 'owner',
            'name' => 'Nisha Resident',
            'mobile' => '9876548801',
            'email' => 'nisha@ntf1.in',
            'login_password' => 'Resident!123',
        ])->assertCreated();
        $residentUser = User::findOrFail($resCreate->json('data.user_id'));

        $guard = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Guard N',
                'email' => 'guard@ntf1.in',
                'phone' => '9876548802',
                'role_slug' => 'security_guard',
            ])->assertCreated()->json('data.user_id')
        );

        // Guard logs walk-in visitor -> resident receives in-app notification
        $entryId = $this->actingAs($guard)->postJson('/api/v1/society/visitors/check-in', [
            'flat_id' => $flat->id,
            'name' => 'Courier Guest',
            'phone' => '9811112222',
            'visitor_type' => 'guest',
        ])->assertCreated()->json('data.id');

        $this->actingAs($residentUser)->getJson('/api/v1/society/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        // Resident approves visitor -> guard receives decision notification
        $this->actingAs($residentUser)->postJson("/api/v1/society/visitors/{$entryId}/approve")
            ->assertOk();

        $this->actingAs($guard)->getJson('/api/v1/society/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        // Guard logs delivery & collects without body (default collected_by_name)
        $delivId = $this->actingAs($guard)->postJson('/api/v1/society/deliveries', [
            'flat_id' => $flat->id,
            'courier_company' => 'Amazon',
            'delivery_agent_name' => 'Raju',
            'package_type' => 'parcel',
            'leave_at_gate' => true,
        ])->assertCreated()->json('data.id');

        $this->actingAs($guard)->postJson("/api/v1/society/deliveries/{$delivId}/collect")
            ->assertOk()
            ->assertJsonPath('data.status', 'collected_at_gate');

        // Resident now has 2 unread notifications (visitor + delivery), marks all read
        $this->actingAs($residentUser)->getJson('/api/v1/society/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2);

        $this->actingAs($residentUser)->postJson('/api/v1/society/notifications/read-all')
            ->assertOk();

        $this->actingAs($residentUser)->getJson('/api/v1/society/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
    }
}
