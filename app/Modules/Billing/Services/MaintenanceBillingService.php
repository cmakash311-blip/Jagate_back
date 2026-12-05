<?php

namespace App\Modules\Billing\Services;

use App\Core\Services\AuditLogger;
use App\Core\Support\Money;
use App\Models\User;
use App\Modules\Billing\Models\MaintenanceChargeHead;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\MaintenancePayment;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Flat;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class MaintenanceBillingService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Generate monthly maintenance invoices across active flats for the given society.
     *
     * @return array{created: int, skipped_existing: int}
     */
    public function generateMonthlyInvoices(
        Society $society,
        string $billingMonth,
        string $dueDate,
        ?User $actor = null,
        ?int $buildingId = null,
    ): array {
        $chargeHeads = MaintenanceChargeHead::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($chargeHeads->isEmpty()) {
            throw new \InvalidArgumentException('At least one active charge head is required before generating invoices.');
        }

        $periodStart = Carbon::createFromFormat('Y-m', $billingMonth)->startOfMonth();
        $periodEnd = $periodStart->copy()->endOfMonth();
        $issueDate = now()->toDateString();

        $flatsQuery = Flat::query()->where('flat_status', 'active');
        if ($buildingId !== null) {
            $flatsQuery->where('building_id', $buildingId);
        }
        $flats = $flatsQuery->get();

        $existingFlatIds = MaintenanceInvoice::query()
            ->where('billing_month', $billingMonth)
            ->pluck('flat_id')
            ->flip()
            ->all();

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use (
            $flats,
            $existingFlatIds,
            $chargeHeads,
            $society,
            $billingMonth,
            $periodStart,
            $periodEnd,
            $issueDate,
            $dueDate,
            $actor,
            &$created,
            &$skipped
        ): void {
            foreach ($flats as $flat) {
                if (isset($existingFlatIds[$flat->id])) {
                    $skipped++;

                    continue;
                }

                $subtotal = 0;
                $tax = 0;
                $lineItems = [];
                $area = (string) ($flat->built_up_area_sqft ?? $flat->carpet_area_sqft ?? '0');

                foreach ($chargeHeads as $head) {
                    $lineAmount = $head->calculation_mode === 'per_sqft'
                        ? (int) bcmul((string) $head->amount_paise, is_numeric($area) ? $area : '0', 0)
                        : $head->amount_paise;

                    if ($lineAmount <= 0) {
                        continue;
                    }

                    $lineTax = $head->gst_applicable
                        ? Money::calculateTaxPaise($lineAmount, $head->gst_rate_bps)
                        : 0;

                    $subtotal += $lineAmount;
                    $tax += $lineTax;

                    $lineItems[] = [
                        'code' => $head->code,
                        'name' => $head->name,
                        'mode' => $head->calculation_mode,
                        'amount_paise' => $lineAmount,
                        'tax_paise' => $lineTax,
                    ];
                }

                $total = $subtotal + $tax;
                $invNo = sprintf(
                    'INV-%s-%s-%s',
                    strtoupper(preg_replace('/[^A-Z0-9]/i', '', $society->code) ?: 'SOC'),
                    str_replace('-', '', $billingMonth),
                    strtoupper(preg_replace('/[^A-Z0-9]/i', '', $flat->flat_number) ?: (string) $flat->id)
                );

                MaintenanceInvoice::create([
                    'society_id' => $society->id,
                    'flat_id' => $flat->id,
                    'invoice_number' => $invNo,
                    'billing_month' => $billingMonth,
                    'period_start' => $periodStart->toDateString(),
                    'period_end' => $periodEnd->toDateString(),
                    'issue_date' => $issueDate,
                    'due_date' => $dueDate,
                    'subtotal_paise' => $subtotal,
                    'tax_paise' => $tax,
                    'late_fee_paise' => 0,
                    'discount_paise' => 0,
                    'total_paise' => $total,
                    'paid_paise' => 0,
                    'balance_paise' => $total,
                    'status' => $total === 0 ? 'paid' : 'unpaid',
                    'line_items' => $lineItems,
                    'generated_by_user_id' => $actor?->id,
                ]);
                $created++;
            }
        });

        $this->auditLogger->log(
            'billing.invoices_generated',
            'billing',
            $actor?->id,
            $society->id,
            null,
            null,
            null,
            ['billing_month' => $billingMonth, 'created' => $created, 'skipped' => $skipped]
        );

        return ['created' => $created, 'skipped_existing' => $skipped];
    }

    public function applyLateFees(Society $society, int $lateFeePaise, int $graceDays = 0, ?User $actor = null): int
    {
        $cutoffDate = now()->subDays($graceDays)->toDateString();
        $updatedCount = 0;

        DB::transaction(function () use ($cutoffDate, $lateFeePaise, &$updatedCount): void {
            $invoices = MaintenanceInvoice::query()
                ->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])
                ->whereDate('due_date', '<', $cutoffDate)
                ->lockForUpdate()
                ->get();

            foreach ($invoices as $inv) {
                $changed = false;
                if ($inv->late_fee_paise === 0 && $lateFeePaise > 0) {
                    $newTotal = $inv->subtotal_paise + $inv->tax_paise + $lateFeePaise - $inv->discount_paise;
                    $inv->late_fee_paise = $lateFeePaise;
                    $inv->total_paise = max(0, $newTotal);
                    $inv->balance_paise = max(0, $inv->total_paise - $inv->paid_paise);
                    $changed = true;
                }
                if ($inv->status !== 'overdue' && $inv->balance_paise > 0) {
                    $inv->status = 'overdue';
                    $changed = true;
                }
                if ($changed) {
                    $inv->save();
                    $updatedCount++;
                }
            }
        });

        if ($updatedCount > 0) {
            $this->auditLogger->log(
                'billing.late_fees_applied',
                'billing',
                $actor?->id,
                $society->id,
                null,
                null,
                null,
                ['updated_count' => $updatedCount, 'late_fee_paise' => $lateFeePaise]
            );
        }

        return $updatedCount;
    }

    /**
     * Atomically record a maintenance payment (either verified immediately or pending offline approval).
     */
    public function recordPayment(
        MaintenanceInvoice $invoice,
        int $amountPaise,
        string $method,
        string $channel,
        ?string $referenceNumber,
        ?User $actor,
        bool $autoVerify = true,
        ?string $notes = null,
    ): MaintenancePayment {
        return DB::transaction(function () use (
            $invoice,
            $amountPaise,
            $method,
            $channel,
            $referenceNumber,
            $actor,
            $autoVerify,
            $notes
        ): MaintenancePayment {
            /** @var MaintenanceInvoice $locked */
            $locked = MaintenanceInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if (in_array($locked->status, ['paid', 'cancelled'], true)) {
                throw new \InvalidArgumentException('INVOICE_NOT_PAYABLE');
            }

            if ($amountPaise <= 0 || $amountPaise > $locked->balance_paise) {
                throw new \InvalidArgumentException('PAYMENT_EXCEEDS_BALANCE');
            }

            $receiptNo = sprintf(
                'RCPT-%d-%s',
                $locked->society_id,
                strtoupper(substr(bin2hex(random_bytes(5)), 0, 10))
            );

            $payment = MaintenancePayment::create([
                'society_id' => $locked->society_id,
                'invoice_id' => $locked->id,
                'flat_id' => $locked->flat_id,
                'recorded_by_user_id' => $actor?->id,
                'receipt_number' => $receiptNo,
                'amount_paise' => $amountPaise,
                'payment_method' => $method,
                'payment_channel' => $channel,
                'verification_status' => $autoVerify ? 'verified' : 'pending',
                'reference_number' => $referenceNumber,
                'paid_at' => now(),
                'verified_by_user_id' => $autoVerify ? $actor?->id : null,
                'verified_at' => $autoVerify ? now() : null,
                'notes' => $notes,
            ]);

            if ($autoVerify) {
                $this->applyVerifiedPaymentToInvoice($locked, $amountPaise);
            }

            return $payment;
        });
    }

    public function verifyOfflinePayment(MaintenancePayment $payment, string $decision, User $verifier): MaintenancePayment
    {
        return DB::transaction(function () use ($payment, $decision, $verifier): MaintenancePayment {
            /** @var MaintenancePayment $lockedPay */
            $lockedPay = MaintenancePayment::query()->lockForUpdate()->findOrFail($payment->id);
            if ($lockedPay->verification_status !== 'pending') {
                throw new \InvalidArgumentException('PAYMENT_ALREADY_DECIDED');
            }

            $lockedPay->update([
                'verification_status' => $decision,
                'verified_by_user_id' => $verifier->id,
                'verified_at' => now(),
            ]);

            if ($decision === 'verified') {
                /** @var MaintenanceInvoice $lockedInv */
                $lockedInv = MaintenanceInvoice::query()->lockForUpdate()->findOrFail($lockedPay->invoice_id);
                if ($lockedPay->amount_paise > $lockedInv->balance_paise) {
                    throw new \InvalidArgumentException('PAYMENT_EXCEEDS_BALANCE');
                }
                $this->applyVerifiedPaymentToInvoice($lockedInv, $lockedPay->amount_paise);
            }

            return $lockedPay->fresh();
        });
    }

    private function applyVerifiedPaymentToInvoice(MaintenanceInvoice $invoice, int $amountPaise): void
    {
        $newPaid = $invoice->paid_paise + $amountPaise;
        $newBalance = max(0, $invoice->total_paise - $newPaid);

        $invoice->update([
            'paid_paise' => $newPaid,
            'balance_paise' => $newBalance,
            'status' => $newBalance === 0 ? 'paid' : 'partially_paid',
        ]);
    }
}
