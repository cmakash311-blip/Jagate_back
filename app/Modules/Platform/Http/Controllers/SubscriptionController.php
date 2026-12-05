<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionInvoice;
use App\Modules\Platform\Models\SubscriptionPayment;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptionService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $status = $request->input('status');
        $planId = $request->input('plan_id');

        $query = Subscription::query()
            ->with(['society:id,name,code,city,status', 'plan:id,name,slug,monthly_price_paise,yearly_price_paise'])
            ->orderByDesc('created_at');

        if ($status) {
            $query->where('status', $status);
        }

        if ($planId) {
            $query->where('plan_id', $planId);
        }

        $paginator = $query->paginate($perPage);
        $paginator->through(fn (Subscription $s) => $this->transformSubscription($s));

        return ApiResponse::paginated($paginator);
    }

    public function show(Subscription $subscription): JsonResponse
    {
        $subscription->load(['society', 'plan', 'invoices', 'payments']);

        return ApiResponse::success([
            'subscription' => $this->transformSubscription($subscription),
            'invoices' => $subscription->invoices->map(fn ($inv) => $this->transformInvoice($inv)),
            'payments' => $subscription->payments->map(fn ($pay) => $this->transformPayment($pay)),
        ]);
    }

    public function activate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'society_id' => ['required', 'integer', 'exists:societies,id'],
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', Rule::in(['free', 'trial', 'monthly', 'yearly'])],
            'grace_period_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'auto_renew' => ['boolean'],
            'mark_paid' => ['boolean'],
            'payment_method' => ['nullable', Rule::in(['upi', 'bank_transfer', 'card', 'netbanking', 'cheque', 'cash', 'gateway'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $society = Society::query()->findOrFail($validated['society_id']);
        $plan = SubscriptionPlan::query()->findOrFail($validated['plan_id']);

        $subscription = $this->subscriptionService->activate(
            $society,
            $plan,
            $validated['billing_cycle'],
            $request->user(),
            $validated['grace_period_days'] ?? null,
            (bool) ($validated['auto_renew'] ?? false),
            $validated['notes'] ?? null,
            (bool) ($validated['mark_paid'] ?? false),
            $validated['payment_method'] ?? 'bank_transfer'
        );

        return ApiResponse::created($this->transformSubscription($subscription), 'Subscription activated.');
    }

    public function upgrade(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'billing_cycle' => ['nullable', Rule::in(['monthly', 'yearly'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $newPlan = SubscriptionPlan::query()->findOrFail($validated['plan_id']);
        $updated = $this->subscriptionService->changePlan(
            $subscription,
            $newPlan,
            'upgrade',
            $validated['billing_cycle'] ?? null,
            $request->user(),
            $validated['notes'] ?? null
        );

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription upgraded.');
    }

    public function downgrade(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'billing_cycle' => ['nullable', Rule::in(['free', 'monthly', 'yearly'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $newPlan = SubscriptionPlan::query()->findOrFail($validated['plan_id']);
        $updated = $this->subscriptionService->changePlan(
            $subscription,
            $newPlan,
            'downgrade',
            $validated['billing_cycle'] ?? null,
            $request->user(),
            $validated['notes'] ?? null
        );

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription downgraded.');
    }

    public function extend(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->subscriptionService->extend($subscription, $validated['days'], $validated['notes'] ?? null, $request->user());

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription extended.');
    }

    public function suspend(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $updated = $this->subscriptionService->suspend($subscription, $validated['reason'] ?? null, $request->user());

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription suspended.');
    }

    public function cancel(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $updated = $this->subscriptionService->cancel($subscription, $validated['reason'] ?? null, $request->user());

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription cancelled.');
    }

    public function renew(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'billing_cycle' => ['nullable', Rule::in(['free', 'monthly', 'yearly'])],
            'mark_paid' => ['boolean'],
            'payment_method' => ['nullable', Rule::in(['upi', 'bank_transfer', 'card', 'netbanking', 'cheque', 'cash', 'gateway'])],
        ]);

        $updated = $this->subscriptionService->renew(
            $subscription,
            $validated['billing_cycle'] ?? null,
            (bool) ($validated['mark_paid'] ?? true),
            $validated['payment_method'] ?? 'bank_transfer',
            $request->user()
        );

        return ApiResponse::success($this->transformSubscription($updated), 'Subscription renewed.');
    }

    public function invoices(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $query = SubscriptionInvoice::query()
            ->with(['society:id,name,code,city,state,gst_number', 'plan:id,name'])
            ->orderByDesc('created_at');

        if ($request->filled('society_id')) {
            $query->where('society_id', $request->integer('society_id'));
        }

        $paginator = $query->paginate($perPage);
        $paginator->through(fn (SubscriptionInvoice $inv) => $this->transformInvoice($inv));

        return ApiResponse::paginated($paginator);
    }

    public function generateInvoice(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'discount_rupees' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $discountPaise = isset($validated['discount_rupees']) ? Money::toPaise((string) $validated['discount_rupees']) : 0;
        $invoice = $this->subscriptionService->generateInvoice($subscription, $discountPaise, $request->user(), $validated['notes'] ?? null);

        return ApiResponse::created($this->transformInvoice($invoice->load(['society', 'plan'])), 'Invoice generated.');
    }

    public function showInvoice(SubscriptionInvoice $invoice): JsonResponse
    {
        $invoice->load(['society', 'plan', 'subscription']);

        return ApiResponse::success(['invoice' => $this->transformInvoice($invoice)]);
    }

    public function payments(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $query = SubscriptionPayment::query()
            ->with(['society:id,name,code', 'subscription.plan:id,name', 'invoice:id,invoice_number'])
            ->orderByDesc('created_at');

        if ($request->filled('society_id')) {
            $query->where('society_id', $request->integer('society_id'));
        }

        $paginator = $query->paginate($perPage);
        $paginator->through(fn (SubscriptionPayment $p) => $this->transformPayment($p));

        return ApiResponse::paginated($paginator);
    }

    public function recordPayment(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'invoice_id' => ['nullable', 'integer', 'exists:subscription_invoices,id'],
            'amount_rupees' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', Rule::in(['upi', 'bank_transfer', 'card', 'netbanking', 'cheque', 'cash', 'gateway'])],
            'gateway_transaction_id' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = isset($validated['invoice_id'])
            ? SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->findOrFail($validated['invoice_id'])
            : null;

        $payment = $this->subscriptionService->recordPayment(
            $subscription,
            $invoice,
            Money::toPaise((string) $validated['amount_rupees']),
            $validated['payment_method'],
            $validated['gateway_transaction_id'] ?? null,
            $validated['notes'] ?? null,
            $request->user()
        );

        return ApiResponse::created($this->transformPayment($payment), 'Payment recorded.');
    }

    public function runLifecycleAndReminders(): JsonResponse
    {
        $result = $this->subscriptionService->syncLifecycleAndSendReminders();

        return ApiResponse::success($result, 'Subscription lifecycle sync and expiry reminders processed.');
    }

    private function transformSubscription(Subscription $s): array
    {
        return [
            'id' => $s->id,
            'society_id' => $s->society_id,
            'society' => $s->society ? [
                'id' => $s->society->id,
                'name' => $s->society->name,
                'code' => $s->society->code,
                'city' => $s->society->city,
                'status' => $s->society->status,
            ] : null,
            'plan_id' => $s->plan_id,
            'plan' => $s->plan ? [
                'id' => $s->plan->id,
                'name' => $s->plan->name,
                'slug' => $s->plan->slug,
            ] : null,
            'billing_cycle' => $s->billing_cycle,
            'status' => $s->status,
            'payment_status' => $s->payment_status,
            'renewal_status' => $s->renewal_status,
            'auto_renew' => $s->auto_renew,
            'amount_paise' => $s->amount_paise,
            'amount_formatted' => Money::formatInr($s->amount_paise),
            'starts_at' => $s->starts_at?->toIso8601String(),
            'ends_at' => $s->ends_at?->toIso8601String(),
            'grace_period_days' => $s->grace_period_days,
            'grace_ends_at' => $s->grace_ends_at?->toIso8601String(),
            'notes' => $s->notes,
        ];
    }

    private function transformInvoice(SubscriptionInvoice $inv): array
    {
        return [
            'id' => $inv->id,
            'invoice_number' => $inv->invoice_number,
            'society_id' => $inv->society_id,
            'society' => $inv->society ? [
                'id' => $inv->society->id,
                'name' => $inv->society->name,
                'code' => $inv->society->code,
                'gst_number' => $inv->society->gst_number,
            ] : null,
            'plan_name' => $inv->plan?->name,
            'billing_period_start' => $inv->billing_period_start?->format('d/m/Y'),
            'billing_period_end' => $inv->billing_period_end?->format('d/m/Y'),
            'issue_date' => $inv->issue_date?->format('d/m/Y'),
            'due_date' => $inv->due_date?->format('d/m/Y'),
            'subtotal_paise' => $inv->subtotal_paise,
            'discount_paise' => $inv->discount_paise,
            'tax_rate_bps' => $inv->tax_rate_bps,
            'tax_paise' => $inv->tax_paise,
            'total_paise' => $inv->total_paise,
            'total_formatted' => Money::formatInr($inv->total_paise),
            'status' => $inv->status,
            'notes' => $inv->notes,
        ];
    }

    private function transformPayment(SubscriptionPayment $p): array
    {
        return [
            'id' => $p->id,
            'payment_reference' => $p->payment_reference,
            'society_id' => $p->society_id,
            'society_name' => $p->society?->name,
            'invoice_number' => $p->invoice?->invoice_number,
            'amount_paise' => $p->amount_paise,
            'amount_formatted' => Money::formatInr($p->amount_paise),
            'payment_method' => $p->payment_method,
            'gateway_transaction_id' => $p->gateway_transaction_id,
            'status' => $p->status,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'notes' => $p->notes,
        ];
    }
}
