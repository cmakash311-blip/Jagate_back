<?php

namespace App\Modules\Gatekeeper\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gatekeeper\Models\Gate;
use App\Modules\Gatekeeper\Models\GuardShift;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Flat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GateController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $gates = Gate::query()->orderBy('name')->get();

        return ApiResponse::success(['gates' => $gates]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'code' => [
                'required',
                'string',
                'max:24',
                'alpha_dash',
                Rule::unique('gates', 'code')->where('society_id', $society->id),
            ],
            'gate_type' => ['required', Rule::in(['main', 'service', 'pedestrian', 'vehicle'])],
        ]);

        $gate = Gate::create([
            'society_id' => $society->id,
            'name' => $validated['name'],
            'code' => strtoupper($validated['code']),
            'gate_type' => $validated['gate_type'],
            'is_active' => true,
        ]);

        $this->auditLogger->log('gate.created', 'gates', $request->user()?->id, $society->id, Gate::class, $gate->id, null, $gate->toArray(), $request);

        return ApiResponse::created($gate, 'Gate created.');
    }

    /**
     * Privacy-preserving flat directory for gate guards: excludes emails, mobile numbers, and financials.
     */
    public function flatLookup(Request $request): JsonResponse
    {
        $query = Flat::query()
            ->with([
                'building:id,name,code',
                'wing:id,name,code',
                'residents' => fn ($q) => $q->where('account_status', 'active')
                    ->orderByDesc('is_primary_contact')
                    ->select('id', 'flat_id', 'name', 'resident_type'),
            ])
            ->where('flat_status', 'active')
            ->orderBy('flat_number');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where('flat_number', 'like', "%{$search}%");
        }

        $flats = $query->limit(100)->get()->map(fn (Flat $flat) => [
            'id' => $flat->id,
            'flat_number' => $flat->flat_number,
            'building_name' => $flat->building?->name,
            'building_code' => $flat->building?->code,
            'wing_code' => $flat->wing?->code,
            'occupancy_status' => $flat->occupancy_status,
            'occupant_display_name' => $flat->residents->first()?->name,
        ])->values();

        return ApiResponse::success(['flats' => $flats]);
    }

    public function shifts(Request $request): JsonResponse
    {
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));
        $query = GuardShift::query()
            ->with(['gate:id,name,code', 'guardUser:id,name'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function startShift(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'shift_name' => ['required', Rule::in(['morning', 'evening', 'night'])],
        ]);

        $existingActive = GuardShift::query()
            ->where('guard_user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if ($existingActive !== null) {
            return ApiResponse::error('You already have an active guard shift.', 422, 'SHIFT_ALREADY_ACTIVE');
        }

        $shift = GuardShift::create([
            'society_id' => $society->id,
            'gate_id' => $validated['gate_id'] ?? null,
            'guard_user_id' => $user->id,
            'shift_date' => now()->toDateString(),
            'shift_name' => $validated['shift_name'],
            'started_at' => now(),
            'status' => 'active',
        ]);

        return ApiResponse::created($shift->load(['gate:id,name,code', 'guardUser:id,name']), 'Guard shift started.');
    }

    public function endShift(Request $request, GuardShift $shift): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ((int) $shift->guard_user_id !== (int) $user->id && ! $user->hasSocietyPermission($society->id, 'society.staff.manage')) {
            return ApiResponse::error('You can only close your own shift.', 403, 'SHIFT_CLOSE_FORBIDDEN');
        }

        if ($shift->status === 'completed') {
            return ApiResponse::error('Shift is already completed.', 422, 'SHIFT_ALREADY_CLOSED');
        }

        $validated = $request->validate([
            'handover_notes' => ['nullable', 'string', 'max:1000'],
            'incidents_count' => ['nullable', 'integer', 'min:0', 'max:500'],
        ]);

        $shift->update([
            'ended_at' => now(),
            'status' => 'completed',
            'handover_notes' => $validated['handover_notes'] ?? null,
            'incidents_count' => $validated['incidents_count'] ?? $shift->incidents_count,
        ]);

        return ApiResponse::success($shift->fresh(['gate:id,name,code', 'guardUser:id,name']), 'Guard shift closed.');
    }
}
