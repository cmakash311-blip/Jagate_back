<?php

namespace Tests\Feature\Society;

use App\Core\Exceptions\TenantContextMissingException;
use App\Modules\Platform\Models\Role;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_society_a_admin_cannot_view_or_mutate_society_b_records(): void
    {
        $a = $this->createOperationalSocietyWithAdmin('ALFA', 'admin@alfa.in');
        $b = $this->createOperationalSocietyWithAdmin('BETA', 'admin@beta.in');

        $bldgA = Building::create([
            'society_id' => $a['society']->id,
            'name' => 'Alpha Tower',
            'code' => 'A',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);

        $bldgB = Building::create([
            'society_id' => $b['society']->id,
            'name' => 'Beta Tower',
            'code' => 'B',
            'type' => 'tower',
            'total_floors' => 4,
            'is_active' => true,
        ]);

        $flatBRes = $this->actingAs($b['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $bldgB->id,
            'flat_number' => 'B-101',
            'flat_type' => '2BHK',
        ])->assertCreated();
        $flatBId = $flatBRes->json('data.id');

        $residentBRes = $this->actingAs($b['admin'])->postJson('/api/v1/society/residents', [
            'flat_id' => $flatBId,
            'resident_type' => 'owner',
            'name' => 'Beta Owner',
            'mobile' => '9876543211',
        ])->assertCreated();
        $residentBId = $residentBRes->json('data.id');

        $tenantBRes = $this->actingAs($b['admin'])->postJson('/api/v1/society/tenants', [
            'flat_id' => $flatBId,
            'name' => 'Beta Tenant',
            'mobile' => '9876543212',
            'lease_start_date' => '2026-12-01',
        ])->assertCreated();
        $tenantBId = $tenantBRes->json('data.id');

        $docBRes = $this->actingAs($b['admin'])->post('/api/v1/society/tenants/'.$tenantBId.'/documents', [
            'document_type' => 'rent_agreement',
            'title' => 'Beta Secret Lease',
            'file' => UploadedFile::fake()->createWithContent('lease.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"),
        ])->assertCreated();
        $docBId = $docBRes->json('data.id');

        // Society A tries reading/modifying Society B entities -> blocked (404 due to scoped binding / 422 due to scoped exists rule)
        $this->actingAs($a['admin'])->getJson('/api/v1/society/buildings')
            ->assertOk()
            ->assertJsonCount(1, 'data.buildings')
            ->assertJsonPath('data.buildings.0.id', $bldgA->id);

        $this->actingAs($a['admin'])->patchJson("/api/v1/society/buildings/{$bldgB->id}", ['name' => 'Hacked'])
            ->assertStatus(404);

        $this->actingAs($a['admin'])->getJson("/api/v1/society/flats/{$flatBId}")
            ->assertStatus(404);

        $this->actingAs($a['admin'])->postJson('/api/v1/society/flats', [
            'building_id' => $bldgB->id,
            'flat_number' => 'HACK-1',
            'flat_type' => '2BHK',
        ])->assertStatus(422);

        $this->actingAs($a['admin'])->getJson("/api/v1/society/residents/{$residentBId}")
            ->assertStatus(404);

        $this->actingAs($a['admin'])->postJson("/api/v1/society/tenants/{$tenantBId}/approve", [
            'decision' => 'approved',
        ])->assertStatus(404);

        $this->actingAs($a['admin'])->getJson("/api/v1/society/tenants/{$tenantBId}/documents/{$docBId}/download")
            ->assertStatus(404);

        // Spoofing Society B's ID in X-Society-ID fails closed with 403
        $this->actingAs($a['admin'])
            ->withHeader('X-Society-ID', (string) $b['society']->id)
            ->getJson('/api/v1/society/profile')
            ->assertStatus(403)
            ->assertJsonPath('code', 'TENANT_ACCESS_DENIED');
    }

    public function test_multi_society_user_must_select_active_society_and_isolated_by_header(): void
    {
        $a = $this->createOperationalSocietyWithAdmin('ONE', 'multi@soc.in');
        $b = $this->createOperationalSocietyWithAdmin('TWO', 'other@soc.in');

        $role = Role::query()->where('scope', 'society')->where('slug', 'society_admin')->firstOrFail();
        UserSociety::create([
            'user_id' => $a['admin']->id,
            'society_id' => $b['society']->id,
            'role_id' => $role->id,
            'is_primary' => false,
            'status' => 'active',
        ]);

        // Without X-Society-ID header -> 409 conflict prompting selection
        $this->actingAs($a['admin'])
            ->getJson('/api/v1/society/profile')
            ->assertStatus(409)
            ->assertJsonPath('code', 'SOCIETY_SELECTION_REQUIRED');

        // Selecting Society TWO via X-Society-ID works strictly in TWO's scope
        $this->actingAs($a['admin'])
            ->withHeader('X-Society-ID', (string) $b['society']->id)
            ->getJson('/api/v1/society/profile')
            ->assertOk()
            ->assertJsonPath('data.society.code', 'TWO');
    }

    public function test_suspended_society_subscription_is_blocked(): void
    {
        $a = $this->createOperationalSocietyWithAdmin('SUSP', 'susp@soc.in');
        $a['society']->update(['status' => 'suspended', 'is_active' => false]);

        $this->actingAs($a['admin'])
            ->getJson('/api/v1/society/buildings')
            ->assertStatus(403)
            ->assertJsonPath('code', 'SOCIETY_SUBSCRIPTION_INACTIVE');
    }

    public function test_querying_tenant_scoped_model_without_tenant_context_fails_closed(): void
    {
        $this->expectException(TenantContextMissingException::class);
        Flat::query()->count();
    }
}
