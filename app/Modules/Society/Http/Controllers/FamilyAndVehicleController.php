<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FamilyAndVehicleController extends Controller
{
    public function familyIndex(Request $request): JsonResponse
    {
        $query = FamilyMember::query()
            ->with(['flat.building:id,name,code', 'primaryResident:id,name,mobile'])
            ->orderByDesc('id');

        if ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }
        if ($request->filled('primary_resident_id')) {
            $query->where('primary_resident_id', $request->integer('primary_resident_id'));
        }

        return ApiResponse::success(['family_members' => $query->get()]);
    }

    public function familyStore(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'primary_resident_id' => ['required', 'integer', Rule::exists('residents', 'id')->where('society_id', $society->id)],
            'name' => ['required', 'string', 'max:150'],
            'relationship' => ['required', Rule::in(['spouse', 'child', 'parent', 'sibling', 'other'])],
            'mobile' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:180'],
            'can_invite_visitors' => ['boolean'],
            'can_approve_visitors' => ['boolean'],
            'can_manage_vehicles' => ['boolean'],
            'can_view_maintenance' => ['boolean'],
        ]);

        $primaryResident = Resident::query()->findOrFail($validated['primary_resident_id']);

        $member = FamilyMember::create([
            'society_id' => $society->id,
            'flat_id' => $primaryResident->flat_id,
            'primary_resident_id' => $primaryResident->id,
            'name' => $validated['name'],
            'relationship' => $validated['relationship'],
            'mobile' => isset($validated['mobile']) ? IndianFormats::normalizeMobile($validated['mobile']) : null,
            'email' => isset($validated['email']) ? strtolower($validated['email']) : null,
            'can_invite_visitors' => (bool) ($validated['can_invite_visitors'] ?? true),
            'can_approve_visitors' => (bool) ($validated['can_approve_visitors'] ?? true),
            'can_manage_vehicles' => (bool) ($validated['can_manage_vehicles'] ?? false),
            'can_view_maintenance' => (bool) ($validated['can_view_maintenance'] ?? false),
            'is_active' => true,
        ]);

        return ApiResponse::created($member->load(['flat.building', 'primaryResident']), 'Family member added.');
    }

    public function familyUpdate(Request $request, FamilyMember $familyMember): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'relationship' => ['sometimes', Rule::in(['spouse', 'child', 'parent', 'sibling', 'other'])],
            'mobile' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'email' => ['nullable', 'email', 'max:180'],
            'can_invite_visitors' => ['sometimes', 'boolean'],
            'can_approve_visitors' => ['sometimes', 'boolean'],
            'can_manage_vehicles' => ['sometimes', 'boolean'],
            'can_view_maintenance' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['mobile'])) {
            $validated['mobile'] = IndianFormats::normalizeMobile($validated['mobile']);
        }
        if (isset($validated['email'])) {
            $validated['email'] = strtolower($validated['email']);
        }

        $familyMember->update($validated);

        return ApiResponse::success($familyMember->fresh(['flat.building', 'primaryResident']), 'Family member updated.');
    }

    public function vehicleIndex(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = Vehicle::query()
            ->with(['flat.building:id,name,code', 'resident:id,name', 'familyMember:id,name'])
            ->orderByDesc('id');

        if ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }
        if ($request->filled('search')) {
            $search = strtoupper(trim((string) $request->input('search')));
            $query->where('vehicle_number', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function vehicleStore(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $normalizedPlate = strtoupper(preg_replace('/\s+/', '', (string) $request->input('vehicle_number', '')));
        $request->merge(['vehicle_number' => $normalizedPlate]);

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'resident_id' => ['nullable', 'integer', Rule::exists('residents', 'id')->where('society_id', $society->id)],
            'family_member_id' => ['nullable', 'integer', Rule::exists('family_members', 'id')->where('society_id', $society->id)],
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
            'parking_slot' => ['nullable', 'string', 'max:40'],
        ]);

        $vehicle = Vehicle::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'resident_id' => $validated['resident_id'] ?? null,
            'family_member_id' => $validated['family_member_id'] ?? null,
            'vehicle_number' => $validated['vehicle_number'],
            'vehicle_type' => $validated['vehicle_type'],
            'make_model' => $validated['make_model'] ?? null,
            'color' => $validated['color'] ?? null,
            'parking_slot' => $validated['parking_slot'] ?? null,
            'is_active' => true,
        ]);

        return ApiResponse::created($vehicle->load(['flat.building', 'resident', 'familyMember']), 'Vehicle registered.');
    }

    public function vehicleUpdate(Request $request, Vehicle $vehicle): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_type' => ['sometimes', Rule::in(['two_wheeler', 'car', 'ev', 'bicycle', 'commercial'])],
            'make_model' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:40'],
            'parking_slot' => ['nullable', 'string', 'max:40'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $vehicle->update($validated);

        return ApiResponse::success($vehicle->fresh(['flat.building', 'resident', 'familyMember']), 'Vehicle updated.');
    }
}
