<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Operations\Models\StaffAttendance;
use App\Modules\Operations\Models\StaffLeave;
use App\Modules\Operations\Models\StaffMember;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StaffOperationsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = StaffMember::query()
            ->with('user:id,name,email,phone')
            ->orderBy('name');

        if ($request->filled('role_type')) {
            $query->where('role_type', (string) $request->input('role_type'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('employee_code', 'like', "%{$term}%");
            });
        }

        return ApiResponse::success(['staff' => $query->get()]);
    }

    public function myProfile(Request $request): JsonResponse
    {
        $userId = $request->user()?->id;
        $staffMember = StaffMember::query()
            ->where('user_id', $userId)
            ->with([
                'attendances' => fn ($q) => $q->limit(15),
                'leaves' => fn ($q) => $q->limit(15),
            ])
            ->first();

        return ApiResponse::success(['staff_member' => $staffMember]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('user_societies', 'user_id')->where('society_id', $society->id),
            ],
            'employee_code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('staff_members', 'employee_code')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'role_type' => ['required', Rule::in(['guard', 'supervisor', 'housekeeping', 'maintenance', 'plumber', 'electrician', 'manager', 'other'])],
            'shift_type' => ['sometimes', Rule::in(['morning', 'evening', 'night', 'rotational'])],
            'daily_start_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'daily_end_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'monthly_salary' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'joining_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $staffMember = StaffMember::create([
            'society_id' => $society->id,
            'user_id' => $validated['user_id'] ?? null,
            'employee_code' => strtoupper(trim($validated['employee_code'])),
            'name' => trim($validated['name']),
            'phone' => IndianFormats::normalizeMobile($validated['phone']),
            'role_type' => $validated['role_type'],
            'shift_type' => $validated['shift_type'] ?? 'morning',
            'daily_start_time' => $validated['daily_start_time'] ?? '08:00',
            'daily_end_time' => $validated['daily_end_time'] ?? '17:00',
            'monthly_salary_paise' => Money::toPaise((string) ($validated['monthly_salary'] ?? '0')),
            'joining_date' => $validated['joining_date'] ?? now()->toDateString(),
            'status' => 'active',
        ]);

        return ApiResponse::created($staffMember, 'Staff member registered.');
    }

    public function update(Request $request, StaffMember $staffMember): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'phone' => ['sometimes', 'regex:'.IndianFormats::MOBILE_REGEX],
            'role_type' => ['sometimes', Rule::in(['guard', 'supervisor', 'housekeeping', 'maintenance', 'plumber', 'electrician', 'manager', 'other'])],
            'shift_type' => ['sometimes', Rule::in(['morning', 'evening', 'night', 'rotational'])],
            'daily_start_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'daily_end_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'monthly_salary' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'status' => ['sometimes', Rule::in(['active', 'on_leave', 'inactive'])],
        ]);

        $updates = $validated;
        if (isset($validated['phone'])) {
            $updates['phone'] = IndianFormats::normalizeMobile($validated['phone']);
        }
        if (array_key_exists('monthly_salary', $validated)) {
            $updates['monthly_salary_paise'] = Money::toPaise((string) $validated['monthly_salary']);
            unset($updates['monthly_salary']);
        }

        $staffMember->update($updates);

        return ApiResponse::success($staffMember->fresh(), 'Staff member updated.');
    }

    public function attendances(Request $request): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $canManageAll = $user !== null && (
            $user->hasSocietyPermission($society->id, 'society.staff.manage')
            || $user->hasSocietyPermission($society->id, 'society.staff.view')
        );

        $query = StaffAttendance::query()
            ->with(['staffMember:id,employee_code,name,role_type,shift_type', 'markedBy:id,name'])
            ->orderByDesc('attendance_date')
            ->orderByDesc('id');

        if (! $canManageAll) {
            $myStaffId = StaffMember::query()
                ->where('user_id', $request->user()?->id)
                ->value('id');
            $query->where('staff_member_id', $myStaffId ?? 0);
        } elseif ($request->filled('staff_member_id')) {
            $query->where('staff_member_id', (int) $request->input('staff_member_id'));
        }

        if ($request->filled('date')) {
            $query->whereDate('attendance_date', (string) $request->input('date'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['attendances' => $query->limit(100)->get()]);
    }

    public function markAttendance(Request $request, StaffMember $staffMember): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $canManageAll = $request->user()?->hasSocietyPermission($society->id, 'society.staff.manage') ?? false;

        if (! $canManageAll && $staffMember->user_id !== $request->user()?->id) {
            return ApiResponse::error('You may only mark your own staff shift attendance.', 403, 'SELF_ATTENDANCE_ONLY');
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['check_in', 'check_out', 'mark'])],
            'attendance_date' => ['nullable', 'date_format:Y-m-d'],
            'shift_name' => ['nullable', Rule::in(['morning', 'evening', 'night'])],
            'status' => ['nullable', Rule::in(['present', 'absent', 'half_day', 'on_leave'])],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);

        $date = $validated['attendance_date'] ?? now()->toDateString();
        $action = $validated['action'];

        $result = DB::transaction(function () use ($request, $society, $staffMember, $validated, $date, $action): JsonResponse|StaffAttendance {
            $existing = StaffAttendance::query()
                ->where('staff_member_id', $staffMember->id)
                ->whereDate('attendance_date', $date)
                ->lockForUpdate()
                ->first();

            if ($action === 'check_out') {
                if ($existing === null || $existing->checked_in_at === null) {
                    return ApiResponse::error('No open check-in found for this date.', 422, 'NOT_CHECKED_IN');
                }
                $existing->update([
                    'checked_out_at' => now(),
                    'remarks' => $validated['remarks'] ?? $existing->remarks,
                ]);

                return $existing->fresh('staffMember:id,employee_code,name,role_type');
            }

            if ($existing !== null) {
                if ($action === 'check_in' && $existing->checked_in_at !== null) {
                    return ApiResponse::error('Staff member already checked in for this date.', 422, 'ALREADY_CHECKED_IN');
                }
                $existing->update([
                    'shift_name' => $validated['shift_name'] ?? $existing->shift_name,
                    'status' => $validated['status'] ?? $existing->status,
                    'checked_in_at' => $action === 'check_in' ? now() : $existing->checked_in_at,
                    'marked_by_user_id' => $request->user()?->id,
                    'remarks' => $validated['remarks'] ?? $existing->remarks,
                ]);

                return $existing->fresh('staffMember:id,employee_code,name,role_type');
            }

            return StaffAttendance::create([
                'society_id' => $society->id,
                'staff_member_id' => $staffMember->id,
                'attendance_date' => $date,
                'shift_name' => $validated['shift_name'] ?? ($staffMember->shift_type === 'rotational' ? 'morning' : $staffMember->shift_type),
                'checked_in_at' => $action === 'check_in' ? now() : null,
                'status' => $validated['status'] ?? 'present',
                'marked_by_user_id' => $request->user()?->id,
                'remarks' => $validated['remarks'] ?? null,
            ])->load('staffMember:id,employee_code,name,role_type');
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success($result, 'Staff attendance recorded.');
    }

    public function leaves(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $user = $request->user();
        $canManageAll = $user !== null && (
            $user->hasSocietyPermission($society->id, 'society.staff.manage')
            || $user->hasSocietyPermission($society->id, 'society.staff.view')
        );

        $query = StaffLeave::query()
            ->with(['staffMember:id,employee_code,name,role_type', 'approvedBy:id,name'])
            ->orderByDesc('id');

        if (! $canManageAll) {
            $myStaffId = StaffMember::query()
                ->where('user_id', $request->user()?->id)
                ->value('id');
            $query->where('staff_member_id', $myStaffId ?? 0);
        } elseif ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['leaves' => $query->limit(100)->get()]);
    }

    public function requestLeave(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $canManageAll = $request->user()?->hasSocietyPermission($society->id, 'society.staff.manage') ?? false;

        $validated = $request->validate([
            'staff_member_id' => ['nullable', 'integer', Rule::exists('staff_members', 'id')->where('society_id', $society->id)],
            'leave_type' => ['required', Rule::in(['casual', 'sick', 'earned', 'unpaid'])],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:400'],
        ]);

        $staffMemberId = $validated['staff_member_id'] ?? StaffMember::query()
            ->where('user_id', $request->user()?->id)
            ->value('id');

        if ($staffMemberId === null) {
            return ApiResponse::error('No linked staff profile found for leave request.', 422, 'STAFF_PROFILE_REQUIRED');
        }

        $staffMember = StaffMember::query()->findOrFail($staffMemberId);
        if (! $canManageAll && $staffMember->user_id !== $request->user()?->id) {
            return ApiResponse::error('You may only apply for your own leave.', 403, 'SELF_LEAVE_ONLY');
        }

        $overlap = StaffLeave::query()
            ->where('staff_member_id', $staffMember->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where('start_date', '<=', $validated['end_date'])
            ->where('end_date', '>=', $validated['start_date'])
            ->exists();

        if ($overlap) {
            return ApiResponse::error('Overlapping leave request already exists for these dates.', 422, 'LEAVE_OVERLAP');
        }

        $leave = StaffLeave::create([
            'society_id' => $society->id,
            'staff_member_id' => $staffMember->id,
            'leave_type' => $validated['leave_type'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        return ApiResponse::created($leave->load('staffMember:id,employee_code,name,role_type'), 'Leave request submitted.');
    }

    public function reviewLeave(Request $request, StaffLeave $leave): JsonResponse
    {
        if ($leave->status !== 'pending') {
            return ApiResponse::error('Leave request has already been reviewed.', 422, 'ALREADY_REVIEWED');
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);

        $updated = DB::transaction(function () use ($request, $leave, $validated): StaffLeave {
            $locked = StaffLeave::query()->lockForUpdate()->findOrFail($leave->id);
            $locked->update([
                'status' => $validated['decision'],
                'approved_by_user_id' => $request->user()?->id,
                'approved_at' => now(),
                'remarks' => $validated['remarks'] ?? null,
            ]);

            if ($validated['decision'] === 'approved') {
                $today = now()->toDateString();
                if ($locked->start_date->toDateString() <= $today && $locked->end_date->toDateString() >= $today) {
                    StaffMember::query()
                        ->where('id', $locked->staff_member_id)
                        ->update(['status' => 'on_leave']);
                }
            }

            return $locked->fresh(['staffMember:id,employee_code,name,role_type', 'approvedBy:id,name']);
        });

        return ApiResponse::success($updated, 'Leave request reviewed.');
    }
}
