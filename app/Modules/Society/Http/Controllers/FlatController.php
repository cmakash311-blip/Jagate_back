<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\Flat;
use App\Modules\Society\Models\FlatHistory;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FlatController extends Controller
{
    public function __construct(
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = Flat::query()
            ->with(['building:id,name,code', 'wing:id,name,code', 'floor:id,floor_number,label'])
            ->withCount(['residents', 'vehicles'])
            ->orderBy('flat_number');

        if ($request->filled('building_id')) {
            $query->where('building_id', $request->integer('building_id'));
        }
        if ($request->filled('wing_id')) {
            $query->where('wing_id', $request->integer('wing_id'));
        }
        if ($request->filled('occupancy_status')) {
            $query->where('occupancy_status', $request->input('occupancy_status'));
        }
        if ($request->filled('flat_status')) {
            $query->where('flat_status', $request->input('flat_status'));
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where('flat_number', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $currentFlatCount = Flat::query()->count();
        if (! $this->limitService->canAddFlats($society, $currentFlatCount, 1)) {
            return ApiResponse::error(
                'Flat limit reached for your current subscription plan. Please upgrade your plan.',
                422,
                'PLAN_FLAT_LIMIT_EXCEEDED'
            );
        }

        $validated = $request->validate([
            'building_id' => ['required', 'integer', Rule::exists('buildings', 'id')->where('society_id', $society->id)],
            'wing_id' => ['nullable', 'integer', Rule::exists('wings', 'id')->where('society_id', $society->id)],
            'floor_id' => ['nullable', 'integer', Rule::exists('floors', 'id')->where('society_id', $society->id)],
            'flat_number' => [
                'required',
                'string',
                'max:40',
                Rule::unique('flats', 'flat_number')
                    ->where('society_id', $society->id)
                    ->where('building_id', $request->integer('building_id'))
                    ->where('wing_id', $request->input('wing_id')),
            ],
            'flat_type' => ['required', Rule::in(['1RK', '1BHK', '2BHK', '3BHK', '4BHK', 'penthouse', 'studio', 'villa', 'shop', 'office', 'other'])],
            'carpet_area_sqft' => ['nullable', 'numeric', 'min:50', 'max:50000'],
            'built_up_area_sqft' => ['nullable', 'numeric', 'min:50', 'max:50000'],
            'flat_status' => ['nullable', Rule::in(['active', 'inactive', 'under_maintenance'])],
            'occupancy_status' => ['nullable', Rule::in(['vacant', 'owner_occupied', 'tenant_occupied', 'locked'])],
            'parking_allocation' => ['nullable', 'string', 'max:120'],
            'parking_slots_count' => ['nullable', 'integer', 'min:0', 'max:10'],
            'ownership_type' => ['nullable', Rule::in(['freehold', 'leasehold', 'co_operative'])],
            'intercom_extension' => ['nullable', 'string', 'max:20'],
        ]);

        $flat = Flat::create([
            'society_id' => $society->id,
            'building_id' => $validated['building_id'],
            'wing_id' => $validated['wing_id'] ?? null,
            'floor_id' => $validated['floor_id'] ?? null,
            'flat_number' => strtoupper(trim($validated['flat_number'])),
            'flat_type' => $validated['flat_type'],
            'carpet_area_sqft' => $validated['carpet_area_sqft'] ?? null,
            'built_up_area_sqft' => $validated['built_up_area_sqft'] ?? null,
            'flat_status' => $validated['flat_status'] ?? 'active',
            'occupancy_status' => $validated['occupancy_status'] ?? 'vacant',
            'parking_allocation' => $validated['parking_allocation'] ?? null,
            'parking_slots_count' => $validated['parking_slots_count'] ?? 0,
            'ownership_type' => $validated['ownership_type'] ?? 'freehold',
            'intercom_extension' => $validated['intercom_extension'] ?? null,
        ]);

        $this->auditLogger->log('flat.created', 'flats', $request->user()?->id, $society->id, Flat::class, $flat->id, null, $flat->toArray(), $request);

        return ApiResponse::created($flat->load(['building', 'wing', 'floor']), 'Flat created.');
    }

    public function show(Flat $flat): JsonResponse
    {
        $flat->load([
            'building',
            'wing',
            'floor',
            'residents' => fn ($q) => $q->orderByDesc('is_primary_contact'),
            'tenants.resident',
            'vehicles',
            'histories',
        ]);

        return ApiResponse::success(['flat' => $flat]);
    }

    public function update(Request $request, Flat $flat): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'wing_id' => ['nullable', 'integer', Rule::exists('wings', 'id')->where('society_id', $society->id)],
            'floor_id' => ['nullable', 'integer', Rule::exists('floors', 'id')->where('society_id', $society->id)],
            'flat_type' => ['sometimes', Rule::in(['1RK', '1BHK', '2BHK', '3BHK', '4BHK', 'penthouse', 'studio', 'villa', 'shop', 'office', 'other'])],
            'carpet_area_sqft' => ['nullable', 'numeric', 'min:50', 'max:50000'],
            'built_up_area_sqft' => ['nullable', 'numeric', 'min:50', 'max:50000'],
            'flat_status' => ['sometimes', Rule::in(['active', 'inactive', 'under_maintenance'])],
            'occupancy_status' => ['sometimes', Rule::in(['vacant', 'owner_occupied', 'tenant_occupied', 'locked'])],
            'parking_allocation' => ['nullable', 'string', 'max:120'],
            'parking_slots_count' => ['nullable', 'integer', 'min:0', 'max:10'],
            'ownership_type' => ['sometimes', Rule::in(['freehold', 'leasehold', 'co_operative'])],
            'intercom_extension' => ['nullable', 'string', 'max:20'],
        ]);

        $flat->update($validated);

        return ApiResponse::success($flat->fresh(['building', 'wing', 'floor']), 'Flat updated.');
    }

    public function transferOwnership(Request $request, Flat $flat): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'new_owner_name' => ['required', 'string', 'max:150'],
            'new_owner_mobile' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'new_owner_email' => ['nullable', 'email', 'max:180'],
            'transfer_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $newOwner = DB::transaction(function () use ($flat, $validated, $society, $request): Resident {
            $normalizedMobile = IndianFormats::normalizeMobile($validated['new_owner_mobile']);

            // Close existing active owners for this flat
            $previousOwners = Resident::query()
                ->where('flat_id', $flat->id)
                ->whereIn('resident_type', ['owner', 'co_owner'])
                ->where('account_status', 'active')
                ->get();

            foreach ($previousOwners as $prev) {
                $prev->update([
                    'account_status' => 'moved_out',
                    'move_out_date' => $validated['transfer_date'],
                    'is_primary_contact' => false,
                ]);
            }

            $resident = Resident::create([
                'society_id' => $society->id,
                'flat_id' => $flat->id,
                'resident_type' => 'owner',
                'name' => $validated['new_owner_name'],
                'mobile' => $normalizedMobile,
                'email' => isset($validated['new_owner_email']) ? strtolower($validated['new_owner_email']) : null,
                'relationship_with_flat' => 'owner',
                'move_in_date' => $validated['transfer_date'],
                'verification_status' => 'verified',
                'verified_at' => now(),
                'verified_by' => $request->user()?->id,
                'account_status' => 'active',
                'is_primary_contact' => true,
            ]);

            if ($flat->occupancy_status === 'vacant') {
                $flat->update(['occupancy_status' => 'owner_occupied']);
            }

            FlatHistory::create([
                'society_id' => $society->id,
                'flat_id' => $flat->id,
                'event_type' => 'ownership_transferred',
                'occupant_type' => 'owner',
                'occupant_name' => $resident->name,
                'occupant_phone' => $resident->mobile,
                'effective_from' => $validated['transfer_date'],
                'notes' => $validated['notes'] ?? 'Ownership transferred',
                'recorded_by' => $request->user()?->id,
                'created_at' => now(),
            ]);

            return $resident;
        });

        $this->auditLogger->log('flat.ownership_transferred', 'flats', $request->user()?->id, $society->id, Flat::class, $flat->id, null, ['new_owner_id' => $newOwner->id], $request);

        return ApiResponse::success([
            'new_owner' => $newOwner,
            'flat' => $flat->fresh(['residents', 'histories']),
        ], 'Ownership transferred successfully.');
    }
}
