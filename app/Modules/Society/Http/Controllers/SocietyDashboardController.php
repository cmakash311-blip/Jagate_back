<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounting\Models\Asset;
use App\Modules\Accounting\Models\SocietyExpense;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Billing\Models\MaintenancePayment;
use App\Modules\Communication\Models\Complaint;
use App\Modules\Communication\Models\Notice;
use App\Modules\Gatekeeper\Models\Delivery;
use App\Modules\Gatekeeper\Models\GuardShift;
use App\Modules\Gatekeeper\Models\VisitorEntry;
use App\Modules\Operations\Models\FacilityBooking;
use App\Modules\Operations\Models\ParkingSlot;
use App\Modules\Operations\Models\StaffAttendance;
use App\Modules\Operations\Models\StaffMember;
use App\Modules\Platform\Models\PlatformNotification;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Tenant;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SocietyDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        /** @var UserSociety $membership */
        $membership = $request->attributes->get('active_membership');

        $role = $user->resolveSocietyRole($society->id) ?? $membership->role;
        $roleSlug = $role?->slug ?? 'resident';
        $dashboardKey = MobileAuthController::ROLE_DASHBOARD_MAP[$roleSlug] ?? 'resident';
        $permissions = $user->getSocietyPermissionSlugs($society->id);

        $summary = $this->buildRoleScopedSummary($user, $society, $dashboardKey, $permissions);

        $unreadNotifications = PlatformNotification::query()
            ->where('society_id', $society->id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return ApiResponse::success([
            'society' => [
                'id' => $society->id,
                'name' => $society->name,
                'code' => $society->code,
                'city' => $society->city,
                'logo_url' => $society->logo_path ? "/api/v1/files/society-logo/{$society->id}" : null,
            ],
            'role' => [
                'slug' => $roleSlug,
                'name' => $role?->name ?? 'Resident',
                'dashboard_key' => $dashboardKey,
            ],
            'permissions' => $permissions,
            'unread_notifications_count' => $unreadNotifications,
            'summary' => $summary,
        ]);
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array<string, mixed>
     */
    private function buildRoleScopedSummary(User $user, Society $society, string $dashboardKey, array $permissions): array
    {
        if ($dashboardKey === 'admin_committee') {
            return [
                'buildings_count' => Building::query()->count(),
                'flats_count' => Flat::query()->count(),
                'active_residents_count' => Resident::query()->where('account_status', 'active')->count(),
                'pending_verifications' => Resident::query()->where('verification_status', 'pending')->count(),
                'pending_tenant_approvals' => Tenant::query()->where('approval_status', 'pending')->count(),
                'active_vehicles_count' => Vehicle::query()->where('is_active', true)->count(),
                'open_complaints_count' => Complaint::query()->whereIn('status', ['open', 'assigned', 'in_progress', 'escalated'])->count(),
                'active_notices_count' => Notice::query()->where('is_published', true)->count(),
                'available_parking_slots' => ParkingSlot::query()->where('status', 'available')->count(),
                'active_staff_count' => StaffMember::query()->where('status', 'active')->count(),
                'pending_facility_bookings' => FacilityBooking::query()->where('status', 'pending')->count(),
            ];
        }

        if ($dashboardKey === 'finance') {
            $pendingPaise = (int) MaintenanceInvoice::query()
                ->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])
                ->sum('balance_paise');
            $collectedPaise = (int) MaintenancePayment::query()
                ->where('verification_status', 'verified')
                ->whereYear('paid_at', now()->year)
                ->whereMonth('paid_at', now()->month)
                ->sum('amount_paise');

            $expensesPaise = (int) SocietyExpense::query()
                ->where('status', 'paid')
                ->whereYear('expense_date', now()->year)
                ->whereMonth('expense_date', now()->month)
                ->sum('net_payable_paise');

            return [
                'flats_count' => Flat::query()->count(),
                'occupied_flats_count' => Flat::query()->whereIn('occupancy_status', ['owner_occupied', 'tenant_occupied'])->count(),
                'pending_dues_inr' => Money::toRupeesString($pendingPaise),
                'collected_this_month_inr' => Money::toRupeesString($collectedPaise),
                'expenses_this_month_inr' => Money::toRupeesString($expensesPaise),
                'assets_count' => Asset::query()->where('status', 'operational')->count(),
                'billing_module_ready' => in_array('society.billing.view', $permissions, true),
            ];
        }

        if ($dashboardKey === 'security_gate') {
            // Security Guard/Supervisor MUST NOT receive resident financial data or personal PII lists
            $hasActiveShift = GuardShift::query()
                ->where('guard_user_id', $user->id)
                ->where('status', 'active')
                ->exists();

            return [
                'buildings_count' => Building::query()->count(),
                'flats_count' => Flat::query()->count(),
                'registered_vehicles_count' => Vehicle::query()->where('is_active', true)->count(),
                'visitors_inside_now' => VisitorEntry::query()->where('status', 'inside')->count(),
                'pending_visitor_approvals' => VisitorEntry::query()->where('status', 'pending_approval')->count(),
                'deliveries_pending_pickup' => Delivery::query()->where('status', 'at_gate')->count(),
                'has_active_shift' => $hasActiveShift,
            ];
        }

        if ($dashboardKey === 'staff') {
            $staffProfile = StaffMember::query()->where('user_id', $user->id)->first();
            $todayAttendance = $staffProfile !== null
                ? StaffAttendance::query()
                    ->where('staff_member_id', $staffProfile->id)
                    ->whereDate('attendance_date', now()->toDateString())
                    ->first()
                : null;
            $shiftStatus = 'off_duty';
            if ($todayAttendance !== null) {
                $shiftStatus = ($todayAttendance->checked_in_at !== null && $todayAttendance->checked_out_at === null)
                    ? 'checked_in'
                    : $todayAttendance->status;
            }

            return [
                'assigned_open_tickets' => Complaint::query()
                    ->where('assigned_to_user_id', $user->id)
                    ->whereIn('status', ['assigned', 'in_progress', 'escalated'])
                    ->count(),
                'completed_today' => Complaint::query()
                    ->where('assigned_to_user_id', $user->id)
                    ->whereDate('resolved_at', now()->toDateString())
                    ->count(),
                'shift_status' => $shiftStatus,
            ];
        }

        // Resident / Tenant dashboard scoped strictly to user's own flat/resident profile
        $myResidents = Resident::query()
            ->with('flat.building:id,name,code')
            ->whereMatchesUser($user)
            ->where('account_status', 'active')
            ->get();

        $myFlatIds = $myResidents->pluck('flat_id')->unique()->values();

        return [
            'my_flats' => $myResidents->map(fn (Resident $r) => [
                'flat_id' => $r->flat_id,
                'flat_number' => $r->flat?->flat_number,
                'building_name' => $r->flat?->building?->name,
                'resident_type' => $r->resident_type,
                'verification_status' => $r->verification_status,
            ])->values(),
            'my_vehicles_count' => $myFlatIds->isNotEmpty()
                ? Vehicle::query()->whereIn('flat_id', $myFlatIds)->where('is_active', true)->count()
                : 0,
            'pending_visitor_approvals' => $myFlatIds->isNotEmpty()
                ? VisitorEntry::query()->whereIn('flat_id', $myFlatIds)->where('status', 'pending_approval')->count()
                : 0,
            'pending_deliveries' => $myFlatIds->isNotEmpty()
                ? Delivery::query()->whereIn('flat_id', $myFlatIds)->where('status', 'at_gate')->count()
                : 0,
            'outstanding_dues_inr' => Money::toRupeesString(
                $myFlatIds->isNotEmpty()
                    ? (int) MaintenanceInvoice::query()
                        ->whereIn('flat_id', $myFlatIds)
                        ->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])
                        ->sum('balance_paise')
                    : 0
            ),
        ];
    }
}

