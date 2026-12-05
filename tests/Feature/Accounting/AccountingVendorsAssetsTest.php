<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Society\CreatesSocietyFixtures;
use Tests\TestCase;

class AccountingVendorsAssetsTest extends TestCase
{
    use CreatesSocietyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPlatform();
    }

    public function test_double_entry_gl_vendor_tds_expenses_po_inventory_assets_and_isolation(): void
    {
        $soc = $this->createOperationalSocietyWithAdmin('ACC1', 'admin@acc1.in');
        $headers = ['X-Society-ID' => (string) $soc['society']->id];
        $adminToken = $soc['admin']->createToken('acc-admin')->plainTextToken;

        // 1. Default Chart of Accounts
        $accounts = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->getJson('/api/v1/society/accounting/accounts')
            ->assertOk()
            ->json('data.accounts');

        $byCode = collect($accounts)->keyBy('code');
        $bankId = $byCode['1010']['id'];
        $incomeId = $byCode['4000']['id'];
        $expenseAccId = $byCode['5000']['id'];

        // 2. Unbalanced Journal Entry must fail with 422 UNBALANCED_JOURNAL_ENTRY
        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/accounting/journals', [
                'voucher_type' => 'receipt',
                'entry_date' => now()->toDateString(),
                'narration' => 'Broken entry',
                'lines' => [
                    ['account_id' => $bankId, 'debit' => 10000, 'credit' => 0],
                    ['account_id' => $incomeId, 'debit' => 0, 'credit' => 9500],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'UNBALANCED_JOURNAL_ENTRY');

        // 3. Balanced Income Receipt Voucher: Dr Bank ₹10,000.00 / Cr Maintenance Income ₹10,000.00
        $receiptJournalId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/accounting/journals', [
                'voucher_type' => 'receipt',
                'entry_date' => now()->toDateString(),
                'narration' => 'Monthly maintenance collection',
                'lines' => [
                    ['account_id' => $bankId, 'debit' => 10000.00, 'credit' => 0],
                    ['account_id' => $incomeId, 'debit' => 0, 'credit' => 10000.00],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_debit_paise', 1000000)
            ->assertJsonPath('data.total_credit_paise', 1000000)
            ->json('data.id');

        // 4. Register Indian Vendor with PAN, GSTIN, and 2% TDS (200 bps)
        $vendorId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/accounting/vendors', [
                'vendor_code' => 'VND-LIFT1',
                'name' => 'Apex Elevators India Pvt Ltd',
                'phone' => '9820123456',
                'category' => 'elevator_amc',
                'pan_number' => 'ABCDE1234F',
                'gstin' => '27ABCDE1234F1Z5',
                'tds_rate_bps' => 200,
                'bank_account_last4' => '4321',
            ])
            ->assertCreated()
            ->assertJsonPath('data.pan_number', 'ABCDE1234F')
            ->assertJsonPath('data.tds_rate_bps', 200)
            ->json('data.id');

        // 5. Log Expense Bill (₹5,000 base + 18% GST ₹900 - 2% TDS ₹100 = ₹5,800.00 net payable) & Settle to GL
        $expenseId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/accounting/expenses', [
                'vendor_id' => $vendorId,
                'expense_account_id' => $expenseAccId,
                'expense_date' => now()->toDateString(),
                'bill_number' => 'INV-2026-88',
                'description' => 'Tower A Lift quarterly servicing',
                'base_amount' => 5000.00,
                'gst_rate_bps' => 1800,
                'apply_vendor_tds' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.base_amount_paise', 500000)
            ->assertJsonPath('data.gst_paise', 90000)
            ->assertJsonPath('data.tds_paise', 10000)
            ->assertJsonPath('data.net_payable_paise', 580000)
            ->json('data.id');

        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson("/api/v1/society/accounting/expenses/{$expenseId}/pay", [
                'payment_account_id' => $bankId,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.journal_entry.total_debit_paise', 590000)
            ->assertJsonPath('data.journal_entry.total_credit_paise', 590000);

        // 6. Verify Trial Balance, P&L (Income ₹10,000 - Expense ₹5,900 = Surplus ₹4,100), Balance Sheet (Assets ₹4,200 = Liab ₹100 + Surplus ₹4,100)
        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->getJson('/api/v1/society/accounting/reports')
            ->assertOk()
            ->assertJsonPath('data.trial_balance.is_balanced', true)
            ->assertJsonPath('data.profit_and_loss.total_income_paise', 1000000)
            ->assertJsonPath('data.profit_and_loss.total_expense_paise', 590000)
            ->assertJsonPath('data.profit_and_loss.surplus_paise', 410000)
            ->assertJsonPath('data.balance_sheet.total_assets_paise', 420000)
            ->assertJsonPath('data.balance_sheet.total_liabilities_paise', 10000)
            ->assertJsonPath('data.balance_sheet.total_equity_plus_surplus_paise', 410000);

        // Journal Reversal
        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson("/api/v1/society/accounting/journals/{$receiptJournalId}/reverse")
            ->assertOk()
            ->assertJsonPath('data.original.status', 'reversed');

        // 7. Purchase Order + GRN Receipt
        $poId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/accounting/purchase-orders', [
                'vendor_id' => $vendorId,
                'order_date' => now()->toDateString(),
                'subtotal' => 2000.00,
                'gst_rate_bps' => 1800,
                'notes' => 'LED tube replacement lot',
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_paise', 236000)
            ->json('data.id');

        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson("/api/v1/society/accounting/purchase-orders/{$poId}/receive-grn")
            ->assertOk()
            ->assertJsonPath('data.status', 'received');

        // 8. Inventory Item Stock-In / Stock-Out / Negative Guard
        $itemId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/inventory/items', [
                'sku' => 'LED-20W',
                'name' => '20W LED Batten',
                'category' => 'electrical',
                'unit' => 'pcs',
                'current_qty' => 2,
                'reorder_level' => 5,
                'unit_cost' => 220.00,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson("/api/v1/society/inventory/items/{$itemId}/transactions", [
                'txn_type' => 'in',
                'qty' => 10,
                'reference_note' => 'GRN stock inward',
            ])
            ->assertCreated()
            ->assertJsonPath('data.item.current_qty', 12);

        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson("/api/v1/society/inventory/items/{$itemId}/transactions", [
                'txn_type' => 'out',
                'qty' => 25,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // 9. Asset + AMC Registration & Update
        $assetId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/assets', [
                'vendor_id' => $vendorId,
                'asset_code' => 'AST-LIFT-A1',
                'name' => 'Tower A Passenger Lift #1',
                'category' => 'lift',
                'purchase_cost' => 1450000.00,
                'amc_amount' => 48000.00,
                'amc_valid_until' => '2027-03-31',
            ])
            ->assertCreated()
            ->assertJsonPath('data.purchase_cost_paise', 145000000)
            ->json('data.id');

        $this->withToken($adminToken)
            ->withHeaders($headers)
            ->patchJson("/api/v1/society/assets/{$assetId}", ['status' => 'under_maintenance'])
            ->assertOk()
            ->assertJsonPath('data.status', 'under_maintenance');

        // 10. RBAC & Cross-Tenant Isolation
        $resId = $this->withToken($adminToken)
            ->withHeaders($headers)
            ->postJson('/api/v1/society/users', [
                'name' => 'Flat Owner',
                'email' => 'owner@acc1.in',
                'phone' => '+919820123459',
                'password' => 'SecretPass@123',
                'role_slug' => 'resident',
            ])
            ->assertCreated()
            ->json('data.user.id');

        $this->app['auth']->forgetGuards();
        $resToken = User::findOrFail($resId)->createToken('res')->plainTextToken;
        $this->withToken($resToken)->withHeaders($headers)
            ->getJson('/api/v1/society/accounting/reports')
            ->assertStatus(403);

        $socB = $this->createOperationalSocietyWithAdmin('ACC2', 'admin@acc2.in');
        $this->app['auth']->forgetGuards();
        $tokenB = $socB['admin']->createToken('acc-b')->plainTextToken;

        $this->withToken($tokenB)
            ->withHeaders(['X-Society-ID' => (string) $socB['society']->id])
            ->patchJson("/api/v1/society/assets/{$assetId}", ['status' => 'retired'])
            ->assertStatus(404);
    }
}
