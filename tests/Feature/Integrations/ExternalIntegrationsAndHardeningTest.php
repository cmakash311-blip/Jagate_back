<?php

namespace Tests\Feature\Integrations;

use App\Core\Support\IndianFormats;
use App\Models\User;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\PaymentTransaction;
use App\Modules\Gatekeeper\Models\Gate;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class ExternalIntegrationsAndHardeningTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_encrypted_configs_masked_dispatches_reconciliation_hardware_webhook_and_hardening(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('INT11', 'admin@int11.in');
        $headers = ['X-Society-ID' => (string) $soc['society']->id];
        $adminToken = $soc['admin']->createToken('soc-admin')->plainTextToken;

        // 1. Encrypted integration config must NEVER expose plaintext secrets in response
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/integrations/configs', [
                'channel' => 'whatsapp',
                'provider' => 'meta_cloud',
                'is_enabled' => true,
                'credentials' => ['access_token' => 'EAAB_SUPER_SECRET_KEY'],
                'public_settings' => ['phone_number_id' => '100998877'],
            ])
            ->assertOk()
            ->assertJsonPath('data.channel', 'whatsapp')
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonMissing(['access_token' => 'EAAB_SUPER_SECRET_KEY'])
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
            ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');

        // 2. Notification dispatches mask phone/email PII in audit & dispatch tables
        $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/integrations/dispatch', [
                'channel' => 'whatsapp',
                'recipient' => '+919820012345',
                'title' => 'Visitor Alert',
                'body' => 'Guest Rajesh arrived at Main Gate.',
                'template_code' => 'VISITOR_ARRIVAL',
            ])
            ->assertCreated()
            ->assertJsonPath('data.recipient_address', IndianFormats::maskPhone('+919820012345'))
            ->assertJsonPath('data.status', 'sent');

        // 3. Payment Gateway Reconciliation detects unmatched captured transaction cleanly
        $building = Building::create([
            'society_id' => $soc['society']->id,
            'name' => 'Orchid',
            'code' => 'O',
            'type' => 'tower',
            'total_floors' => 4,
            'is_active' => true,
        ]);
        $flat = Flat::create([
            'society_id' => $soc['society']->id,
            'building_id' => $building->id,
            'flat_number' => 'O-101',
            'flat_type' => '2BHK',
            'flat_status' => 'active',
            'occupancy_status' => 'owner_occupied',
            'ownership_type' => 'freehold',
        ]);
        $invoice = MaintenanceInvoice::create([
            'society_id' => $soc['society']->id,
            'flat_id' => $flat->id,
            'invoice_number' => 'INV-INT11-0001',
            'billing_month' => '2026-12',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-31',
            'issue_date' => '2026-12-01',
            'due_date' => '2026-12-10',
            'subtotal_paise' => 300000,
            'tax_paise' => 0,
            'late_fee_paise' => 0,
            'total_paise' => 300000,
            'paid_paise' => 0,
            'balance_paise' => 300000,
            'status' => 'unpaid',
        ]);
        PaymentTransaction::create([
            'society_id' => $soc['society']->id,
            'invoice_id' => $invoice->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_int11_99',
            'gateway_payment_id' => 'pay_unsettled_99',
            'idempotency_key' => 'idem_int11_99',
            'amount_paise' => 300000,
            'status' => 'captured',
        ]);

        $this->withToken($adminToken)->withHeaders($headers)
            ->getJson('/api/v1/society/integrations/reconcile-payments')
            ->assertOk()
            ->assertJsonPath('data.captured_count', 1)
            ->assertJsonPath('data.discrepancy_count', 1)
            ->assertJsonPath('data.captured_total_inr', '3000.00');

        // 4. Hardware Adapter Registration & ANPR Plate Webhook Verification
        $gate = Gate::create([
            'society_id' => $soc['society']->id,
            'name' => 'Main Gate',
            'code' => 'MG-1',
            'gate_type' => 'main',
            'is_active' => true,
        ]);
        $vehicle = Vehicle::create([
            'society_id' => $soc['society']->id,
            'flat_id' => $flat->id,
            'vehicle_number' => 'MH02CD9988',
            'vehicle_type' => 'car',
            'is_active' => true,
        ]);

        $hwToken = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/integrations/hardware', [
                'gate_id' => $gate->id,
                'device_code' => 'ANPR-M1',
                'name' => 'Main Gate ANPR Camera',
                'device_type' => 'anpr_camera',
            ])
            ->assertCreated()
            ->json('data.plain_text_token_once');

        // Bad token fails closed (401)
        $this->postJson('/api/v1/webhooks/hardware/ANPR-M1', [
            'event_type' => 'heartbeat',
        ], [
            'X-Society-ID' => (string) $soc['society']->id,
            'X-Device-Token' => 'wrong-token',
        ])->assertStatus(401)->assertJsonPath('code', 'INVALID_DEVICE_TOKEN');

        // Valid ANPR plate scan matches resident vehicle automatically
        $this->postJson('/api/v1/webhooks/hardware/ANPR-M1', [
            'event_type' => 'vehicle_plate',
            'vehicle_number' => 'MH 02 CD 9988',
        ], [
            'X-Society-ID' => (string) $soc['society']->id,
            'X-Device-Token' => $hwToken,
        ])
            ->assertOk()
            ->assertJsonPath('data.matched_vehicle_id', $vehicle->id);

        // 5. RBAC & Cross-Tenant Guard
        $resId = $this->withToken($adminToken)->withHeaders($headers)
            ->postJson('/api/v1/society/users', [
                'name' => 'Resident',
                'email' => 'res@int11.in',
                'phone' => '+919820012399',
                'password' => 'SecretPass@123',
                'role_slug' => 'resident',
            ])->assertCreated()->json('data.user.id');

        $this->app['auth']->forgetGuards();
        $resToken = User::findOrFail($resId)->createToken('res')->plainTextToken;
        $this->withToken($resToken)->withHeaders($headers)
            ->getJson('/api/v1/society/integrations/overview')
            ->assertStatus(403);
    }
}
