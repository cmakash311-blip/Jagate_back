<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPayment;
use App\Modules\Platform\Models\UserSociety;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PlatformDashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $totalSocieties = Society::query()->count();
        $activeSocieties = Society::query()->where('status', 'active')->where('is_active', true)->count();
        $inactiveSocieties = Society::query()->where(function ($q): void {
            $q->where('is_active', false)->orWhereIn('status', ['inactive', 'suspended']);
        })->count();
        $trialSocieties = Society::query()->where('status', 'trial')->count();

        $activeSubscriptionsCount = Subscription::query()->whereIn('status', ['active', 'grace'])->count();
        $expiredSubscriptionsCount = Subscription::query()->where('status', 'expired')->count();

        $totalRegisteredUsers = User::query()->count();

        $totalResidents = Schema::hasTable('residents')
            ? (int) DB::table('residents')->whereNull('deleted_at')->count()
            : (int) UserSociety::query()
                ->whereHas('role', fn ($q) => $q->whereIn('slug', ['resident', 'owner', 'tenant']))
                ->distinct('user_id')
                ->count('user_id');

        $totalGuards = (int) UserSociety::query()
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['security_guard', 'security_supervisor']))
            ->distinct('user_id')
            ->count('user_id');

        $totalBuildings = Schema::hasTable('buildings') ? (int) DB::table('buildings')->count() : 0;
        $totalFlats = Schema::hasTable('flats') ? (int) DB::table('flats')->count() : 0;

        // Calculate real MRR & ARR in paise using integer/bcmath arithmetic
        $activePaidSubs = Subscription::query()
            ->with('plan')
            ->whereIn('status', ['active', 'grace'])
            ->whereIn('billing_cycle', ['monthly', 'yearly'])
            ->get();

        $mrrPaise = 0;
        foreach ($activePaidSubs as $sub) {
            $amount = $sub->amount_paise > 0 ? $sub->amount_paise : ($sub->billing_cycle === 'yearly'
                ? ($sub->plan?->yearly_price_paise ?? 0)
                : ($sub->plan?->monthly_price_paise ?? 0));

            if ($sub->billing_cycle === 'monthly') {
                $mrrPaise += $amount;
            } elseif ($sub->billing_cycle === 'yearly') {
                $mrrPaise += Money::yearlyToMonthlyEquivalentPaise($amount);
            }
        }
        $arrPaise = (int) bcmul((string) $mrrPaise, '12', 0);

        $recentSocieties = Society::query()
            ->with(['latestSubscription.plan'])
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(fn (Society $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'code' => $s->code,
                'city' => $s->city,
                'state' => $s->state,
                'status' => $s->status,
                'plan_name' => $s->latestSubscription?->plan?->name ?? 'None',
                'created_at' => $s->created_at?->toIso8601String(),
            ]);

        $recentPayments = SubscriptionPayment::query()
            ->with(['society:id,name,code', 'subscription.plan:id,name'])
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(fn (SubscriptionPayment $p) => [
                'id' => $p->id,
                'payment_reference' => $p->payment_reference,
                'society_name' => $p->society?->name,
                'society_code' => $p->society?->code,
                'plan_name' => $p->subscription?->plan?->name,
                'amount_paise' => $p->amount_paise,
                'amount_formatted' => Money::formatInr($p->amount_paise),
                'payment_method' => $p->payment_method,
                'status' => $p->status,
                'paid_at' => $p->paid_at?->toIso8601String(),
            ]);

        return ApiResponse::success([
            'kpis' => [
                'total_societies' => $totalSocieties,
                'active_societies' => $activeSocieties,
                'inactive_societies' => $inactiveSocieties,
                'trial_societies' => $trialSocieties,
                'expired_subscriptions' => $expiredSubscriptionsCount,
                'total_registered_users' => $totalRegisteredUsers,
                'total_residents' => $totalResidents,
                'total_security_guards' => $totalGuards,
                'total_buildings' => $totalBuildings,
                'total_flats' => $totalFlats,
                'active_subscriptions' => $activeSubscriptionsCount,
                'mrr_paise' => $mrrPaise,
                'arr_paise' => $arrPaise,
                'mrr_formatted' => Money::formatInr($mrrPaise),
                'arr_formatted' => Money::formatInr($arrPaise),
            ],
            'recent_societies' => $recentSocieties,
            'recent_payments' => $recentPayments,
        ]);
    }
}
