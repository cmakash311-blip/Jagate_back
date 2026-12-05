<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocietyAndAdminManagementTest extends TestCase
{
    use CreatesPlatformUsers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_super_admin_can_create_society_with_logo_admin_and_plan(): void
    {
        Storage::fake('public');
        $admin = $this->createSuperAdmin();
        $standardPlan = SubscriptionPlan::query()->where('slug', 'standard')->firstOrFail();

        $response = $this->actingAs($admin)->post('/api/v1/platform/societies', [
            'name' => 'Gokuldham Residency',
            'code' => 'GOKUL01',
            'address_line_1' => 'Powder Gali, Goregaon East',
            'city' => 'Mumbai',
            'state' => 'Maharashtra',
            'pin_code' => '400063',
            'contact_name' => 'Aatmaram Bhide',
            'contact_phone' => '9820098200',
            'contact_email' => 'office@gokuldham.in',
            'pan_number' => 'ABCDE1234F',
            'gst_number' => '27ABCDE1234F1Z5',
            'plan_id' => $standardPlan->id,
            'billing_cycle' => 'trial',
            'admin_name' => 'Society Secretary',
            'admin_email' => 'secretary@gokuldham.in',
            'admin_phone' => '9820098201',
            'logo' => UploadedFile::fake()->image('society.png', 120, 120),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.code', 'GOKUL01')
            ->assertJsonPath('data.contact_phone', '+919820098200')
            ->assertJsonPath('data.primary_admin.email', 'secretary@gokuldham.in')
            ->assertJsonPath('data.subscription.plan_slug', 'standard');

        $society = Society::query()->where('code', 'GOKUL01')->firstOrFail();
        $this->assertNotNull($society->logo_path);
        Storage::disk('public')->assertExists(substr($society->logo_path, strlen('public:')));

        // Logo stream endpoint returns safe image with nosniff
        $this->get("/api/v1/files/society-logo/{$society->id}")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Duplicate code is rejected
        $this->actingAs($admin)->postJson('/api/v1/platform/societies', [
            'name' => 'Duplicate Society',
            'code' => 'GOKUL01',
            'address_line_1' => 'Street 1',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'pin_code' => '411001',
            'contact_phone' => '9876500001',
            'contact_email' => 'dup@society.in',
        ])->assertStatus(422);
    }

    public function test_super_admin_can_toggle_society_status_and_modules(): void
    {
        $admin = $this->createSuperAdmin();
        $society = Society::create([
            'name' => 'Shanti Niketan',
            'code' => 'SHANTI01',
            'address_line_1' => 'MG Road',
            'city' => 'Bengaluru',
            'state' => 'Karnataka',
            'pin_code' => '560001',
            'contact_phone' => '+919845012345',
            'contact_email' => 'info@shanti.in',
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->postJson("/api/v1/platform/societies/{$society->id}/status", [
            'status' => 'suspended',
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->actingAs($admin)->postJson("/api/v1/platform/societies/{$society->id}/modules", [
            'module_key' => 'gatekeeper',
            'is_enabled' => false,
        ])->assertOk();

        $this->assertDatabaseHas('society_modules', [
            'society_id' => $society->id,
            'module_key' => 'gatekeeper',
            'is_enabled' => false,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'society_id' => $society->id,
            'action' => 'society.status_changed',
        ]);
    }
}
