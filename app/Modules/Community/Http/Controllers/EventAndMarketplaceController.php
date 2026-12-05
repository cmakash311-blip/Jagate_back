<?php

namespace App\Modules\Community\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Community\Models\EventExpense;
use App\Modules\Community\Models\EventRsvp;
use App\Modules\Community\Models\LocalServiceProvider;
use App\Modules\Community\Models\MarketplaceListing;
use App\Modules\Community\Models\SocietyEvent;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EventAndMarketplaceController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $query = SocietyEvent::query()
            ->with(['organizer:id,name', 'expenses'])
            ->orderBy('starts_at');

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['events' => $query->limit(50)->get()]);
    }

    public function storeEvent(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'category' => ['required', Rule::in(['cultural', 'festival', 'sports', 'agm_meeting', 'wellness', 'kids', 'other'])],
            'description' => ['nullable', 'string', 'max:3000'],
            'venue' => ['nullable', 'string', 'max:180'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'entry_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'max_attendees' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $event = SocietyEvent::create([
            'society_id' => $society->id,
            'organizer_user_id' => $request->user()?->id,
            'title' => trim($validated['title']),
            'category' => $validated['category'],
            'description' => $validated['description'] ?? null,
            'venue' => $validated['venue'] ?? null,
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'] ?? null,
            'budget_paise' => Money::toPaise((string) ($validated['budget'] ?? '0')),
            'entry_fee_paise' => Money::toPaise((string) ($validated['entry_fee'] ?? '0')),
            'max_attendees' => $validated['max_attendees'] ?? null,
            'status' => 'upcoming',
        ]);

        return ApiResponse::created($event->load('organizer:id,name'), 'Society event created.');
    }

    public function rsvpEvent(Request $request, SocietyEvent $event): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (in_array($event->status, ['cancelled', 'completed'], true)) {
            return ApiResponse::error('RSVPs are closed for this event.', 422, 'EVENT_CLOSED');
        }

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'guests_count' => ['nullable', 'integer', 'min:1', 'max:20'],
            'response' => ['required', Rule::in(['going', 'maybe', 'not_going'])],
        ]);

        $guests = (int) ($validated['guests_count'] ?? 1);
        $userId = $request->user()?->id;

        $result = DB::transaction(function () use ($society, $event, $userId, $validated, $guests): JsonResponse|EventRsvp {
            $lockedEvent = SocietyEvent::query()->lockForUpdate()->findOrFail($event->id);

            $existing = EventRsvp::query()
                ->where('society_event_id', $lockedEvent->id)
                ->where('user_id', $userId)
                ->first();

            $currentGoingGuests = (int) EventRsvp::query()
                ->where('society_event_id', $lockedEvent->id)
                ->where('response', 'going')
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->sum('guests_count');

            $newTotalGoing = $validated['response'] === 'going'
                ? $currentGoingGuests + $guests
                : $currentGoingGuests;

            if ($lockedEvent->max_attendees !== null && $newTotalGoing > $lockedEvent->max_attendees) {
                return ApiResponse::error('Event attendee capacity reached.', 422, 'EVENT_FULL');
            }

            if ($existing !== null) {
                $existing->update([
                    'flat_id' => $validated['flat_id'] ?? $existing->flat_id,
                    'guests_count' => $guests,
                    'response' => $validated['response'],
                ]);
                $rsvp = $existing->fresh();
            } else {
                $rsvp = EventRsvp::create([
                    'society_id' => $society->id,
                    'society_event_id' => $lockedEvent->id,
                    'user_id' => $userId,
                    'flat_id' => $validated['flat_id'] ?? null,
                    'guests_count' => $guests,
                    'response' => $validated['response'],
                ]);
            }

            $lockedEvent->update(['rsvp_count' => $newTotalGoing]);

            return $rsvp;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return ApiResponse::success([
            'rsvp' => $result,
            'rsvp_count' => $event->fresh()->rsvp_count,
        ], 'Event RSVP recorded.');
    }

    public function recordEventExpense(Request $request, SocietyEvent $event): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:100000000'],
            'spent_on' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:300'],
        ]);

        $amountPaise = Money::toPaise((string) $validated['amount']);

        $expense = DB::transaction(function () use ($request, $society, $event, $validated, $amountPaise): EventExpense {
            $locked = SocietyEvent::query()->lockForUpdate()->findOrFail($event->id);
            $exp = EventExpense::create([
                'society_id' => $society->id,
                'society_event_id' => $locked->id,
                'title' => trim($validated['title']),
                'amount_paise' => $amountPaise,
                'spent_on' => $validated['spent_on'],
                'recorded_by_user_id' => $request->user()?->id,
                'notes' => $validated['notes'] ?? null,
            ]);

            $locked->update([
                'actual_expense_paise' => $locked->actual_expense_paise + $amountPaise,
            ]);

            return $exp;
        });

        return ApiResponse::created([
            'expense' => $expense,
            'event' => $event->fresh(),
        ], 'Event expense recorded.');
    }

    public function listings(Request $request): JsonResponse
    {
        $query = MarketplaceListing::query()
            ->with(['seller:id,name', 'flat:id,flat_number'])
            ->where('status', '!=', 'removed')
            ->orderByDesc('id');

        if ($request->filled('listing_type')) {
            $query->where('listing_type', (string) $request->input('listing_type'));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        return ApiResponse::success(['listings' => $query->limit(60)->get()]);
    }

    public function storeListing(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $user = $request->user();

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'listing_type' => ['required', Rule::in(['sell', 'buy', 'rent', 'giveaway', 'carpool'])],
            'category' => ['required', Rule::in(['furniture', 'electronics', 'vehicles', 'kids', 'books', 'appliances', 'real_estate', 'other'])],
            'title' => ['required', 'string', 'max:180'],
            'description' => ['required', 'string', 'max:3000'],
            'price' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'is_negotiable' => ['sometimes', 'boolean'],
        ]);

        $listing = MarketplaceListing::create([
            'society_id' => $society->id,
            'seller_user_id' => $user?->id,
            'flat_id' => $validated['flat_id'] ?? null,
            'listing_type' => $validated['listing_type'],
            'category' => $validated['category'],
            'title' => trim($validated['title']),
            'description' => trim($validated['description']),
            'price_paise' => Money::toPaise((string) ($validated['price'] ?? '0')),
            'is_negotiable' => (bool) ($validated['is_negotiable'] ?? true),
            'contact_phone_masked' => IndianFormats::maskPhone($user?->phone),
            'status' => 'active',
        ]);

        return ApiResponse::created($listing->load(['seller:id,name', 'flat:id,flat_number']), 'Marketplace listing published.');
    }

    public function updateListingStatus(Request $request, MarketplaceListing $listing): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $user = $request->user();
        $isModerator = $user?->hasSocietyPermission($society->id, 'society.notices.manage') ?? false;

        if (! $isModerator && $listing->seller_user_id !== $user?->id) {
            return ApiResponse::error('Only the seller or a moderator can update this listing.', 403, 'FORBIDDEN_LISTING_ACTION');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['active', 'sold', 'removed'])],
        ]);

        $listing->update([
            'status' => $validated['status'],
            'moderated_by_user_id' => $isModerator ? $user?->id : $listing->moderated_by_user_id,
        ]);

        return ApiResponse::success($listing->fresh(['seller:id,name', 'flat:id,flat_number']), 'Listing updated.');
    }

    public function serviceProviders(Request $request): JsonResponse
    {
        $query = LocalServiceProvider::query()
            ->where('is_active', true)
            ->orderByDesc('is_verified_by_society')
            ->orderBy('name');

        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }

        return ApiResponse::success(['providers' => $query->limit(100)->get()]);
    }

    public function storeServiceProvider(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(['plumber', 'electrician', 'carpenter', 'pest_control', 'ac_repair', 'tuition', 'laundry', 'courier', 'physician', 'other'])],
            'phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'description' => ['nullable', 'string', 'max:400'],
        ]);

        $isManager = $request->user()?->hasSocietyPermission($society->id, 'society.notices.manage') ?? false;

        $provider = LocalServiceProvider::create([
            'society_id' => $society->id,
            'name' => trim($validated['name']),
            'category' => $validated['category'],
            'phone' => IndianFormats::normalizeMobile($validated['phone']),
            'description' => $validated['description'] ?? null,
            'is_verified_by_society' => $isManager,
            'is_active' => true,
            'added_by_user_id' => $request->user()?->id,
        ]);

        return ApiResponse::created($provider, 'Local service provider added.');
    }

    public function verifyServiceProvider(Request $request, LocalServiceProvider $provider): JsonResponse
    {
        $validated = $request->validate([
            'is_verified_by_society' => ['required', 'boolean'],
        ]);

        $provider->update(['is_verified_by_society' => (bool) $validated['is_verified_by_society']]);

        return ApiResponse::success($provider->fresh(), 'Service provider verification updated.');
    }
}
