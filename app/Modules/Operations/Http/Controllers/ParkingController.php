<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Operations\Models\ParkingAllocation;
use App\Modules\Operations\Models\ParkingSlot;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ParkingController extends Controller
{
    public function slots(Request $request): JsonResponse
    {
        $query = ParkingSlot::query()
            ->with([
                'building:id,name,code',
                'activeAllocation.flat:id,flat_number',
                'activeAllocation.vehicle:id,vehicle_number,vehicle_type',
            ])
            ->orderBy('slot_code');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('slot_type')) {
            $query->where('slot_type', (string) $request->input('slot_type'));
        }
        if ($request->filled('building_id')) {
            $query->where('building_id', (int) $request->input('building_id'));
        }

        return ApiResponse::success(['slots' => $query->get()]);
    }

    public function storeSlot(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'building_id' => ['nullable', 'integer', Rule::exists('buildings', 'id')->where('society_id', $society->id)],
            'slot_code' => [
                'required',
                'string',
                'max:30',
                Rule::unique('parking_slots', 'slot_code')->where('society_id', $society->id),
            ],
            'slot_type' => ['required', Rule::in(['covered', 'open', 'ev', 'visitor', 'two_wheeler'])],
            'vehicle_type' => ['sometimes', Rule::in(['car', 'two_wheeler', 'ev', 'any'])],
            'is_visitor_slot' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $slot = ParkingSlot::create([
            'society_id' => $society->id,
            'building_id' => $validated['building_id'] ?? null,
            'slot_code' => strtoupper(trim($validated['slot_code'])),
            'slot_type' => $validated['slot_type'],
            'vehicle_type' => $validated['vehicle_type'] ?? 'car',
            'status' => 'available',
            'is_visitor_slot' => (bool) ($validated['is_visitor_slot'] ?? ($validated['slot_type'] === 'visitor')),
            'notes' => $validated['notes'] ?? null,
        ]);

        return ApiResponse::created($slot->load('building:id,name,code'), 'Parking slot created.');
    }

    public function allocations(Request $request): JsonResponse
    {
        $query = ParkingAllocation::query()
            ->with([
                'slot:id,slot_code,slot_type,vehicle_type,status',
                'flat:id,flat_number,building_id',
                'vehicle:id,vehicle_number,vehicle_type',
                'resident:id,name',
            ])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('flat_id')) {
            $query->where('flat_id', (int) $request->input('flat_id'));
        }

        return ApiResponse::success(['allocations' => $query->get()]);
    }

    public function allocate(Request $request, ParkingSlot $slot): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'vehicle_id' => ['nullable', 'integer', Rule::exists('vehicles', 'id')->where('society_id', $society->id)],
            'resident_id' => ['nullable', 'integer', Rule::exists('residents', 'id')->where('society_id', $society->id)],
            'allocation_type' => ['sometimes', Rule::in(['permanent', 'temporary', 'visitor'])],
            'allocated_until' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        if (empty($validated['flat_id']) && ($validated['allocation_type'] ?? 'permanent') !== 'visitor') {
            return ApiResponse::error('flat_id is required for non-visitor parking allocations.', 422, 'FLAT_REQUIRED');
        }

        $result = DB::transaction(function () use ($request, $society, $slot, $validated): JsonResponse|ParkingAllocation {
            $lockedSlot = ParkingSlot::query()->lockForUpdate()->findOrFail($slot->id);

            if ($lockedSlot->status === 'maintenance') {
                return ApiResponse::error('Parking slot is under maintenance.', 422, 'SLOT_IN_MAINTENANCE');
            }

            $existingActive = ParkingAllocation::query()
                ->where('parking_slot_id', $lockedSlot->id)
                ->where('status', 'active')
                ->exists();

            if ($existingActive || $lockedSlot->status === 'occupied') {
                return ApiResponse::error('Parking slot already has an active allocation.', 422, 'SLOT_ALREADY_ALLOCATED');
            }

            $allocation = ParkingAllocation::create([
                'society_id' => $society->id,
                'parking_slot_id' => $lockedSlot->id,
                'flat_id' => $validated['flat_id'] ?? null,
                'vehicle_id' => $validated['vehicle_id'] ?? null,
                'resident_id' => $validated['resident_id'] ?? null,
                'allocation_type' => $validated['allocation_type'] ?? 'permanent',
                'allocated_from' => now(),
                'allocated_until' => $validated['allocated_until'] ?? null,
                'status' => 'active',
                'allocated_by_user_id' => $request->user()?->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            $lockedSlot->update(['status' => 'occupied']);

            return $allocation;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::created(
            $result->load(['slot:id,slot_code,slot_type,status', 'flat:id,flat_number', 'vehicle:id,vehicle_number,vehicle_type']),
            'Parking slot allocated.'
        );
    }

    public function release(ParkingAllocation $allocation): JsonResponse
    {
        if ($allocation->status === 'released') {
            return ApiResponse::error('Parking allocation is already released.', 422, 'ALREADY_RELEASED');
        }

        $released = DB::transaction(function () use ($allocation): ParkingAllocation {
            $locked = ParkingAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            $locked->update([
                'status' => 'released',
                'released_at' => now(),
            ]);

            $slot = ParkingSlot::query()->lockForUpdate()->find($locked->parking_slot_id);
            if ($slot !== null && $slot->status === 'occupied') {
                $slot->update(['status' => 'available']);
            }

            return $locked->fresh(['slot:id,slot_code,slot_type,status', 'flat:id,flat_number']);
        });

        return ApiResponse::success($released, 'Parking slot released.');
    }
}
