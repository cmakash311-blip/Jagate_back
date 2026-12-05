<?php

namespace App\Modules\Billing\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\PaymentTransaction;
use App\Modules\Billing\Services\MaintenanceBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly MaintenanceBillingService $billingService,
        private readonly TenantContext $tenantContext,
    ) {}

    public function handle(Request $request, string $gateway): JsonResponse
    {
        $secret = (string) config('services.payment_webhooks.secret', '');
        if ($secret === '') {
            return ApiResponse::error('Webhook secret is not configured.', 503, 'WEBHOOK_NOT_CONFIGURED');
        }

        $signature = (string) $request->header('X-Webhook-Signature', '');
        $rawBody = $request->getContent();
        $expected = hash_hmac('sha256', $rawBody, $secret);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            return ApiResponse::error('Invalid webhook signature.', 401, 'INVALID_SIGNATURE');
        }

        $validated = $request->validate([
            'gateway_order_id' => ['required', 'string', 'max:80'],
            'gateway_payment_id' => ['required', 'string', 'max:80'],
            'status' => ['required', 'string', 'in:captured,failed'],
            'payment_method' => ['nullable', 'string', 'in:upi,netbanking,card'],
        ]);

        // Resolve tenant outside global scope solely via matching gateway_order_id, then lock TenantContext
        $tx = PaymentTransaction::withoutGlobalScope('society')
            ->where('gateway', $gateway)
            ->where('gateway_order_id', $validated['gateway_order_id'])
            ->first();

        if ($tx === null) {
            return ApiResponse::error('Order not found.', 404, 'ORDER_NOT_FOUND');
        }

        // Idempotent replay protection
        if ($tx->status === 'captured' && $tx->payment_id !== null) {
            return ApiResponse::success(['idempotent_replay' => true, 'transaction_id' => $tx->id], 'Webhook already processed.');
        }

        $this->tenantContext->set($tx->society_id);

        try {
            if ($validated['status'] === 'failed') {
                $tx->update([
                    'status' => 'failed',
                    'verified_signature' => true,
                    'payload' => $request->all(),
                ]);

                return ApiResponse::success(['status' => 'failed'], 'Failed payment recorded.');
            }

            $invoice = MaintenanceInvoice::query()->findOrFail($tx->invoice_id);
            $payment = $this->billingService->recordPayment(
                $invoice,
                $tx->amount_paise,
                $validated['payment_method'] ?? 'upi',
                'gateway',
                $validated['gateway_payment_id'],
                null,
                true,
                "Gateway capture ({$gateway})"
            );

            $tx->update([
                'payment_id' => $payment->id,
                'gateway_payment_id' => $validated['gateway_payment_id'],
                'status' => 'captured',
                'verified_signature' => true,
                'payload' => $request->all(),
            ]);

            return ApiResponse::success([
                'transaction_id' => $tx->id,
                'payment_id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
            ], 'Payment captured cleanly.');
        } finally {
            $this->tenantContext->clear();
        }
    }
}
