<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformOperationsTest extends TestCase
{
    use CreatesPlatformUsers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_dashboard_computes_real_mrr_arr_and_society_counts(): void
    {
        $admin = $this->createSuperAdmin();
        $standard = SubscriptionPlan::query()->where('slug', 'standard')->firstOrFail();

        $society = Society::create([
            'name' => 'Emerald Park',
            'code' => 'EMRLD01',
            'address_line_1' => 'Link Road',
            'city' => 'Surat',
            'state' => 'Gujarat',
            'pin_code' => '395007',
            'contact_phone' => '+919898012345',
            'contact_email' => 'office@emerald.in',
            'status' => 'active',
            'is_active' => true,
        ]);

        app(SubscriptionService::class)->activate($society, $standard, 'monthly', $admin, markPaid: true);

        $this->actingAs($admin)->getJson('/api/v1/platform/dashboard')
            ->assertOk()
            ->assertJsonPath('data.kpis.total_societies', 1)
            ->assertJsonPath('data.kpis.active_societies', 1)
            ->assertJsonPath('data.kpis.active_subscriptions', 1)
            ->assertJsonPath('data.kpis.mrr_paise', 249900)
            ->assertJsonPath('data.kpis.arr_paise', 2998800);
    }

    public function test_role_permissions_restrict_support_staff_from_billing_and_settings(): void
    {
        $support = $this->createPlatformStaff('platform_support', 'support@jagate.in');

        // Support can view tickets & dashboard
        $this->actingAs($support)->getJson('/api/v1/platform/dashboard')->assertOk();
        $this->actingAs($support)->getJson('/api/v1/platform/support-tickets')->assertOk();

        // Support CANNOT manage plans or global settings
        $this->actingAs($support)->postJson('/api/v1/platform/plans', [])->assertStatus(403);
        $this->actingAs($support)->getJson('/api/v1/platform/settings')->assertStatus(403);
    }

    public function test_support_tickets_announcements_settings_and_health(): void
    {
        $admin = $this->createSuperAdmin();

        $ticketRes = $this->actingAs($admin)->postJson('/api/v1/platform/support-tickets', [
            'subject' => 'Onboarding assistance',
            'description' => 'Need help importing 200 flats.',
            'category' => 'onboarding',
            'priority' => 'high',
        ])->assertCreated();

        $ticketId = $ticketRes->json('data.id');
        $this->actingAs($admin)->postJson("/api/v1/platform/support-tickets/{$ticketId}/reply", [
            'message' => 'Assigned onboarding specialist.',
        ])->assertCreated();

        $this->actingAs($admin)->postJson('/api/v1/platform/announcements', [
            'title' => 'Scheduled Maintenance',
            'content' => 'Brief maintenance window Sunday 2 AM IST.',
            'audience' => 'all_societies',
            'priority' => 'info',
            'is_published' => true,
        ])->assertCreated();

        $this->actingAs($admin)->postJson('/api/v1/platform/settings', [
            'settings' => [
                ['key' => 'default_grace_period_days', 'value' => '10'],
            ],
        ])->assertOk();

        $this->actingAs($admin)->getJson('/api/v1/platform/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'healthy')
            ->assertJsonPath('data.timezone', 'Asia/Kolkata');

        $this->actingAs($admin)->getJson('/api/v1/platform/audit-logs')
            ->assertOk();
    }
}
