<?php

namespace Tests\Feature\Society;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ResidentTenantFamilyVehicleTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_society_profile_resident_tenant_family_and_vehicle_workflows(): void
    {
        $fix = $this->createOperationalSocietyWithAdmin('PALM', 'admin@palm.in');

        // 1. Update society profile + rules + logo
        $this->actingAs($fix['admin'])->post('/api/v1/society/profile', [
            'rules_and_regulations' => 'No loud music after 10 PM.',
            'contact_phone' => '9876543219',
            'logo' => UploadedFile::fake()->image('palm.png', 100, 100),
        ])->assertOk()
            ->assertJsonPath('data.society.rules_and_regulations', 'No loud music after 10 PM.')
            ->assertJsonPath('data.society.contact_phone', '+919876543219');

        // 2. Building + Flat
        $bldgId = $this->actingAs($fix['admin'])->postJson('/api/v1/society/buildings', [
            'name' => 'Palm Tower',
            'code' => 'P',
            'type' => 'tower',
            'total_floors' => 4,
        ])->assertCreated()->json('data.id');

        $flatId = $this->actingAs($fix['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $bldgId,
            'flat_number' => 'P-401',
            'flat_type' => '3BHK',
        ])->assertCreated()->json('data.id');

        // 3. Resident owner registration with photo + verification
        $residentId = $this->actingAs($fix['admin'])->post('/api/v1/society/residents', [
            'flat_id' => $flatId,
            'resident_type' => 'owner',
            'name' => 'Vikram Joshi',
            'mobile' => '9820012345',
            'email' => 'vikram@example.in',
            'photo' => UploadedFile::fake()->image('vikram.jpg', 120, 120),
        ])->assertCreated()
            ->assertJsonPath('data.verification_status', 'pending')
            ->json('data.id');

        $this->actingAs($fix['admin'])->postJson("/api/v1/society/residents/{$residentId}/verify", [
            'verification_status' => 'verified',
        ])->assertOk()->assertJsonPath('data.verification_status', 'verified');

        $this->actingAs($fix['admin'])->get("/api/v1/society/residents/{$residentId}/photo")
            ->assertOk();

        // 4. Family member + permissions
        $familyId = $this->actingAs($fix['admin'])->postJson('/api/v1/society/family-members', [
            'primary_resident_id' => $residentId,
            'name' => 'Ananya Joshi',
            'relationship' => 'spouse',
            'mobile' => '9820099999',
            'can_invite_visitors' => true,
            'can_approve_visitors' => true,
            'can_manage_vehicles' => true,
            'can_view_maintenance' => false,
        ])->assertCreated()
            ->assertJsonPath('data.can_manage_vehicles', true)
            ->json('data.id');

        // 5. Vehicle linked to flat & family member
        $this->actingAs($fix['admin'])->postJson('/api/v1/society/vehicles', [
            'flat_id' => $flatId,
            'family_member_id' => $familyId,
            'vehicle_number' => 'mh 12 ab 9876',
            'vehicle_type' => 'ev',
            'make_model' => 'Tata Nexon EV',
            'parking_slot' => 'EV-04',
        ])->assertCreated()
            ->assertJsonPath('data.vehicle_number', 'MH12AB9876');

        // 6. Tenant onboarding -> document upload -> approval -> lease renew -> move-out
        $tenantId = $this->actingAs($fix['admin'])->postJson('/api/v1/society/tenants', [
            'flat_id' => $flatId,
            'owner_resident_id' => $residentId,
            'name' => 'Rohan Kulkarni',
            'mobile' => '9811122233',
            'monthly_rent_rupees' => 35000,
            'security_deposit_rupees' => 100000,
            'lease_start_date' => '2026-12-01',
            'lease_end_date' => '2027-11-30',
        ])->assertCreated()
            ->assertJsonPath('data.monthly_rent_paise', 3500000)
            ->assertJsonPath('data.approval_status', 'pending')
            ->json('data.id');

        // Reject spoofed PHP payload claiming to be a PDF
        $this->actingAs($fix['admin'])
            ->withHeader('Accept', 'application/json')
            ->post("/api/v1/society/tenants/{$tenantId}/documents", [
                'document_type' => 'rent_agreement',
                'title' => 'Malicious Fake PDF',
                'file' => UploadedFile::fake()->createWithContent('evil.pdf', '<?php echo "spoofed"; ?>'),
            ])->assertStatus(422);

        $docId = $this->actingAs($fix['admin'])->post("/api/v1/society/tenants/{$tenantId}/documents", [
            'document_type' => 'rent_agreement',
            'title' => 'Registered Leave & License',
            'file' => UploadedFile::fake()->createWithContent('agreement.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"),
        ])->assertCreated()->json('data.id');

        $this->actingAs($fix['admin'])->get("/api/v1/society/tenants/{$tenantId}/documents/{$docId}/download")
            ->assertOk();

        $this->actingAs($fix['admin'])->postJson("/api/v1/society/tenants/{$tenantId}/approve", [
            'decision' => 'approved',
            'police_verification_status' => 'verified',
        ])->assertOk()->assertJsonPath('data.approval_status', 'approved');

        $this->actingAs($fix['admin'])->postJson("/api/v1/society/tenants/{$tenantId}/renew", [
            'new_lease_end_date' => '2028-11-30',
            'monthly_rent_rupees' => 38000,
        ])->assertOk()->assertJsonPath('data.monthly_rent_paise', 3800000);

        $this->actingAs($fix['admin'])->postJson("/api/v1/society/tenants/{$tenantId}/move-out", [
            'move_out_date' => '2026-12-15',
            'notes' => 'Relocated city',
        ])->assertOk()->assertJsonPath('data.approval_status', 'moved_out');

        $this->assertDatabaseHas('flats', [
            'id' => $flatId,
            'occupancy_status' => 'owner_occupied',
        ]);
    }
}
