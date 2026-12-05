<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Models\MaintenanceChargeHead;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\MaintenancePayment;
use App\Modules\Billing\Models\PaymentTransaction;
use App\Modules\Billing\Services\MaintenanceBillingService;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BillingController extends Controller
{
    public function __construct(
        private readonly MaintenanceBillingService $billingService,
    ) {}

    public function chargeHeads(): JsonResponse
    {
        $heads = MaintenanceChargeHead::query()->orderBy('id')->get();

        return ApiResponse::success(['charge_heads' => $heads]);
    }

    public function storeChargeHead(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'required',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('maintenance_charge_heads', 'code')->where('society_id', $society->id),
            ],
            'calculation_mode' => ['required', Rule::in(['fixed', 'per_sqft'])],
            'amount_rupees' => ['required', 'numeric', 'min:0'],
            'gst_applicable' => ['boolean'],
            'gst_rate_bps' => ['nullable', 'integer', 'min:0', 'max:5000'],
        ]);

        $head = MaintenanceChargeHead::create([
            'society_id' => $society->id,
            'name' => $validated['name'],
            'code' => strtoupper($validated['code']),
            'calculation_mode' => $validated['calculation_mode'],
            'amount_paise' => Money::toPaise((string) $validated['amount_rupees']),
            'gst_applicable' => (bool) ($validated['gst_applicable'] ?? false),
            'gst_rate_bps' => (int) ($validated['gst_rate_bps'] ?? 0),
            'is_active' => true,
        ]);

        return ApiResponse::created($head, 'Charge head created.');
    }

    public function invoices(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));

        $query = MaintenanceInvoice::query()
            ->with(['flat:id,flat_number,building_id', 'flat.building:id,name,code'])
            ->orderByDesc('id');

        if (! $this->isFinanceOperator($user, $society)) {
            $flatIds = $this->resolveUserFlatIds($user);
            $query->whereIn('flat_id', $flatIds ?: [-1]);
        } elseif ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }

        if ($request->filled('billing_month')) {
            $query->where('billing_month', (string) $request->input('billing_month'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function showInvoice(Request $request, MaintenanceInvoice $invoice): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $this->canAccessInvoice($user, $society, $invoice)) {
            return ApiResponse::error('You can only access invoices for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        return ApiResponse::success([
            'invoice' => $invoice->load(['flat.building:id,name,code', 'payments']),
        ]);
    }

    public function downloadInvoice(Request $request, MaintenanceInvoice $invoice): Response|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $this->canAccessInvoice($user, $society, $invoice)) {
            return ApiResponse::error('You can only download invoices for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $invoice->load('flat.building');
        $esc = fn (?string $v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $rowsHtml = '';
        foreach ($invoice->line_items ?? [] as $item) {
            $rowsHtml .= '<tr><td>'.$esc($item['name'] ?? '').'</td><td align="right">'
                .$esc(Money::formatInr((int) ($item['amount_paise'] ?? 0))).'</td><td align="right">'
                .$esc(Money::formatInr((int) ($item['tax_paise'] ?? 0))).'</td></tr>';
        }

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>'
            .$esc($invoice->invoice_number).'</title></head><body>'
            .'<h1>'.$esc($society->name).' — Maintenance Invoice</h1>'
            .'<p>Invoice: <strong>'.$esc($invoice->invoice_number).'</strong> | Flat: '
            .$esc($invoice->flat?->flat_number).' | Billing Month: '.$esc($invoice->billing_month).'</p>'
            .'<table border="1" cellpadding="6" cellspacing="0"><thead><tr><th>Charge</th><th>Amount</th><th>GST</th></tr></thead><tbody>'
            .$rowsHtml.'</tbody></table>'
            .'<p>Total: <strong>'.$esc(Money::formatInr($invoice->total_paise)).'</strong> | Paid: '
            .$esc(Money::formatInr($invoice->paid_paise)).' | Balance Due: '
            .'<strong>'.$esc(Money::formatInr($invoice->balance_paise)).'</strong></p>'
            .'</body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$invoice->invoice_number.'.html"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'billing_month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'due_date' => ['required', 'date'],
            'building_id' => ['nullable', 'integer', Rule::exists('buildings', 'id')->where('society_id', $society->id)],
        ]);

        try {
            $result = $this->billingService->generateMonthlyInvoices(
                $society,
                $validated['billing_month'],
                $validated['due_date'],
                $request->user(),
                isset($validated['building_id']) ? (int) $validated['building_id'] : null
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, 'NO_ACTIVE_CHARGE_HEADS');
        }

        return ApiResponse::created($result, 'Monthly maintenance invoices generated.');
    }

    public function applyLateFees(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'late_fee_rupees' => ['required', 'numeric', 'min:0'],
            'grace_days' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        $count = $this->billingService->applyLateFees(
            $society,
            Money::toPaise((string) $validated['late_fee_rupees']),
            (int) ($validated['grace_days'] ?? 0),
            $request->user()
        );

        return ApiResponse::success(['updated_count' => $count], 'Late fees applied to overdue invoices.');
    }

    public function createGatewayOrder(Request $request, MaintenanceInvoice $invoice): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $this->canAccessInvoice($user, $society, $invoice)) {
            return ApiResponse::error('You can only pay invoices for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        if ($invoice->balance_paise <= 0 || in_array($invoice->status, ['paid', 'cancelled'], true)) {
            return ApiResponse::error('Invoice has no remaining balance.', 422, 'INVOICE_NOT_PAYABLE');
        }

        $validated = $request->validate([
            'gateway' => ['nullable', Rule::in(['razorpay', 'cashfree', 'sandbox'])],
            'amount_rupees' => ['nullable', 'numeric', 'min:1'],
        ]);

        $amountPaise = isset($validated['amount_rupees'])
            ? Money::toPaise((string) $validated['amount_rupees'])
            : $invoice->balance_paise;

        if ($amountPaise > $invoice->balance_paise) {
            return ApiResponse::error('Payment amount exceeds remaining invoice balance.', 422, 'PAYMENT_EXCEEDS_BALANCE');
        }

        $tx = PaymentTransaction::create([
            'society_id' => $society->id,
            'invoice_id' => $invoice->id,
            'gateway' => $validated['gateway'] ?? 'razorpay',
            'gateway_order_id' => 'ord_'.Str::random(16),
            'idempotency_key' => 'order_'.Str::uuid()->toString(),
            'amount_paise' => $amountPaise,
            'status' => 'created',
            'verified_signature' => false,
        ]);

        return ApiResponse::created([
            'transaction' => $tx,
            'amount_formatted' => Money::formatInr($tx->amount_paise),
            'currency' => 'INR',
        ], 'Payment order created.');
    }

    public function recordPayment(Request $request, MaintenanceInvoice $invoice): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $isDeskOperator = $user->hasSocietyPermission($society->id, 'society.payments.record');
        if (! $isDeskOperator && ! $this->canAccessInvoice($user, $society, $invoice)) {
            return ApiResponse::error('You cannot record payments for another flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $validated = $request->validate([
            'amount_rupees' => ['required', 'numeric', 'min:1'],
            'payment_method' => ['required', Rule::in(['upi', 'netbanking', 'card', 'cash', 'cheque', 'neft', 'bank_transfer'])],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'mark_pending_verification' => ['boolean'],
        ]);

        // Residents submitting offline/cheque payments wait for accountant/treasurer verification
        $autoVerify = $isDeskOperator && ! ($validated['mark_pending_verification'] ?? false);

        try {
            $payment = $this->billingService->recordPayment(
                $invoice,
                Money::toPaise((string) $validated['amount_rupees']),
                $validated['payment_method'],
                'offline_desk',
                $validated['reference_number'] ?? null,
                $user,
                $autoVerify,
                $validated['notes'] ?? null
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, $e->getMessage());
        }

        return ApiResponse::created([
            'payment' => $payment,
            'invoice' => $invoice->fresh(),
        ], $autoVerify ? 'Payment recorded and verified.' : 'Payment submitted for verification.');
    }

    public function payments(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));

        $query = MaintenancePayment::query()
            ->with(['invoice:id,invoice_number,billing_month', 'flat:id,flat_number'])
            ->orderByDesc('id');

        if (! $this->isFinanceOperator($user, $society)) {
            $flatIds = $this->resolveUserFlatIds($user);
            $query->whereIn('flat_id', $flatIds ?: [-1]);
        }

        if ($request->filled('verification_status')) {
            $query->where('verification_status', (string) $request->input('verification_status'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function verifyPayment(Request $request, MaintenancePayment $payment): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['verified', 'rejected'])],
        ]);

        try {
            $updated = $this->billingService->verifyOfflinePayment($payment, $validated['decision'], $user);
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error($e->getMessage(), 422, $e->getMessage());
        }

        return ApiResponse::success([
            'payment' => $updated,
            'invoice' => $updated->invoice,
        ], "Payment {$validated['decision']}.");
    }

    public function ageingReport(): JsonResponse
    {
        $unpaidInvoices = MaintenanceInvoice::query()
            ->where('balance_paise', '>', 0)
            ->where('status', '!=', 'cancelled')
            ->get(['due_date', 'balance_paise', 'total_paise', 'paid_paise']);

        $buckets = [
            'current_or_0_30' => 0,
            'days_31_60' => 0,
            'days_61_90' => 0,
            'over_90_days' => 0,
        ];

        $today = now()->startOfDay();
        foreach ($unpaidInvoices as $inv) {
            $daysPast = max(0, $inv->due_date->diffInDays($today, false));
            if ($daysPast <= 30) {
                $buckets['current_or_0_30'] += $inv->balance_paise;
            } elseif ($daysPast <= 60) {
                $buckets['days_31_60'] += $inv->balance_paise;
            } elseif ($daysPast <= 90) {
                $buckets['days_61_90'] += $inv->balance_paise;
            } else {
                $buckets['over_90_days'] += $inv->balance_paise;
            }
        }

        $totalBilledPaise = (int) MaintenanceInvoice::query()->where('status', '!=', 'cancelled')->sum('total_paise');
        $totalCollectedPaise = (int) MaintenancePayment::query()->where('verification_status', 'verified')->sum('amount_paise');
        $totalOutstandingPaise = (int) $unpaidInvoices->sum('balance_paise');

        return ApiResponse::success([
            'currency' => 'INR',
            'total_billed_paise' => $totalBilledPaise,
            'total_billed_formatted' => Money::formatInr($totalBilledPaise),
            'total_collected_paise' => $totalCollectedPaise,
            'total_collected_formatted' => Money::formatInr($totalCollectedPaise),
            'total_outstanding_paise' => $totalOutstandingPaise,
            'total_outstanding_formatted' => Money::formatInr($totalOutstandingPaise),
            'ageing_paise' => $buckets,
            'ageing_formatted' => array_map(fn (int $p) => Money::formatInr($p), $buckets),
        ]);
    }

    private function isFinanceOperator(User $user, Society $society): bool
    {
        return $user->hasSocietyPermission($society->id, 'society.billing.manage')
            || $user->hasSocietyPermission($society->id, 'society.payments.record')
            || $user->hasSocietyPermission($society->id, 'society.accounting.view');
    }

    private function canAccessInvoice(User $user, Society $society, MaintenanceInvoice $invoice): bool
    {
        if ($this->isFinanceOperator($user, $society)) {
            return true;
        }

        return in_array((int) $invoice->flat_id, $this->resolveUserFlatIds($user), true);
    }

    /**
     * @return array<int, int>
     */
    private function resolveUserFlatIds(User $user): array
    {
        $residentFlats = Resident::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id);
                if ($user->phone) {
                    $q->orWhere('mobile', $user->phone);
                }
            })
            ->where('account_status', 'active')
            ->pluck('flat_id')
            ->all();

        $familyFlats = FamilyMember::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id);
                if ($user->phone) {
                    $q->orWhere('mobile', $user->phone);
                }
            })
            ->where('is_active', true)
            ->pluck('flat_id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($residentFlats, $familyFlats))));
    }
}
