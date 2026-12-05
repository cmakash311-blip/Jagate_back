<?php

namespace App\Modules\Integrations\Services;

use App\Core\Support\Money;
use App\Modules\Billing\Models\MaintenancePayment;
use App\Modules\Billing\Models\PaymentTransaction;

class GatewayReconciliationService
{
    /**
     * Cross-verify payment gateway transactions against verified invoice settlements.
     *
     * @return array<string, mixed>
     */
    public function reconcile(): array
    {
        $transactions = PaymentTransaction::query()->orderByDesc('id')->get();
        $capturedTotalPaise = 0;
        $matchedCount = 0;
        $discrepancies = [];

        foreach ($transactions as $tx) {
            if ($tx->status === 'captured') {
                $capturedTotalPaise += (int) $tx->amount_paise;
                $hasPayment = MaintenancePayment::query()
                    ->where('invoice_id', $tx->invoice_id)
                    ->where('verification_status', 'verified')
                    ->where('reference_number', $tx->gateway_payment_id)
                    ->exists();

                if ($hasPayment) {
                    $matchedCount++;
                } else {
                    $discrepancies[] = [
                        'transaction_id' => $tx->id,
                        'gateway_order_id' => $tx->gateway_order_id,
                        'amount_inr' => Money::toRupeesString((int) $tx->amount_paise),
                        'reason' => 'Captured gateway transaction missing linked verified MaintenancePayment receipt.',
                    ];
                }
            } elseif ($tx->status === 'created' && $tx->created_at !== null && $tx->created_at->lt(now()->subHours(24))) {
                $discrepancies[] = [
                    'transaction_id' => $tx->id,
                    'gateway_order_id' => $tx->gateway_order_id,
                    'amount_inr' => Money::toRupeesString((int) $tx->amount_paise),
                    'reason' => 'Stale uncaptured gateway order older than 24 hours.',
                ];
            }
        }

        return [
            'total_transactions' => $transactions->count(),
            'captured_count' => $transactions->where('status', 'captured')->count(),
            'pending_count' => $transactions->where('status', 'created')->count(),
            'matched_count' => $matchedCount,
            'discrepancy_count' => count($discrepancies),
            'captured_total_paise' => $capturedTotalPaise,
            'captured_total_inr' => Money::toRupeesString($capturedTotalPaise),
            'discrepancies' => $discrepancies,
        ];
    }
}
