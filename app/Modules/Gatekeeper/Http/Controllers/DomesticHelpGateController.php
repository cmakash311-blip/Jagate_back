<?php

namespace App\Modules\Gatekeeper\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Modules\Gatekeeper\Models\DomesticWorker;
use App\Modules\Gatekeeper\Models\DomesticWorkerAttendance;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DomesticHelpGateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DomesticWorker::query()->orderBy('name');

        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $openWorkerIds = DomesticWorkerAttendance::query()
            ->where('status', 'inside')
            ->pluck('domestic_worker_id')
            ->flip();

        $workers = $query->get()->map(function (DomesticWorker $worker) use ($openWorkerIds) {
            $item = $worker->toArray();
            $item['is_inside'] = $openWorkerIds->has($worker->id);

            return $item;
        });

        return ApiResponse::success(['domestic_workers' => $workers]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'category' => ['required', Rule::in(['maid', 'cook', 'driver', 'nanny', 'gardener', 'milkman', 'cleaner', 'other'])],
            'assigned_flat_ids' => ['nullable', 'array'],
            'assigned_flat_ids.*' => ['integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
        ]);

        $worker = DomesticWorker::create([
            'society_id' => $society->id,
            'name' => $validated['name'],
            'phone' => IndianFormats::normalizeMobile($validated['phone']),
            'category' => $validated['category'],
            'pass_code' => 'DH'.str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT),
            'qr_token' => Str::random(32),
            'assigned_flat_ids' => $validated['assigned_flat_ids'] ?? [],
            'is_active' => true,
        ]);

        return ApiResponse::created($worker, 'Domestic worker registered.');
    }

    public function checkIn(Request $request, DomesticWorker $worker): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $worker->is_active) {
            return ApiResponse::error('Domestic worker pass is inactive.', 422, 'WORKER_INACTIVE');
        }

        $validated = $request->validate([
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
        ]);

        $openAttendance = DomesticWorkerAttendance::query()
            ->where('domestic_worker_id', $worker->id)
            ->where('status', 'inside')
            ->first();

        if ($openAttendance !== null) {
            return ApiResponse::error('Domestic worker is already checked in.', 422, 'ALREADY_CHECKED_IN');
        }

        $attendance = DomesticWorkerAttendance::create([
            'society_id' => $society->id,
            'domestic_worker_id' => $worker->id,
            'flat_id' => $validated['flat_id'] ?? null,
            'gate_id' => $validated['gate_id'] ?? null,
            'guard_user_id' => $request->user()?->id,
            'checked_in_at' => now(),
            'status' => 'inside',
        ]);

        return ApiResponse::created($attendance->load('worker:id,name,category,pass_code'), 'Domestic worker checked in.');
    }

    public function checkOut(Request $request, DomesticWorker $worker): JsonResponse
    {
        $openAttendance = DomesticWorkerAttendance::query()
            ->where('domestic_worker_id', $worker->id)
            ->where('status', 'inside')
            ->latest('id')
            ->first();

        if ($openAttendance === null) {
            return ApiResponse::error('No open gate check-in found for this worker.', 422, 'NOT_CHECKED_IN');
        }

        $openAttendance->update([
            'checked_out_at' => now(),
            'status' => 'exited',
        ]);

        return ApiResponse::success($openAttendance->fresh('worker:id,name,category,pass_code'), 'Domestic worker checked out.');
    }

    public function attendance(Request $request): JsonResponse
    {
        $query = DomesticWorkerAttendance::query()
            ->with(['worker:id,name,category,pass_code', 'flat:id,flat_number', 'gate:id,name,code'])
            ->orderByDesc('id');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['attendances' => $query->limit(100)->get()]);
    }

    public function toggleStatus(Request $request, DomesticWorker $worker): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $worker->update(['is_active' => (bool) $validated['is_active']]);

        return ApiResponse::success($worker->fresh(), 'Domestic worker status updated.');
    }
}
