<?php

namespace App\Modules\Platform\Services;

use App\Core\Services\AuditLogger;
use App\Core\Support\Money;
use App\Models\User;
use App\Modules\Platform\Models\PlatformNotification;
use App\Modules\Platform\Models\PlatformSetting;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SocietyModule;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionInvoice;
use App\Modules\Platform\Models\SubscriptionPayment;
use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SubscriptionService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function activate(
        Society $society,
        SubscriptionPlan $plan,
        string $billingCycle,
        ?User $actor = null,
        ?int $gracePeriodDays = null,
        bool $autoRenew = false,
        ?string $notes = null,
        bool $markPaid = false,
        string $paymentMethod = 'bank_transfer',
    ): Subscription {
        return DB::transaction(function () use (
            $society,
            $plan,
            $billingCycle,
            $actor,
            $gracePeriodDays,
            $autoRenew,
            $notes,
            $markPaid,
            $paymentMethod
        ): Subscription {
            $now = now();
            $graceDays = $gracePeriodDays ?? (int) PlatformSetting::getTypedValue('default_grace_period_days', 7);

            // Supersede any existing non-closed subscriptions for this society
            Subscription::query()
                ->where('society_id', $society->id)
                ->whereIn('status', ['trial', 'active', 'grace'])
                ->update(['status' => 'cancelled', 'cancelled_at' => $now]);

            [$startsAt, $endsAt, $status, $paymentStatus, $amountPaise] = $this->resolveCycleAttributes(
                $plan,
                $billingCycle,
                $now,
                $markPaid
            );

            $subscription = Subscription::create([
                'society_id' => $society->id,
                'plan_id' => $plan->id,
                'billing_cycle' => $billingCycle,
                'status' => $status,
                'payment_status' => $paymentStatus,
                'renewal_status' => $autoRenew ? 'auto' : 'manual',
                'auto_renew' => $autoRenew,
                'amount_paise' => $amountPaise,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'grace_period_days' => $graceDays,
                'grace_ends_at' => $endsAt?->copy()->addDays($graceDays),
                'notes' => $notes,
                'created_by' => $actor?->id,
            ]);

            $society->update([
                'status' => $status === 'trial' ? 'trial' : 'active',
                'is_active' => true,
            ]);

            $this->syncSocietyModulesFromPlan($society, $plan, $actor);

            if ($amountPaise > 0 && in_array($billingCycle, ['monthly', 'yearly'], true)) {
                $invoice = $this->generateInvoice($subscription, 0, $actor);
                if ($markPaid) {
                    $this->recordPayment(
                        $subscription,
                        $invoice,
                        $invoice->total_paise,
                        $paymentMethod,
                        null,
                        'Initial activation payment',
                        $actor
                    );
                }
            }

            $this->auditLogger->log(
                action: 'subscription.activated',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $society->id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                newValues: $subscription->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function changePlan(
        Subscription $subscription,
        SubscriptionPlan $newPlan,
        string $actionType,
        ?string $billingCycle = null,
        ?User $actor = null,
        ?string $notes = null,
    ): Subscription {
        return DB::transaction(function () use ($subscription, $newPlan, $actionType, $billingCycle, $actor, $notes): Subscription {
            $oldValues = $subscription->toArray();
            $cycle = $billingCycle ?? $subscription->billing_cycle;
            $amountPaise = $this->priceForCycle($newPlan, $cycle);

            $subscription->update([
                'plan_id' => $newPlan->id,
                'billing_cycle' => $cycle,
                'amount_paise' => $amountPaise,
                'notes' => $notes ?? $subscription->notes,
            ]);

            $this->syncSocietyModulesFromPlan($subscription->society, $newPlan, $actor);

            if ($actionType === 'upgrade' && $amountPaise > 0) {
                $this->generateInvoice($subscription, 0, $actor);
            }

            $this->auditLogger->log(
                action: "subscription.{$actionType}",
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                oldValues: $oldValues,
                newValues: $subscription->fresh()->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function extend(Subscription $subscription, int $days, ?string $notes = null, ?User $actor = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $days, $notes, $actor): Subscription {
            $oldValues = $subscription->toArray();
            $baseEnd = ($subscription->ends_at && $subscription->ends_at->isFuture())
                ? $subscription->ends_at->copy()
                : now();

            $newEnd = $baseEnd->addDays($days);
            $newGraceEnd = $newEnd->copy()->addDays($subscription->grace_period_days);

            $subscription->update([
                'ends_at' => $newEnd,
                'grace_ends_at' => $newGraceEnd,
                'status' => $subscription->status === 'expired' || $subscription->status === 'grace' ? 'active' : $subscription->status,
                'notes' => $notes ?? $subscription->notes,
            ]);

            if ($subscription->society->status !== 'suspended') {
                $subscription->society->update(['status' => 'active', 'is_active' => true]);
            }

            $this->auditLogger->log(
                action: 'subscription.extended',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                oldValues: $oldValues,
                newValues: $subscription->fresh()->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function suspend(Subscription $subscription, ?string $reason = null, ?User $actor = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $reason, $actor): Subscription {
            $oldValues = $subscription->toArray();

            $subscription->update([
                'status' => 'suspended',
                'suspended_at' => now(),
                'notes' => $reason ?? $subscription->notes,
            ]);

            $subscription->society->update([
                'status' => 'suspended',
                'is_active' => false,
            ]);

            $this->auditLogger->log(
                action: 'subscription.suspended',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                oldValues: $oldValues,
                newValues: $subscription->fresh()->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function cancel(Subscription $subscription, ?string $reason = null, ?User $actor = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $reason, $actor): Subscription {
            $oldValues = $subscription->toArray();

            $subscription->update([
                'status' => 'cancelled',
                'renewal_status' => 'cancelled',
                'auto_renew' => false,
                'cancelled_at' => now(),
                'notes' => $reason ?? $subscription->notes,
            ]);

            $subscription->society->update([
                'status' => 'inactive',
                'is_active' => false,
            ]);

            $this->auditLogger->log(
                action: 'subscription.cancelled',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                oldValues: $oldValues,
                newValues: $subscription->fresh()->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function renew(
        Subscription $subscription,
        ?string $billingCycle = null,
        bool $markPaid = true,
        string $paymentMethod = 'bank_transfer',
        ?User $actor = null,
    ): Subscription {
        return DB::transaction(function () use ($subscription, $billingCycle, $markPaid, $paymentMethod, $actor): Subscription {
            $oldValues = $subscription->toArray();
            $plan = $subscription->plan;
            $cycle = $billingCycle ?? ($subscription->billing_cycle === 'trial' ? 'monthly' : $subscription->billing_cycle);
            $amountPaise = $this->priceForCycle($plan, $cycle);

            $startBase = ($subscription->ends_at && $subscription->ends_at->isFuture())
                ? $subscription->ends_at->copy()
                : now();

            $newEnd = match ($cycle) {
                'yearly' => $startBase->copy()->addYear(),
                'monthly' => $startBase->copy()->addMonth(),
                default => null,
            };

            $subscription->update([
                'billing_cycle' => $cycle,
                'status' => 'active',
                'payment_status' => $amountPaise === 0 ? 'free' : ($markPaid ? 'paid' : 'pending'),
                'amount_paise' => $amountPaise,
                'ends_at' => $newEnd,
                'grace_ends_at' => $newEnd?->copy()->addDays($subscription->grace_period_days),
                'suspended_at' => null,
                'cancelled_at' => null,
                'expiry_reminder_sent_at' => null,
            ]);

            $subscription->society->update([
                'status' => 'active',
                'is_active' => true,
            ]);

            if ($amountPaise > 0) {
                $invoice = $this->generateInvoice($subscription, 0, $actor);
                if ($markPaid) {
                    $this->recordPayment(
                        $subscription,
                        $invoice,
                        $invoice->total_paise,
                        $paymentMethod,
                        null,
                        'Subscription renewal payment',
                        $actor
                    );
                }
            }

            $this->auditLogger->log(
                action: 'subscription.renewed',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: Subscription::class,
                recordId: $subscription->id,
                oldValues: $oldValues,
                newValues: $subscription->fresh()->toArray()
            );

            return $subscription->fresh(['plan', 'society']);
        });
    }

    public function generateInvoice(
        Subscription $subscription,
        int $discountPaise = 0,
        ?User $actor = null,
        ?string $notes = null,
    ): SubscriptionInvoice {
        $subtotal = max(0, $subscription->amount_paise);
        $discount = min($subtotal, max(0, $discountPaise));
        $taxable = $subtotal - $discount;
        $taxRateBps = (int) PlatformSetting::getTypedValue('subscription_gst_rate_bps', 1800);
        $taxPaise = Money::calculateTaxPaise($taxable, $taxRateBps);
        $totalPaise = $taxable + $taxPaise;

        $periodStart = now()->toDateString();
        $periodEnd = ($subscription->ends_at ?? now()->addMonth())->toDateString();

        return SubscriptionInvoice::create([
            'invoice_number' => 'JAG-INV-'.now()->format('Ym').'-'.strtoupper(Str::random(6)),
            'society_id' => $subscription->society_id,
            'subscription_id' => $subscription->id,
            'plan_id' => $subscription->plan_id,
            'billing_period_start' => $periodStart,
            'billing_period_end' => $periodEnd,
            'issue_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal_paise' => $subtotal,
            'discount_paise' => $discount,
            'tax_rate_bps' => $taxRateBps,
            'tax_paise' => $taxPaise,
            'total_paise' => $totalPaise,
            'currency' => 'INR',
            'status' => $totalPaise === 0 ? 'paid' : 'issued',
            'notes' => $notes,
            'created_by' => $actor?->id,
        ]);
    }

    public function recordPayment(
        Subscription $subscription,
        ?SubscriptionInvoice $invoice,
        int $amountPaise,
        string $method = 'bank_transfer',
        ?string $gatewayTransactionId = null,
        ?string $notes = null,
        ?User $actor = null,
    ): SubscriptionPayment {
        return DB::transaction(function () use ($subscription, $invoice, $amountPaise, $method, $gatewayTransactionId, $notes, $actor): SubscriptionPayment {
            $payment = SubscriptionPayment::create([
                'payment_reference' => 'JAG-PAY-'.now()->format('YmdHis').'-'.strtoupper(Str::random(5)),
                'society_id' => $subscription->society_id,
                'subscription_id' => $subscription->id,
                'invoice_id' => $invoice?->id,
                'amount_paise' => $amountPaise,
                'currency' => 'INR',
                'payment_method' => $method,
                'gateway_transaction_id' => $gatewayTransactionId,
                'status' => 'paid',
                'paid_at' => now(),
                'notes' => $notes,
                'recorded_by' => $actor?->id,
            ]);

            if ($invoice !== null) {
                $paidTotal = (int) SubscriptionPayment::query()
                    ->where('invoice_id', $invoice->id)
                    ->where('status', 'paid')
                    ->sum('amount_paise');

                $invoice->update([
                    'status' => $paidTotal >= $invoice->total_paise ? 'paid' : 'partially_paid',
                ]);
            }

            $subscription->update([
                'payment_status' => 'paid',
                'status' => $subscription->status === 'grace' ? 'active' : $subscription->status,
            ]);

            $this->auditLogger->log(
                action: 'subscription.payment_recorded',
                module: 'subscriptions',
                userId: $actor?->id,
                societyId: $subscription->society_id,
                recordType: SubscriptionPayment::class,
                recordId: $payment->id,
                newValues: $payment->toArray()
            );

            return $payment;
        });
    }

    /**
     * Transition expiring/expired subscriptions and queue expiry reminder notifications.
     *
     * @return array{moved_to_grace: int, moved_to_expired: int, reminders_sent: int}
     */
    public function syncLifecycleAndSendReminders(): array
    {
        $now = now();
        $movedToGrace = 0;
        $movedToExpired = 0;
        $remindersSent = 0;

        // 1. Move past-ends_at active/trial subscriptions into grace (if within grace_ends_at) or expired
        $pastEnd = Subscription::query()
            ->with('society')
            ->whereIn('status', ['trial', 'active'])
            ->whereNotNull('ends_at')
            ->where('ends_at', '<', $now)
            ->get();

        foreach ($pastEnd as $sub) {
            if ($sub->grace_ends_at !== null && $sub->grace_ends_at->greaterThanOrEqualTo($now)) {
                $sub->update(['status' => 'grace']);
                $movedToGrace++;
            } else {
                $sub->update(['status' => 'expired']);
                $sub->society?->update(['status' => 'inactive', 'is_active' => false]);
                $movedToExpired++;
            }
        }

        // 2. Expire grace subscriptions whose grace_ends_at has passed
        $pastGrace = Subscription::query()
            ->with('society')
            ->where('status', 'grace')
            ->whereNotNull('grace_ends_at')
            ->where('grace_ends_at', '<', $now)
            ->get();

        foreach ($pastGrace as $sub) {
            $sub->update(['status' => 'expired']);
            $sub->society?->update(['status' => 'inactive', 'is_active' => false]);
            $movedToExpired++;
        }

        // 3. Send expiry reminders for subscriptions expiring within N days
        $reminderDays = (int) PlatformSetting::getTypedValue('expiry_reminder_days_before', 7);
        $cutoff = $now->copy()->addDays($reminderDays);

        $expiringSoon = Subscription::query()
            ->with(['society', 'plan'])
            ->whereIn('status', ['trial', 'active'])
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [$now, $cutoff])
            ->whereNull('expiry_reminder_sent_at')
            ->get();

        foreach ($expiringSoon as $sub) {
            PlatformNotification::create([
                'society_id' => $sub->society_id,
                'user_id' => $sub->society?->primary_admin_user_id,
                'channel' => 'in_app',
                'type' => 'expiry_reminder',
                'title' => 'Subscription Expiring Soon',
                'body' => sprintf(
                    'Your %s plan for %s expires on %s. Please renew to avoid service interruption.',
                    $sub->plan?->name ?? 'current',
                    $sub->society?->name ?? 'Society',
                    $sub->ends_at?->timezone('Asia/Kolkata')->format('d/m/Y') ?? ''
                ),
                'status' => 'sent',
                'sent_at' => $now,
                'meta' => ['subscription_id' => $sub->id],
            ]);

            $sub->update(['expiry_reminder_sent_at' => $now]);
            $remindersSent++;
        }

        return [
            'moved_to_grace' => $movedToGrace,
            'moved_to_expired' => $movedToExpired,
            'reminders_sent' => $remindersSent,
        ];
    }

    private function resolveCycleAttributes(
        SubscriptionPlan $plan,
        string $billingCycle,
        Carbon $now,
        bool $markPaid,
    ): array {
        return match ($billingCycle) {
            'free' => [$now, null, 'active', 'free', 0],
            'trial' => [$now, $now->copy()->addDays(max(1, $plan->trial_days ?: 14)), 'trial', 'trial', 0],
            'monthly' => [$now, $now->copy()->addMonth(), 'active', $markPaid ? 'paid' : 'pending', $plan->monthly_price_paise],
            'yearly' => [$now, $now->copy()->addYear(), 'active', $markPaid ? 'paid' : 'pending', $plan->yearly_price_paise],
            default => throw new \InvalidArgumentException('Unsupported billing cycle.'),
        };
    }

    private function priceForCycle(SubscriptionPlan $plan, string $cycle): int
    {
        return match ($cycle) {
            'monthly' => $plan->monthly_price_paise,
            'yearly' => $plan->yearly_price_paise,
            default => 0,
        };
    }

    private function syncSocietyModulesFromPlan(Society $society, SubscriptionPlan $plan, ?User $actor): void
    {
        $planModules = $plan->modules ?? [];
        foreach ($planModules as $moduleKey) {
            SocietyModule::query()->updateOrCreate(
                ['society_id' => $society->id, 'module_key' => $moduleKey],
                ['is_enabled' => true, 'updated_by' => $actor?->id]
            );
        }
    }
}
