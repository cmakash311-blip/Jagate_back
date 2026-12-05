<?php

namespace Tests\Feature\Platform;

use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionAndLimitsTest extends TestCase
{
    use CreatesPlatformUsers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_subscription_lifecycle_and_gst_invoice_and_limits(): void
    {
        $admin = $this->createSuperAdmin();
        $standard = SubscriptionPlan::query()->where('slug', 'standard')->firstOrFail();
        $premium = SubscriptionPlan::query()->where('slug', 'premium')->firstOrFail();

        $society = Society::create([
            'name' => 'Lotus Enclave',
            'code' => 'LOTUS01',
            'address_line_1' => 'SG Highway',
            'city' => 'Ahmedabad',
            'state' => 'Gujarat',
            'pin_code' => '380015',
            'contact_phone' => '+919825012345',
            'contact_email' => 'admin@lotus.in',
            'status' => 'trial',
            'is_active' => true,
        ]);

        // Activate monthly paid subscription
        $activateRes = $this->actingAs($admin)->postJson('/api/v1/platform/subscriptions/activate', [
            'society_id' => $society->id,
            'plan_id' => $standard->id,
            'billing_cycle' => 'monthly',
            'mark_paid' => true,
            'payment_method' => 'upi',
        ])->assertCreated();

        $subId = $activateRes->json('data.id');
        $this->assertDatabaseHas('subscription_invoices', [
            'subscription_id' => $subId,
            'subtotal_paise' => 249900,
            'tax_paise' => 44982,
            'total_paise' => 294882,
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('subscription_payments', [
            'subscription_id' => $subId,
            'amount_paise' => 294882,
            'status' => 'paid',
        ]);

        // Limit checks: Standard allows 150 flats & gatekeeper module, not accounting
        $limitService = app(SubscriptionLimitService::class);
        $this->assertTrue($limitService->isSocietyOperational($society->fresh()));
        $this->assertTrue($limitService->canAddFlats($society, 149, 1));
        $this->assertFalse($limitService->canAddFlats($society, 150, 1));
        $this->assertTrue($limitService->isModuleEnabled($society, 'gatekeeper'));
        $this->assertFalse($limitService->isModuleEnabled($society, 'accounting'));

        // Upgrade to Premium unlocks accounting & increases flat limit to 500
        $this->actingAs($admin)->postJson("/api/v1/platform/subscriptions/{$subId}/upgrade", [
            'plan_id' => $premium->id,
        ])->assertOk();

        $this->assertTrue($limitService->canAddFlats($society, 200, 1));
        $this->assertTrue($limitService->isModuleEnabled($society, 'accounting'));

        // Suspend blocks operational status
        $this->actingAs($admin)->postJson("/api/v1/platform/subscriptions/{$subId}/suspend", [
            'reason' => 'Non-payment',
        ])->assertOk();
        $this->assertFalse($limitService->isSocietyOperational($society->fresh()));

        // Renew reactivates
        $this->actingAs($admin)->postJson("/api/v1/platform/subscriptions/{$subId}/renew", [
            'mark_paid' => true,
        ])->assertOk();
        $this->assertTrue($limitService->isSocietyOperational($society->fresh()));
    }

    public function test_lifecycle_sync_moves_expired_to_grace_and_sends_expiry_reminders(): void
    {
        $standard = SubscriptionPlan::query()->where('slug', 'standard')->firstOrFail();

        $expiringSoc = Society::create([
            'name' => 'Expiring Heights',
            'code' => 'EXP01',
            'address_line_1' => 'Road 1',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'pin_code' => '411001',
            'contact_phone' => '+919822000001',
            'contact_email' => 'exp@soc.in',
            'status' => 'active',
            'is_active' => true,
        ]);

        $graceSoc = Society::create([
            'name' => 'Grace Towers',
            'code' => 'GRC01',
            'address_line_1' => 'Road 2',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'pin_code' => '411002',
            'contact_phone' => '+919822000002',
            'contact_email' => 'grc@soc.in',
            'status' => 'active',
            'is_active' => true,
        ]);

        $expiringSub = Subscription::create([
            'society_id' => $expiringSoc->id,
            'plan_id' => $standard->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'payment_status' => 'paid',
            'amount_paise' => $standard->monthly_price_paise,
            'starts_at' => now()->subDays(27),
            'ends_at' => now()->addDays(3),
            'grace_period_days' => 7,
            'grace_ends_at' => now()->addDays(10),
        ]);

        $pastDueSub = Subscription::create([
            'society_id' => $graceSoc->id,
            'plan_id' => $standard->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'payment_status' => 'paid',
            'amount_paise' => $standard->monthly_price_paise,
            'starts_at' => now()->subDays(32),
            'ends_at' => now()->subDays(2),
            'grace_period_days' => 7,
            'grace_ends_at' => now()->addDays(5),
        ]);

        $result = app(SubscriptionService::class)->syncLifecycleAndSendReminders();

        $this->assertSame(1, $result['moved_to_grace']);
        $this->assertSame(1, $result['reminders_sent']);
        $this->assertSame('grace', $pastDueSub->fresh()->status);
        $this->assertNotNull($expiringSub->fresh()->expiry_reminder_sent_at);
        $this->assertDatabaseHas('platform_notifications', [
            'society_id' => $expiringSoc->id,
            'type' => 'expiry_reminder',
        ]);
    }
}
