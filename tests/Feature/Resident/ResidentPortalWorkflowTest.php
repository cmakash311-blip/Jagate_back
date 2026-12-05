<?php

namespace Tests\Feature\Resident;

use App\Models\User;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class ResidentPortalWorkflowTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_resident_household_pets_preferences_directory_and_move_request_workflow(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('RES1', 'admin@res1.in');

        $bldg = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Rosewood',
            'code' => 'R',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flat1 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'R-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $flat2 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'R-102',
            'flat_type' => '3BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        $resUserId = $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
            'name' => 'Kiran Patel',
            'email' => 'kiran@res1.in',
            'phone' => '9876545001',
            'role_slug' => 'resident',
        ])->assertCreated()->json('data.user_id');
        $resUser = User::findOrFail($resUserId);

        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $resUser->id,
            'flat_id' => $flat1->id,
            'resident_type' => 'owner',
            'name' => 'Kiran Patel',
            'mobile' => '+919876545001',
            'email' => 'kiran@res1.in',
            'verification_status' => 'verified',
            'account_status' => 'active',
            'is_primary_contact' => true,
        ]);
        Resident::create([
            'society_id' => $soc['society']->id,
            'flat_id' => $flat2->id,
            'resident_type' => 'owner',
            'name' => 'Neighbor Two',
            'mobile' => '+919876599999',
            'email' => 'neighbor@res1.in',
            'verification_status' => 'verified',
            'account_status' => 'active',
            'is_primary_contact' => true,
        ]);

        // Add family member, vehicle, and pet on own flat
        $this->actingAs($resUser)->postJson('/api/v1/society/resident/family-members', [
            'flat_id' => $flat1->id,
            'name' => 'Meera Patel',
            'relationship' => 'spouse',
        ])->assertCreated();

        $this->actingAs($resUser)->postJson('/api/v1/society/resident/vehicles', [
            'flat_id' => $flat1->id,
            'vehicle_number' => 'MH14XY1122',
            'vehicle_type' => 'ev',
        ])->assertCreated();

        $this->actingAs($resUser)->postJson('/api/v1/society/resident/pets', [
            'flat_id' => $flat1->id,
            'name' => 'Bruno',
            'species' => 'dog',
            'breed' => 'Indie',
        ])->assertCreated();

        // Cross-flat mutation strictly blocked
        $this->actingAs($resUser)->postJson('/api/v1/society/resident/pets', [
            'flat_id' => $flat2->id,
            'name' => 'Hacked Pet',
            'species' => 'cat',
        ])->assertStatus(403)->assertJsonPath('code', 'FLAT_ACCESS_DENIED');

        $this->actingAs($resUser)->getJson('/api/v1/society/resident/household')
            ->assertOk()
            ->assertJsonCount(1, 'data.family_members')
            ->assertJsonCount(1, 'data.vehicles')
            ->assertJsonCount(1, 'data.pets');

        // Visitor/Delivery preferences update
        $this->actingAs($resUser)->patchJson('/api/v1/society/resident/preferences', [
            'auto_approve_deliveries' => true,
            'quiet_hours_dnd' => true,
            'dnd_start' => '22:00',
            'dnd_end' => '07:00',
        ])->assertOk()
            ->assertJsonPath('data.preference.auto_approve_deliveries', true)
            ->assertJsonPath('data.preference.quiet_hours_dnd', true);

        // Privacy-safe neighbor & committee directory excludes neighbor mobile/email
        $dirRes = $this->actingAs($resUser)->getJson('/api/v1/society/resident/directory')->assertOk();
        $dirRes->assertJsonMissingPath('data.neighbors.0.mobile')
            ->assertJsonMissingPath('data.neighbors.0.email')
            ->assertJsonPath('data.neighbors.1.resident_name', 'Neighbor Two');

        // Dues endpoint returns formatted INR
        $this->actingAs($resUser)->getJson('/api/v1/society/resident/dues')
            ->assertOk()
            ->assertJsonPath('data.currency', 'INR');

        // Move-in request submit & Admin review
        $moveId = $this->actingAs($resUser)->postJson('/api/v1/society/resident/move-requests', [
            'flat_id' => $flat1->id,
            'request_type' => 'move_in',
            'preferred_date' => now()->addDays(2)->toDateString(),
            'lift_required' => true,
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        $this->actingAs($soc['admin'])->postJson("/api/v1/society/move-requests/{$moveId}/review", [
            'status' => 'approved',
            'review_remarks' => 'Service lift booked 10am-1pm',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_cross_society_resident_cannot_access_other_society_move_requests(): void
    {
        $socA = $this->createOperationalSocietyWithAdmin('RESA', 'admin@resa.in');
        $socB = $this->createOperationalSocietyWithAdmin('RESB', 'admin@resb.in');

        $bldgB = Building::create([
            'society_id' => $socB['society']->id,
            'name' => 'Tower B',
            'code' => 'TB',
            'type' => 'tower',
            'total_floors' => 2,
            'is_active' => true,
        ]);
        $flatB = Flat::create([
            'society_id' => $socB['society']->id,
            'building_id' => $bldgB->id,
            'flat_number' => 'TB-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'vacant',
            'ownership_type' => 'freehold',
        ]);

        $resBUser = User::findOrFail(
            $this->actingAs($socB['admin'])->postJson('/api/v1/society/users', [
                'name' => 'B Resident',
                'email' => 'resb@resb.in',
                'phone' => '9876549001',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user_id')
        );
        Resident::create([
            'society_id' => $socB['society']->id,
            'user_id' => $resBUser->id,
            'flat_id' => $flatB->id,
            'resident_type' => 'owner',
            'name' => 'B Resident',
            'mobile' => '+919876549001',
            'verification_status' => 'verified',
            'account_status' => 'active',
        ]);

        $moveBId = $this->actingAs($resBUser)->postJson('/api/v1/society/resident/move-requests', [
            'flat_id' => $flatB->id,
            'request_type' => 'move_out',
            'preferred_date' => now()->addDays(5)->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->actingAs($socA['admin'])->getJson('/api/v1/society/move-requests')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($socA['admin'])->postJson("/api/v1/society/move-requests/{$moveBId}/review", [
            'status' => 'approved',
        ])->assertStatus(404);
    }
}
