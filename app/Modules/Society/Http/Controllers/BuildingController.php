<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Building;
use App\Modules\Society\Models\Floor;
use App\Modules\Society\Models\Wing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BuildingController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Building::query()
            ->with(['wings', 'floors' => fn ($q) => $q->orderBy('floor_number')])
            ->withCount('flats')
            ->orderBy('name');

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return ApiResponse::success(['buildings' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'required',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('buildings', 'code')->where('society_id', $society->id),
            ],
            'type' => ['required', Rule::in(['building', 'tower', 'block', 'phase'])],
            'total_floors' => ['required', 'integer', 'min:1', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'auto_create_floors' => ['boolean'],
        ]);

        $building = DB::transaction(function () use ($validated, $society): Building {
            $building = Building::create([
                'society_id' => $society->id,
                'name' => $validated['name'],
                'code' => strtoupper($validated['code']),
                'type' => $validated['type'],
                'total_floors' => $validated['total_floors'],
                'description' => $validated['description'] ?? null,
                'is_active' => true,
            ]);

            if ($validated['auto_create_floors'] ?? true) {
                for ($i = 1; $i <= $validated['total_floors']; $i++) {
                    Floor::create([
                        'society_id' => $society->id,
                        'building_id' => $building->id,
                        'floor_number' => $i,
                        'label' => "Floor {$i}",
                        'is_active' => true,
                    ]);
                }
            }

            return $building;
        });

        $this->auditLogger->log('building.created', 'buildings', $request->user()?->id, $society->id, Building::class, $building->id, null, $building->toArray(), $request);

        return ApiResponse::created($building->load(['wings', 'floors']), 'Building created.');
    }

    public function update(Request $request, Building $building): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'code' => [
                'sometimes',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('buildings', 'code')->where('society_id', $society->id)->ignore($building->id),
            ],
            'type' => ['sometimes', Rule::in(['building', 'tower', 'block', 'phase'])],
            'total_floors' => ['sometimes', 'integer', 'min:1', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper($validated['code']);
        }

        $building->update($validated);

        return ApiResponse::success($building->fresh(['wings', 'floors']), 'Building updated.');
    }

    public function storeWing(Request $request, Building $building): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'code' => [
                'required',
                'string',
                'max:32',
                'alpha_dash',
                Rule::unique('wings', 'code')->where('building_id', $building->id),
            ],
        ]);

        $wing = Wing::create([
            'society_id' => $society->id,
            'building_id' => $building->id,
            'name' => $validated['name'],
            'code' => strtoupper($validated['code']),
            'is_active' => true,
        ]);

        return ApiResponse::created($wing, 'Wing added.');
    }

    public function storeFloor(Request $request, Building $building): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'wing_id' => ['nullable', 'integer', Rule::exists('wings', 'id')->where('building_id', $building->id)->where('society_id', $society->id)],
            'floor_number' => ['required', 'integer', 'between:-5,200'],
            'label' => ['required', 'string', 'max:60'],
        ]);

        $floor = Floor::create([
            'society_id' => $society->id,
            'building_id' => $building->id,
            'wing_id' => $validated['wing_id'] ?? null,
            'floor_number' => $validated['floor_number'],
            'label' => $validated['label'],
            'is_active' => true,
        ]);

        return ApiResponse::created($floor, 'Floor added.');
    }
}
