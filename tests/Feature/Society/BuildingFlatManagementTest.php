<?php

namespace Tests\Feature\Society;

use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BuildingFlatManagementTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_building_wings_floors_flats_and_ownership_transfer_workflow(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('GOKUL', 'admin@gokul.in');

        $bldgRes = $this->actingAs($fix['admin'])->postJson('/api/v1/society/buildings', [
            'name' => 'Gokul Heights',
            'code' => 'gh1',
            'type' => 'tower',
            'total_floors' => 3,
            'auto_create_floors' => true,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'GH1')
            ->assertJsonCount(3, 'data.floors');

        $buildingId = $bldgRes->json('data.id');
        $floor1Id = $bldgRes->json('data.floors.0.id');

        $wingRes = $this->actingAs($fix['admin'])->postJson("/api/v1/society/buildings/{$buildingId}/wings", [
            'name' => 'East Wing',
            'code' => 'e',
        ])->assertCreated()
            ->assertJsonPath('data.code', 'E');

        $wingId = $wingRes->json('data.id');

        $flatRes = $this->actingAs($fix['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $buildingId,
            'wing_id' => $wingId,
            'floor_id' => $floor1Id,
            'flat_number' => 'GH-101',
            'flat_type' => '2BHK',
            'carpet_area_sqft' => 920,
            'parking_allocation' => 'P1-12',
            'parking_slots_count' => 1,
        ])->assertCreated()
            ->assertJsonPath('data.occupancy_status', 'vacant');

        $flatId = $flatRes->json('data.id');

        // Transfer ownership to initial owner
        $this->actingAs($fix['admin'])->postJson("/api/v1/society/flats/{$flatId}/transfer-ownership", [
            'new_owner_name' => 'Aarav Mehta',
            'new_owner_mobile' => '9876543210',
            'new_owner_email' => 'aarav@example.in',
            'transfer_date' => '2026-01-10',
            'notes' => 'Primary builder possession',
        ])->assertOk()
            ->assertJsonPath('data.new_owner.mobile', '+919876543210')
            ->assertJsonPath('data.flat.occupancy_status', 'owner_occupied');

        // Transfer ownership to second owner -> previous owner marks moved_out
        $this->actingAs($fix['admin'])->postJson("/api/v1/society/flats/{$flatId}/transfer-ownership", [
            'new_owner_name' => 'Priya Nair',
            'new_owner_mobile' => '9876500000',
            'transfer_date' => '2026-12-01',
            'notes' => 'Resale deed #992',
        ])->assertOk()
            ->assertJsonPath('data.new_owner.name', 'Priya Nair');

        $this->assertDatabaseHas('residents', [
            'flat_id' => $flatId,
            'name' => 'Aarav Mehta',
            'account_status' => 'moved_out',
        ]);

        $this->actingAs($fix['admin'])->getJson("/api/v1/society/flats/{$flatId}")
            ->assertOk()
            ->assertJsonCount(2, 'data.flat.histories');
    }

    public function test_flat_creation_enforces_subscription_plan_max_flats_limit(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('FREE1', 'admin@free1.in', 'free');
        SubscriptionPlan::query()->where('slug', 'free')->update(['max_flats' => 1]);

        $bldg = $this->actingAs($fix['admin'])->postJson('/api/v1/society/buildings', [
            'name' => 'Block A',
            'code' => 'A',
            'type' => 'block',
            'total_floors' => 2,
        ])->assertCreated();
        $bldgId = $bldg->json('data.id');

        $this->actingAs($fix['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $bldgId,
            'flat_number' => 'A-101',
            'flat_type' => '1BHK',
        ])->assertCreated();

        $this->actingAs($fix['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $bldgId,
            'flat_number' => 'A-102',
            'flat_type' => '1BHK',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PLAN_FLAT_LIMIT_EXCEEDED');
    }
}
