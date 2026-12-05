<?php

namespace App\Modules\Gatekeeper\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Gatekeeper\Models\VehicleGateLog;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VehicleGateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = VehicleGateLog::query()
            ->with(['gate:id,name,code', 'flat:id,flat_number', 'vehicle:id,vehicle_number,parking_slot'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $search = strtoupper(trim((string) $request->input('search')));
            $query->where('vehicle_number', 'like', "%{$search}%");
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function entry(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $normalizedPlate = strtoupper(preg_replace('/\s+/', '', (string) $request->input('vehicle_number', '')) ?? '');
        $request->merge(['vehicle_number' => $normalizedPlate]);

        $validated = $request->validate([
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'vehicle_number' => ['required', 'string', 'max:25', 'regex:/^[A-Z0-9-]{4,20}$/'],
            'vehicle_type' => ['nullable', Rule::in(['two_wheeler', 'car', 'ev', 'bicycle', 'commercial'])],
            'driver_type' => ['nullable', Rule::in(['resident', 'visitor', 'delivery', 'cab'])],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $registeredVehicle = Vehicle::query()->where('vehicle_number', $validated['vehicle_number'])->where('is_active', true)->first();

        $log = VehicleGateLog::create([
            'society_id' => $society->id,
            'gate_id' => $validated['gate_id'] ?? null,
            'flat_id' => $registeredVehicle?->flat_id ?? ($validated['flat_id'] ?? null),
            'vehicle_id' => $registeredVehicle?->id,
            'vehicle_number' => $validated['vehicle_number'],
            'vehicle_type' => $registeredVehicle?->vehicle_type ?? ($validated['vehicle_type'] ?? 'car'),
            'driver_type' => $registeredVehicle !== null ? 'resident' : ($validated['driver_type'] ?? 'visitor'),
            'status' => 'inside',
            'entered_at' => now(),
            'logged_by_user_id' => $request->user()?->id,
            'notes' => $validated['notes'] ?? null,
        ]);

        return ApiResponse::created($log->load(['gate:id,name,code', 'flat:id,flat_number', 'vehicle:id,vehicle_number,parking_slot']), 'Vehicle entry logged.');
    }

    public function exit(VehicleGateLog $log): JsonResponse
    {
        if ($log->status === 'exited') {
            return ApiResponse::error('Vehicle has already exited.', 422, 'VEHICLE_ALREADY_EXITED');
        }

        $log->update([
            'status' => 'exited',
            'exited_at' => now(),
        ]);

        return ApiResponse::success($log->fresh(['gate:id,name,code', 'flat:id,flat_number']), 'Vehicle exit recorded.');
    }
}
