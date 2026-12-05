<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class MaintenanceBillingAndWebhookTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_charge_heads_monthly_generation_late_fees_and_offline_verification(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('BILL1', 'admin@bill1.in');

        $bldg = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Emerald Tower',
            'code' => 'E',
            'type' => 'tower',
            'total_floors' => 3,
            'is_active' => true,
        ]);
        $flat1 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'E-101',
            'flat_type' => '2BHK',
            'carpet_area_sqft' => 1000,
            'built_up_area_sqft' => 1000,
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $flat2 = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'E-102',
            'flat_type' => '2BHK',
            'carpet_area_sqft' => 500,
            'built_up_area_sqft' => 500,
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        $treasurer = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Society Treasurer',
                'email' => 'treasurer@bill1.in',
                'phone' => '9876560001',
                'role_slug' => 'treasurer',
            ])->assertCreated()->json('data.user_id')
        );

        $resident1 = User::findOrFail(
            $this->actingAs($soc['admin'])->postJson('/api/v1/society/users', [
                'name' => 'Flat 101 Owner',
                'email' => 'res1@bill1.in',
                'phone' => '9876560002',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user_id')
        );
        Resident::create([
            'society_id' => $soc['society']->id,
            'user_id' => $resident1->id,
            'flat_id' => $flat1->id,
            'resident_type' => 'owner',
            'name' => 'Flat 101 Owner',
            'mobile' => '+919876560002',
            'verification_status' => 'verified',
            'account_status' => 'active',
            'is_primary_contact' => true,
        ]);

        // Charge Head 1: Fixed Rs 1000 + 18% GST (= Rs 1180 = 118000 paise)
        $this->actingAs($treasurer)->postJson('/api/v1/society/billing/charge-heads', [
            'name' => 'General Maintenance',
            'code' => 'MAINT',
            'calculation_mode' => 'fixed',
            'amount_rupees' => 1000,
            'gst_applicable' => true,
            'gst_rate_bps' => 1800,
        ])->assertCreated();

        // Charge Head 2: Per sq.ft Rs 2 (Flat1=1000 -> Rs 2000; Flat2=500 -> Rs 1000)
        $this->actingAs($treasurer)->postJson('/api/v1/society/billing/charge-heads', [
            'name' => 'Sinking Fund',
            'code' => 'SINK',
            'calculation_mode' => 'per_sqft',
            'amount_rupees' => 2,
            'gst_applicable' => false,
        ])->assertCreated();

        // Generate invoices for 2026-10 (past due date so late fees apply cleanly)
        $this->actingAs($treasurer)->postJson('/api/v1/society/billing/invoices/generate', [
            'billing_month' => '2026-10',
            'due_date' => now()->subDays(40)->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.skipped_existing', 0);

        // Flat1 total = (1000 + 180 GST + 2000) = Rs 3180 = 318000 paise
        $inv1 = MaintenanceInvoice::withoutGlobalScope('society')
            ->where('society_id', $soc['society']->id)
            ->where('flat_id', $flat1->id)
            ->firstOrFail();
        $inv2 = MaintenanceInvoice::withoutGlobalScope('society')
            ->where('society_id', $soc['society']->id)
            ->where('flat_id', $flat2->id)
            ->firstOrFail();

        $this->assertSame(318000, $inv1->total_paise);
        $this->assertSame(218000, $inv2->total_paise);

        // Re-running generate skips existing duplicates cleanly
        $this->actingAs($treasurer)->postJson('/api/v1/society/billing/invoices/generate', [
            'billing_month' => '2026-10',
            'due_date' => now()->subDays(40)->toDateString(),
        ])->assertCreated()->assertJsonPath('data.skipped_existing', 2);

        // Apply Rs 100 late fee
        $this->actingAs($treasurer)->postJson('/api/v1/society/billing/invoices/apply-late-fees', [
            'late_fee_rupees' => 100,
            'grace_days' => 5,
        ])->assertOk()->assertJsonPath('data.updated_count', 2);

        $inv1->refresh();
        $this->assertSame(328000, $inv1->total_paise);
        $this->assertSame('overdue', $inv1->status);

        // Resident sees ONLY flat1 invoice + cannot view/download flat2 invoice
        $this->actingAs($resident1)->getJson('/api/v1/society/resident/dues')
            ->assertOk()
            ->assertJsonPath('data.total_outstanding_paise', 328000)
            ->assertJsonCount(1, 'data.pending_invoices');

        $this->actingAs($resident1)->getJson("/api/v1/society/billing/invoices/{$inv2->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', 'FLAT_ACCESS_DENIED');

        $this->actingAs($resident1)->get("/api/v1/society/billing/invoices/{$inv1->id}/download")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Overpayment rejected
        $this->actingAs($treasurer)->postJson("/api/v1/society/billing/invoices/{$inv1->id}/payments", [
            'amount_rupees' => 9999,
            'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonPath('code', 'PAYMENT_EXCEEDS_BALANCE');

        // Resident submits offline cheque payment -> stays pending until treasurer verifies
        $resPay = $this->actingAs($resident1)->postJson("/api/v1/society/billing/invoices/{$inv1->id}/payments", [
            'amount_rupees' => 1280,
            'payment_method' => 'cheque',
            'reference_number' => 'CHQ-887766',
            'mark_pending_verification' => true,
        ])->assertCreated()
            ->assertJsonPath('data.payment.verification_status', 'pending')
            ->assertJsonPath('data.invoice.paid_paise', 0);

        $paymentId = $resPay->json('data.payment.id');

        // Verify cheque -> credits invoice partially (paid 128000, balance 200000)
        $this->actingAs($treasurer)->postJson("/api/v1/society/billing/billing_noop");
        $this->actingAs($treasurer)->postJson("/api/v1/society/billing/payments/{$paymentId}/verify", [
            'decision' => 'verified',
        ])->assertOk()
            ->assertJsonPath('data.payment.verification_status', 'verified')
            ->assertJsonPath('data.invoice.paid_paise', 128000)
            ->assertJsonPath('data.invoice.status', 'partially_paid');

        // Ageing report places 40-day overdue balances inside days_31_60
        $this->actingAs($treasurer)->getJson('/api/v1/society/billing/reports/ageing')
            ->assertOk()
            ->assertJsonPath('data.ageing_paise.days_31_60', 200000 + 228000);
    }

    public function test_hmac_webhook_capture_rejects_invalid_signature_and_is_idempotent_with_tenant_isolation(): void
    {
        Config::set('services.payment_webhooks.secret', 'test_webhook_secret_key_2026');

        $socA = $this->createOperationalSocietyWithAdmin('WHK_A', 'admin@whka.in');
        $socB = $this->createOperationalSocietyWithAdmin('WHK_B', 'admin@whkb.in');

        $bldg = Building::create([
            'society_id' => $socA['society']->id,
            'name' => 'W Tower',
            'code' => 'W',
            'type' => 'tower',
            'total_floors' => 1,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $socA['society']->id,
            'building_id' => $bldg->id,
            'flat_number' => 'W-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);

        $this->actingAs($socA['admin'])->postJson('/api/v1/society/billing/charge-heads', [
            'name' => 'Monthly Charge',
            'code' => 'MC',
            'calculation_mode' => 'fixed',
            'amount_rupees' => 2500,
        ])->assertCreated();

        $this->actingAs($socA['admin'])->postJson('/api/v1/society/billing/invoices/generate', [
            'billing_month' => '2026-12',
            'due_date' => '2026-12-20',
        ])->assertCreated();

        $inv = MaintenanceInvoice::withoutGlobalScope('society')
            ->where('society_id', $socA['society']->id)
            ->firstOrFail();

        $orderRes = $this->actingAs($socA['admin'])
            ->postJson("/api/v1/society/billing/invoices/{$inv->id}/gateway-order", ['gateway' => 'razorpay'])
            ->assertCreated();
        $orderId = $orderRes->json('data.transaction.gateway_order_id');

        $webhookPayload = [
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => 'pay_rzp_998877',
            'status' => 'captured',
            'payment_method' => 'upi',
        ];
        $rawJson = json_encode($webhookPayload, JSON_THROW_ON_ERROR);
        $validSig = hash_hmac('sha256', $rawJson, 'test_webhook_secret_key_2026');

        // Tampered signature rejected
        $this->app['auth']->forgetGuards();
        $this->call(
            'POST',
            '/api/v1/webhooks/payments/razorpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => 'tampered'],
            $rawJson
        )->assertStatus(401)->assertJsonPath('code', 'INVALID_SIGNATURE');

        // Valid signature settles invoice cleanly
        $this->call(
            'POST',
            '/api/v1/webhooks/payments/razorpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $validSig],
            $rawJson
        )->assertOk()->assertJsonPath('data.transaction_id', $orderRes->json('data.transaction.id'));

        $inv->refresh();
        $this->assertSame('paid', $inv->status);
        $this->assertSame(0, $inv->balance_paise);

        // Idempotent replay succeeds without double-crediting
        $this->call(
            'POST',
            '/api/v1/webhooks/payments/razorpay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => $validSig],
            $rawJson
        )->assertOk()->assertJsonPath('data.idempotent_replay', true);

        // Society B admin cannot access Society A's invoice
        $this->actingAs($socB['admin'])->getJson("/api/v1/society/billing/invoices/{$inv->id}")
            ->assertStatus(404);
    }
}
