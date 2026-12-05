<?php

namespace App\Modules\Operations\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Operations\Models\Facility;
use App\Modules\Operations\Models\FacilityBooking;
use App\Modules\Platform\Models\Society;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FacilityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Facility::query()->orderBy('name');

        if ($request->filled('facility_type')) {
            $query->where('facility_type', (string) $request->input('facility_type'));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return ApiResponse::success(['facilities' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'facility_type' => ['required', Rule::in(['clubhouse', 'banquet_hall', 'gym', 'swimming_pool', 'tennis_court', 'badminton_court', 'guest_room', 'theatre', 'other'])],
            'location' => ['nullable', 'string', 'max:150'],
            'capacity' => ['required', 'integer', 'min:1', 'max:2000'],
            'booking_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'security_deposit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'requires_approval' => ['sometimes', 'boolean'],
            'open_time' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'close_time' => ['sometimes', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'rules' => ['nullable', 'string', 'max:2000'],
        ]);

        $openTime = $validated['open_time'] ?? '06:00';
        $closeTime = $validated['close_time'] ?? '22:00';
        if ($closeTime <= $openTime) {
            return ApiResponse::error('close_time must be after open_time.', 422, 'INVALID_OPERATING_HOURS');
        }

        $facility = Facility::create([
            'society_id' => $society->id,
            'name' => trim($validated['name']),
            'facility_type' => $validated['facility_type'],
            'location' => $validated['location'] ?? null,
            'capacity' => (int) $validated['capacity'],
            'booking_fee_paise' => Money::toPaise((string) ($validated['booking_fee'] ?? '0')),
            'security_deposit_paise' => Money::toPaise((string) ($validated['security_deposit'] ?? '0')),
            'requires_approval' => (bool) ($validated['requires_approval'] ?? true),
            'open_time' => $openTime,
            'close_time' => $closeTime,
            'rules' => $validated['rules'] ?? null,
            'is_active' => true,
        ]);

        return ApiResponse::created($facility, 'Facility created.');
    }

    public function bookings(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $canManageAll = $request->user()?->hasSocietyPermission($society->id, 'society.facilities.manage') ?? false;

        $query = FacilityBooking::query()
            ->with([
                'facility:id,name,facility_type,booking_fee_paise',
                'flat:id,flat_number',
                'bookedBy:id,name',
            ])
            ->orderByDesc('booking_date')
            ->orderByDesc('id');

        if (! $canManageAll) {
            $query->where('booked_by_user_id', $request->user()?->id);
        }

        if ($request->filled('facility_id')) {
            $query->where('facility_id', (int) $request->input('facility_id'));
        }
        if ($request->filled('booking_date')) {
            $query->whereDate('booking_date', (string) $request->input('booking_date'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['bookings' => $query->limit(100)->get()]);
    }

    public function book(Request $request, Facility $facility): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $user = $request->user();
        $canManageAll = $user?->hasSocietyPermission($society->id, 'society.facilities.manage') ?? false;

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'booking_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'guests_count' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'purpose' => ['nullable', 'string', 'max:300'],
        ]);

        if ($validated['end_time'] <= $validated['start_time']) {
            return ApiResponse::error('end_time must be strictly after start_time.', 422, 'INVALID_TIME_RANGE');
        }

        if ($validated['start_time'] < $facility->open_time || $validated['end_time'] > $facility->close_time) {
            return ApiResponse::error('Requested slot is outside facility operating hours.', 422, 'OUTSIDE_OPERATING_HOURS');
        }

        $guestsCount = (int) ($validated['guests_count'] ?? 1);
        if ($guestsCount > $facility->capacity) {
            return ApiResponse::error('Guests count exceeds facility capacity.', 422, 'CAPACITY_EXCEEDED');
        }

        $flatId = $validated['flat_id'] ?? null;
        if (! $canManageAll && $flatId !== null) {
            $ownsFlat = Resident::query()
                ->where('flat_id', $flatId)
                ->where('account_status', 'active')
                ->where(function ($q) use ($user): void {
                    $q->where('user_id', $user?->id);
                    if ($user?->phone) {
                        $q->orWhere('mobile', $user->phone);
                    }
                })
                ->exists();

            if (! $ownsFlat) {
                return ApiResponse::error('You can only book facilities for your own flat.', 403, 'FLAT_ACCESS_DENIED');
            }
        }

        $result = DB::transaction(function () use ($user, $society, $facility, $validated, $flatId, $guestsCount): JsonResponse|FacilityBooking {
            $lockedFacility = Facility::query()->lockForUpdate()->findOrFail($facility->id);

            if (! $lockedFacility->is_active) {
                return ApiResponse::error('Facility is currently inactive.', 422, 'FACILITY_INACTIVE');
            }

            $conflict = FacilityBooking::query()
                ->where('facility_id', $lockedFacility->id)
                ->whereDate('booking_date', $validated['booking_date'])
                ->whereIn('status', ['pending', 'confirmed'])
                ->where('start_time', '<', $validated['end_time'])
                ->where('end_time', '>', $validated['start_time'])
                ->exists();

            if ($conflict) {
                return ApiResponse::error('Selected time slot overlaps an existing booking.', 422, 'BOOKING_CONFLICT');
            }

            $seq = FacilityBooking::query()->count() + 1;
            $code = sprintf('FAC-%s-%04d', strtoupper($society->code), $seq);

            return FacilityBooking::create([
                'society_id' => $society->id,
                'facility_id' => $lockedFacility->id,
                'flat_id' => $flatId,
                'booked_by_user_id' => $user?->id,
                'booking_code' => $code,
                'booking_date' => $validated['booking_date'],
                'start_time' => $validated['start_time'],
                'end_time' => $validated['end_time'],
                'guests_count' => $guestsCount,
                'fee_paise' => $lockedFacility->booking_fee_paise,
                'purpose' => $validated['purpose'] ?? null,
                'status' => $lockedFacility->requires_approval ? 'pending' : 'confirmed',
            ]);
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::created(
            $result->load(['facility:id,name,facility_type', 'flat:id,flat_number']),
            'Facility booking submitted.'
        );
    }

    public function reviewBooking(Request $request, FacilityBooking $booking): JsonResponse
    {
        if (! in_array($booking->status, ['pending'], true)) {
            return ApiResponse::error('Only pending bookings can be reviewed.', 422, 'INVALID_BOOKING_STATE');
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['confirmed', 'rejected'])],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);

        $result = DB::transaction(function () use ($request, $booking, $validated): JsonResponse|FacilityBooking {
            $locked = FacilityBooking::query()->lockForUpdate()->findOrFail($booking->id);

            if ($validated['decision'] === 'confirmed') {
                $conflict = FacilityBooking::query()
                    ->where('id', '!=', $locked->id)
                    ->where('facility_id', $locked->facility_id)
                    ->whereDate('booking_date', $locked->booking_date->toDateString())
                    ->where('status', 'confirmed')
                    ->where('start_time', '<', $locked->end_time)
                    ->where('end_time', '>', $locked->start_time)
                    ->exists();

                if ($conflict) {
                    return ApiResponse::error('Another confirmed booking overlaps this slot.', 422, 'BOOKING_CONFLICT');
                }
            }

            $locked->update([
                'status' => $validated['decision'],
                'reviewed_by_user_id' => $request->user()?->id,
                'reviewed_at' => now(),
                'review_remarks' => $validated['remarks'] ?? null,
            ]);

            return $locked->fresh(['facility:id,name,facility_type', 'flat:id,flat_number', 'bookedBy:id,name']);
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success($result, 'Facility booking updated.');
    }

    public function cancelBooking(Request $request, FacilityBooking $booking): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $canManageAll = $request->user()?->hasSocietyPermission($society->id, 'society.facilities.manage') ?? false;

        if (! $canManageAll && $booking->booked_by_user_id !== $request->user()?->id) {
            return ApiResponse::error('You can only cancel your own booking.', 403, 'FORBIDDEN_CANCEL');
        }

        if (! in_array($booking->status, ['pending', 'confirmed'], true)) {
            return ApiResponse::error('Booking cannot be cancelled in its current status.', 422, 'INVALID_BOOKING_STATE');
        }

        $booking->update(['status' => 'cancelled']);

        return ApiResponse::success($booking->fresh(['facility:id,name,facility_type']), 'Booking cancelled.');
    }
}
