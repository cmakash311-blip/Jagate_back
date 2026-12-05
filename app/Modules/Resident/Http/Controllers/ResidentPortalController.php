<?php

namespace App\Modules\Resident\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Billing\Models\MaintenanceInvoice;
use App\Modules\Resident\Models\MoveRequest;
use App\Modules\Resident\Models\ResidentPet;
use App\Modules\Resident\Models\ResidentPreference;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ResidentPortalController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function household(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $residents = $this->resolveUserResidents($user);
        $flatIds = $this->resolveUserFlatIds($user);

        $flats = $flatIds !== []
            ? Flat::query()
                ->with(['building:id,name,code', 'wing:id,name,code', 'floor:id,label'])
                ->whereIn('id', $flatIds)
                ->get()
            : collect();

        $familyMembers = $flatIds !== []
            ? FamilyMember::query()->whereIn('flat_id', $flatIds)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $vehicles = $flatIds !== []
            ? Vehicle::query()->whereIn('flat_id', $flatIds)->where('is_active', true)->orderBy('vehicle_number')->get()
            : collect();

        $pets = $flatIds !== []
            ? ResidentPet::query()->whereIn('flat_id', $flatIds)->where('is_active', true)->orderBy('name')->get()
            : collect();

        return ApiResponse::success([
            'flats' => $flats,
            'primary_residents' => $residents->map(fn (Resident $r) => [
                'id' => $r->id,
                'flat_id' => $r->flat_id,
                'resident_type' => $r->resident_type,
                'name' => $r->name,
                'verification_status' => $r->verification_status,
            ])->values(),
            'family_members' => $familyMembers,
            'vehicles' => $vehicles,
            'pets' => $pets,
        ]);
    }

    public function addFamilyMember(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'name' => ['required', 'string', 'max:150'],
            'relationship' => ['required', Rule::in(['spouse', 'child', 'parent', 'sibling', 'other'])],
            'mobile' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'can_invite_visitors' => ['boolean'],
            'can_approve_visitors' => ['boolean'],
        ]);

        if (! $this->userOwnsFlat($user, (int) $validated['flat_id'])) {
            return ApiResponse::error('You can only manage family members for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $primaryResident = Resident::query()
            ->where('flat_id', $validated['flat_id'])
            ->where('account_status', 'active')
            ->orderByDesc('is_primary_contact')
            ->first();

        if ($primaryResident === null) {
            return ApiResponse::error('No active primary resident found for this flat.', 422, 'PRIMARY_RESIDENT_REQUIRED');
        }

        $member = FamilyMember::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'primary_resident_id' => $primaryResident->id,
            'name' => $validated['name'],
            'relationship' => $validated['relationship'],
            'mobile' => isset($validated['mobile']) ? IndianFormats::normalizeMobile($validated['mobile']) : null,
            'can_invite_visitors' => (bool) ($validated['can_invite_visitors'] ?? true),
            'can_approve_visitors' => (bool) ($validated['can_approve_visitors'] ?? true),
            'can_manage_vehicles' => false,
            'can_view_maintenance' => false,
            'is_active' => true,
        ]);

        return ApiResponse::created($member, 'Family member added to your flat.');
    }

    public function addVehicle(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $normalizedPlate = strtoupper(preg_replace('/\s+/', '', (string) $request->input('vehicle_number', '')) ?? '');
        $request->merge(['vehicle_number' => $normalizedPlate]);

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'vehicle_number' => [
                'required',
                'string',
                'max:20',
                'regex:/^[A-Z0-9-]{4,20}$/',
                Rule::unique('vehicles', 'vehicle_number')->where('society_id', $society->id),
            ],
            'vehicle_type' => ['required', Rule::in(['two_wheeler', 'car', 'ev', 'bicycle', 'commercial'])],
            'make_model' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:40'],
        ]);

        if (! $this->userOwnsFlat($user, (int) $validated['flat_id'])) {
            return ApiResponse::error('You can only register vehicles for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $vehicle = Vehicle::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'vehicle_number' => $validated['vehicle_number'],
            'vehicle_type' => $validated['vehicle_type'],
            'make_model' => $validated['make_model'] ?? null,
            'color' => $validated['color'] ?? null,
            'is_active' => true,
        ]);

        return ApiResponse::created($vehicle, 'Vehicle registered.');
    }

    public function storePet(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'name' => ['required', 'string', 'max:100'],
            'species' => ['required', Rule::in(['dog', 'cat', 'bird', 'other'])],
            'breed' => ['nullable', 'string', 'max:80'],
            'color' => ['nullable', 'string', 'max:40'],
            'vaccination_valid_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (! $this->userOwnsFlat($user, (int) $validated['flat_id'])) {
            return ApiResponse::error('You can only register pets for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $resident = Resident::query()
            ->where('flat_id', $validated['flat_id'])
            ->where('user_id', $user->id)
            ->first();

        $pet = ResidentPet::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'resident_id' => $resident?->id,
            'name' => $validated['name'],
            'species' => $validated['species'],
            'breed' => $validated['breed'] ?? null,
            'color' => $validated['color'] ?? null,
            'vaccination_valid_until' => $validated['vaccination_valid_until'] ?? null,
            'is_active' => true,
            'notes' => $validated['notes'] ?? null,
        ]);

        return ApiResponse::created($pet, 'Pet added to household.');
    }

    public function preferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $flatIds = $this->resolveUserFlatIds($user);
        if ($flatIds === []) {
            return ApiResponse::error('No active flat linked to your account.', 422, 'NO_FLAT_LINKED');
        }

        $targetFlatId = $request->filled('flat_id') ? $request->integer('flat_id') : $flatIds[0];
        if (! in_array($targetFlatId, $flatIds, true)) {
            return ApiResponse::error('You can only view preferences for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $pref = ResidentPreference::query()->firstOrCreate(
            ['society_id' => $society->id, 'flat_id' => $targetFlatId],
            [
                'auto_approve_deliveries' => false,
                'leave_parcels_at_gate' => true,
                'quiet_hours_dnd' => false,
                'allow_intercom_calls' => true,
            ]
        );

        return ApiResponse::success(['preference' => $pref]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $flatIds = $this->resolveUserFlatIds($user);
        if ($flatIds === []) {
            return ApiResponse::error('No active flat linked to your account.', 422, 'NO_FLAT_LINKED');
        }

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'auto_approve_deliveries' => ['sometimes', 'boolean'],
            'leave_parcels_at_gate' => ['sometimes', 'boolean'],
            'quiet_hours_dnd' => ['sometimes', 'boolean'],
            'dnd_start' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'dnd_end' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'allow_intercom_calls' => ['sometimes', 'boolean'],
            'preferred_gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
        ]);

        $targetFlatId = isset($validated['flat_id']) ? (int) $validated['flat_id'] : $flatIds[0];
        if (! in_array($targetFlatId, $flatIds, true)) {
            return ApiResponse::error('You can only update preferences for your own flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $pref = ResidentPreference::query()->firstOrCreate(
            ['society_id' => $society->id, 'flat_id' => $targetFlatId]
        );

        unset($validated['flat_id']);
        $pref->fill($validated);
        $pref->updated_by_user_id = $user->id;
        $pref->save();

        return ApiResponse::success(['preference' => $pref->fresh()], 'Preferences updated.');
    }

    /**
     * Privacy-safe Neighbor & Managing Committee Directory: excludes private emails & mobile numbers.
     */
    public function directory(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $flats = Flat::query()
            ->with([
                'building:id,name,code',
                'residents' => fn ($q) => $q->where('account_status', 'active')
                    ->where('verification_status', 'verified')
                    ->orderByDesc('is_primary_contact')
                    ->select('id', 'flat_id', 'name', 'resident_type'),
            ])
            ->where('flat_status', 'active')
            ->orderBy('flat_number')
            ->limit(150)
            ->get()
            ->map(fn (Flat $f) => [
                'flat_id' => $f->id,
                'flat_number' => $f->flat_number,
                'building_name' => $f->building?->name,
                'building_code' => $f->building?->code,
                'occupancy_status' => $f->occupancy_status,
                'resident_name' => $f->residents->first()?->name,
            ])->values();

        $committee = UserSociety::query()
            ->with(['user:id,name', 'role:id,name,slug'])
            ->where('society_id', $society->id)
            ->where('status', 'active')
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['society_admin', 'chairman', 'secretary', 'treasurer', 'committee_member']))
            ->get()
            ->map(fn (UserSociety $m) => [
                'name' => $m->user?->name,
                'role_name' => $m->role?->name,
                'role_slug' => $m->role?->slug,
            ])->values();

        return ApiResponse::success([
            'neighbors' => $flats,
            'committee' => $committee,
        ]);
    }

    public function duesSummary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $flatIds = $this->resolveUserFlatIds($user);

        $invoices = $flatIds !== []
            ? MaintenanceInvoice::query()
                ->with('flat:id,flat_number')
                ->whereIn('flat_id', $flatIds)
                ->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])
                ->orderBy('due_date')
                ->get()
            : collect();

        $totalOutstandingPaise = (int) $invoices->sum('balance_paise');

        return ApiResponse::success([
            'currency' => 'INR',
            'flat_ids' => $flatIds,
            'total_outstanding_paise' => $totalOutstandingPaise,
            'total_outstanding_formatted' => Money::formatInr($totalOutstandingPaise),
            'pending_invoices_count' => $invoices->count(),
            'pending_invoices' => $invoices,
        ]);
    }

    public function myMoveRequests(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $flatIds = $this->resolveUserFlatIds($user);

        $requests = MoveRequest::query()
            ->with(['flat.building:id,name,code', 'reviewer:id,name'])
            ->where(function ($q) use ($user, $flatIds): void {
                $q->where('requested_by_user_id', $user->id);
                if ($flatIds !== []) {
                    $q->orWhereIn('flat_id', $flatIds);
                }
            })
            ->orderByDesc('id')
            ->get();

        return ApiResponse::success(['move_requests' => $requests]);
    }

    public function storeMoveRequest(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'request_type' => ['required', Rule::in(['move_in', 'move_out'])],
            'preferred_date' => ['required', 'date', 'after_or_equal:today'],
            'time_slot' => ['nullable', 'string', 'max:40'],
            'mover_company' => ['nullable', 'string', 'max:120'],
            'vehicle_number' => ['nullable', 'string', 'max:25'],
            'lift_required' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        if (! $this->userOwnsFlat($user, (int) $validated['flat_id'])) {
            return ApiResponse::error('You can only submit move requests for your assigned flat.', 403, 'FLAT_ACCESS_DENIED');
        }

        $moveRequest = MoveRequest::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'requested_by_user_id' => $user->id,
            'request_type' => $validated['request_type'],
            'preferred_date' => $validated['preferred_date'],
            'time_slot' => $validated['time_slot'] ?? null,
            'mover_company' => $validated['mover_company'] ?? null,
            'vehicle_number' => ! empty($validated['vehicle_number'])
                ? strtoupper(preg_replace('/\s+/', '', $validated['vehicle_number']) ?? '')
                : null,
            'lift_required' => (bool) ($validated['lift_required'] ?? true),
            'status' => 'pending',
            'notes' => $validated['notes'] ?? null,
        ]);

        $this->auditLogger->log('move_request.created', 'move_requests', $user->id, $society->id, MoveRequest::class, $moveRequest->id, null, ['request_type' => $moveRequest->request_type, 'flat_id' => $moveRequest->flat_id], $request);

        return ApiResponse::created($moveRequest->load('flat.building:id,name,code'), 'Move request submitted.');
    }

    public function adminMoveRequests(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = MoveRequest::query()
            ->with(['flat.building:id,name,code', 'requester:id,name,phone', 'reviewer:id,name'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('request_type')) {
            $query->where('request_type', (string) $request->input('request_type'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function reviewMoveRequest(Request $request, MoveRequest $moveRequest): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected', 'completed'])],
            'review_remarks' => ['nullable', 'string', 'max:400'],
        ]);

        $moveRequest->update([
            'status' => $validated['status'],
            'reviewed_by_user_id' => $request->user()?->id,
            'reviewed_at' => now(),
            'review_remarks' => $validated['review_remarks'] ?? null,
        ]);

        $this->auditLogger->log('move_request.reviewed', 'move_requests', $request->user()?->id, $society->id, MoveRequest::class, $moveRequest->id, null, ['status' => $validated['status']], $request);

        return ApiResponse::success($moveRequest->fresh(['flat.building:id,name,code', 'requester:id,name', 'reviewer:id,name']), 'Move request updated.');
    }

    private function userOwnsFlat(User $user, int $flatId): bool
    {
        return in_array($flatId, $this->resolveUserFlatIds($user), true);
    }

    private function resolveUserResidents(User $user)
    {
        return Resident::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id);
                if ($user->phone) {
                    $q->orWhere('mobile', $user->phone);
                }
            })
            ->where('account_status', 'active')
            ->get();
    }

    /**
     * @return array<int, int>
     */
    private function resolveUserFlatIds(User $user): array
    {
        $residentFlats = $this->resolveUserResidents($user)->pluck('flat_id')->all();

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
