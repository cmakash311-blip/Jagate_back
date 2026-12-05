<?php

namespace Tests\Feature\QA;

use App\Modules\Billing\Models\MaintenanceChargeHead;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\PaymentTransaction;
use App\Modules\Gatekeeper\Models\Gate;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class EndToEndPlatformLaunchQaTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_health_readiness_unauthenticated_guards_full_journey_and_idempotent_burst(): void
    {
        // 1. Health / readiness endpoint verifies DB, storage, IST timezone & hardened headers
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'healthy')
            ->assertJsonPath('data.database', 'ok')
            ->assertJsonPath('data.storage', 'ok')
            ->assertJsonPath('data.timezone', 'Asia/Kolkata')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');

        // 2. Protected routes must fail closed (401) when unauthenticated
        foreach ([
            '/api/v1/platform/dashboard',
            '/api/v1/society/dashboard',
            '/api/v1/society/billing/invoices',
            '/api/v1/society/accounting/reports',
            '/api/v1/society/integrations/overview',
        ] as $protectedUri) {
            $this->getJson($protectedUri)->assertStatus(401);
        }

        // 3. Full cross-module society journey + idempotency burst check
        $soc = $this->createOperationalSocietyWithAdmin('QA12', 'admin@qa12.in');
        $socOther = $this->createOperationalSocietyWithAdmin('QA99', 'admin@qa99.in');
        $headers = ['X-Society-ID' => (string) $soc['society']->id];
        $adminToken = $soc['admin']->createToken('qa-admin')->plainTextToken;

        $building = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Launch Tower',
            'code' => 'L',
            'type' => 'tower',
            'total_floors' => 5,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $building->id,
            'flat_number' => 'L-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $gate = Gate::create([
            'society_id' => $soc['society']->id,
            'name' => 'Main Gate',
            'code' => 'MG-L',
            'gate_type' => 'main',
            'is_active' => true,
        ]);

        // Gatekeeper check-in
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/visitors/check-in', [
                'flat_id' => $flat->id,
                'gate_id' => $gate->id,
                'name' => 'QA Visitor',
                'phone' => '+919820011999',
                'visitor_type' => 'guest',
            ])
            ->assertCreated();

        // Billing + 10x HMAC webhook idempotency burst
        config()->set('services.payment_webhooks.secret', 'qa-launch-webhook-secret');
        MaintenanceChargeHead::create([
            'society_id' => $soc['society']->id,
            'code' => 'MAINT',
            'name' => 'Monthly Maintenance',
            'calculation_mode' => 'fixed',
            'amount_paise' => 250000,
            'gst_applicable' => false,
            'gst_rate_bps' => 0,
            'is_active' => true,
        ]);

        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/billing/invoices/generate', [
                'billing_month' => '2026-12',
                'due_date' => '2026-12-15',
            ])
            ->assertCreated();

        $invoice = MaintenanceInvoice::withoutGlobalScope('society')
            ->where('society_id', $soc['society']->id)
            ->firstOrFail();

        $orderId = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson("/api/v1/society/billing/invoices/{$invoice->id}/gateway-order", ['gateway' => 'razorpay'])
            ->assertCreated()
            ->json('data.transaction.gateway_order_id');

        $webhookBody = json_encode([
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => 'pay_qa_burst_01',
            'status' => 'captured',
            'payment_method' => 'upi',
        ], JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $webhookBody, 'qa-launch-webhook-secret');

        for ($i = 0; $i < 10; $i++) {
            $res = $this->call(
                'POST',
                '/api/v1/webhooks/payments/razorpay',
                [],
                [],
                [],
                [
                    'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                ],
                (string) $webhookBody
            );
            $res->assertOk();
            if ($i > 0) {
                $res->assertJsonPath('data.idempotent_replay', true);
            }
        }

        // Invoice settled exactly once without over-crediting
        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(0, $invoice->balance_paise);
        $this->assertSame(1, PaymentTransaction::withoutGlobalScope('society')->where('gateway_payment_id', 'pay_qa_burst_01')->count());

        // Reconciliation reports zero discrepancies
        $this->withToken($adminToken)->withHeaders($headers)
            ->getJson('/api/v1/society/integrations/reconcile-payments')
            ->assertOk()
            ->assertJsonPath('data.discrepancy_count', 0)
            ->assertJsonPath('data.matched_count', 1);

        // Helpdesk + Facility + Balanced Accounting + Community + Notification Dispatch
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/complaints', [
                'flat_id' => $flat->id,
                'category' => 'plumbing',
                'priority' => 'medium',
                'scope' => 'flat',
                'title' => 'Tap pressure check',
                'description' => 'Low pressure in utility sink',
            ])
            ->assertCreated();

        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/facilities', [
                'name' => 'Launch Terrace',
                'facility_type' => 'clubhouse',
                'capacity' => 50,
            ])
            ->assertCreated();

        $this->withToken($adminToken)->withHeaders($headers)
            ->getJson('/api/v1/society/accounting/reports')
            ->assertOk()
            ->assertJsonPath('data.trial_balance.is_balanced', true);

        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/community/events', [
                'title' => 'Society Launch Gathering',
                'category' => 'cultural',
                'starts_at' => now()->addDays(7)->toIso8601String(),
            ])
            ->assertCreated();

        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/integrations/dispatch', [
                'channel' => 'sms',
                'recipient' => '+919820011223',
                'title' => 'Launch Ready',
                'body' => 'Welcome to JAGate.',
            ])
            ->assertCreated();

        // Cross-tenant final verification: QA99 cannot access QA12 invoice
        $this->app['auth']->forgetGuards();
        $otherToken = $socOther['admin']->createToken('qa-other')->plainTextToken;
        $this->withToken($otherToken)
            ->withHeaders(['X-Society-ID' => (string) $socOther['society']->id])
            ->getJson("/api/v1/society/billing/invoices/{$invoice->id}")
            ->assertStatus(404);
    }
}
