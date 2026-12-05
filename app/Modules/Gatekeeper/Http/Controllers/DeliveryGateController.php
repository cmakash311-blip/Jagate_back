<?php

namespace App\Modules\Gatekeeper\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gatekeeper\Models\Delivery;
use App\Modules\Integrations\Services\NotificationDispatcherService;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryGateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));

        $query = Delivery::query()
            ->with(['flat:id,flat_number,building_id', 'flat.building:id,name,code', 'gate:id,name,code'])
            ->orderByDesc('id');

        if (! $user->hasSocietyPermission($society->id, 'society.deliveries.manage')) {
            $flatIds = Resident::resolveActiveFlatIdsForUser($user);
            $query->whereIn('flat_id', $flatIds ?: [-1]);
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'courier_company' => ['required', 'string', 'max:100'],
            'tracking_reference' => ['nullable', 'string', 'max:80'],
            'delivery_agent_name' => ['required', 'string', 'max:120'],
            'delivery_agent_phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'package_type' => ['required', Rule::in(['parcel', 'food', 'grocery', 'medicine', 'document', 'other'])],
            'leave_at_gate' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $delivery = Delivery::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'gate_id' => $validated['gate_id'] ?? null,
            'logged_by_user_id' => $request->user()?->id,
            'courier_company' => $validated['courier_company'],
            'tracking_reference' => $validated['tracking_reference'] ?? null,
            'delivery_agent_name' => $validated['delivery_agent_name'],
            'delivery_agent_phone' => isset($validated['delivery_agent_phone'])
                ? IndianFormats::normalizeMobile($validated['delivery_agent_phone'])
                : null,
            'package_type' => $validated['package_type'],
            'status' => ($validated['leave_at_gate'] ?? true) ? 'at_gate' : 'delivered_to_flat',
            'leave_at_gate' => (bool) ($validated['leave_at_gate'] ?? true),
            'received_at' => now(),
            'notes' => $validated['notes'] ?? null,
        ]);

        $delivery->load(['flat.building:id,name,code', 'gate:id,name,code']);

        app(NotificationDispatcherService::class)->notifyFlatResidents(
            $society,
            (int) $delivery->flat_id,
            'delivery_arrival',
            "Parcel from {$delivery->courier_company} at gate",
            "Flat {$delivery->flat?->flat_number} • {$delivery->package_type} by {$delivery->delivery_agent_name}.",
            ['delivery_id' => $delivery->id, 'status' => $delivery->status],
        );

        return ApiResponse::created($delivery, 'Delivery logged.');
    }

    public function collect(Request $request, Delivery $delivery): JsonResponse
    {
        if (in_array($delivery->status, ['collected_at_gate', 'returned'], true)) {
            return ApiResponse::error('Delivery has already been closed.', 422, 'DELIVERY_ALREADY_CLOSED');
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['collected_at_gate', 'delivered_to_flat', 'returned'])],
            'collected_by_name' => ['nullable', 'string', 'max:120'],
        ]);

        $delivery->update([
            'status' => $validated['status'] ?? 'collected_at_gate',
            'collected_at' => now(),
            'collected_by_name' => ! empty($validated['collected_by_name'])
                ? $validated['collected_by_name']
                : ($request->user()?->name ?: 'Resident / Gate Desk'),
        ]);

        return ApiResponse::success($delivery->fresh(['flat.building:id,name,code']), 'Delivery status updated.');
    }
}
