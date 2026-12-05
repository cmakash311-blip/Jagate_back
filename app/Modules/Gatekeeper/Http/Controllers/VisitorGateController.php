<?php

namespace App\Modules\Gatekeeper\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Core\Support\IndianFormats;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Gatekeeper\Models\Visitor;
use App\Modules\Gatekeeper\Models\VisitorApproval;
use App\Modules\Gatekeeper\Models\VisitorEntry;
use App\Modules\Gatekeeper\Models\VisitorPass;
use App\Modules\Integrations\Services\NotificationDispatcherService;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class VisitorGateController extends Controller
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly SubscriptionLimitService $limitService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $perPage = min(100, max(5, (int) $request->integer('per_page', 20)));

        $query = VisitorEntry::query()
            ->with([
                'visitor:id,name,phone,visitor_type,company_name,is_blacklisted',
                'flat:id,flat_number,building_id',
                'flat.building:id,name,code',
                'gate:id,name,code',
            ])
            ->orderByDesc('id');

        $isGateOrAdmin = $user->hasSocietyPermission($society->id, 'society.visitors.checkin')
            || $user->hasSocietyPermission($society->id, 'society.visitors.manage')
            || $user->hasSocietyPermission($society->id, 'society.reports.view');

        if (! $isGateOrAdmin) {
            $flatIds = $this->resolveUserFlatIds($user);
            $query->whereIn('flat_id', $flatIds ?: [-1]);
        } elseif ($request->filled('flat_id')) {
            $query->where('flat_id', $request->integer('flat_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('approval_status')) {
            $query->where('approval_status', (string) $request->input('approval_status'));
        }
        if ($request->filled('date')) {
            $query->whereDate('created_at', (string) $request->input('date'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function directory(Request $request): JsonResponse
    {
        $query = Visitor::query()->orderByDesc('updated_at');

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return ApiResponse::success(['visitors' => $query->limit(50)->get()]);
    }

    public function overstays(Request $request): JsonResponse
    {
        $cutoffHours = max(1, (int) $request->integer('hours', 8));
        $cutoff = now()->subHours($cutoffHours);

        $entries = VisitorEntry::query()
            ->with(['visitor:id,name,phone,visitor_type', 'flat.building:id,name,code'])
            ->where('status', 'inside')
            ->where('entered_at', '<=', $cutoff)
            ->orderBy('entered_at')
            ->get();

        return ApiResponse::success(['overstay_entries' => $entries]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'flat_id' => ['required_without_all:pass_code,qr_token', 'nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'name' => ['required_without_all:pass_code,qr_token', 'nullable', 'string', 'max:150'],
            'phone' => ['required_without_all:pass_code,qr_token', 'nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'visitor_type' => ['nullable', Rule::in(['guest', 'delivery', 'cab', 'service', 'vendor', 'other'])],
            'company_name' => ['nullable', 'string', 'max:120'],
            'purpose' => ['nullable', 'string', 'max:200'],
            'vehicle_number' => ['nullable', 'string', 'max:25'],
            'guest_count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'pass_code' => ['nullable', 'string', 'max:12'],
            'qr_token' => ['nullable', 'string', 'max:64'],
            'client_offline_id' => ['nullable', 'string', 'max:80'],
            'entered_at' => ['nullable', 'date'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        if (! empty($validated['client_offline_id'])) {
            $duplicate = VisitorEntry::query()->where('client_offline_id', $validated['client_offline_id'])->first();
            if ($duplicate !== null) {
                return ApiResponse::success($duplicate->load(['visitor', 'flat.building']), 'Offline visitor entry already synced.');
            }
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            if (! $this->limitService->canStoreBytes($society, (int) ($file->getSize() ?? 0))) {
                return ApiResponse::error('Society storage quota exceeded.', 422, 'STORAGE_LIMIT_EXCEEDED');
            }
            try {
                $photoPath = $this->fileStorage->storeSocietyFile($file, $society->id, 'visitors', 'private');
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422, 'INVALID_FILE');
            }
        }

        try {
            $entry = $this->createEntryTransaction($society, $user, $validated, $photoPath);
        } catch (\RuntimeException $e) {
            $code = $e->getMessage();

            return ApiResponse::error(match ($code) {
                'VISITOR_BLACKLISTED' => 'Visitor is blacklisted by society security.',
                'PASS_INVALID_OR_EXPIRED' => 'Visitor pass or QR code is invalid, expired, or already used.',
                default => $code,
            }, 422, $code);
        }

        $this->auditLogger->log(
            'visitor.checked_in',
            'visitors',
            $user->id,
            $society->id,
            VisitorEntry::class,
            $entry->id,
            null,
            ['flat_id' => $entry->flat_id, 'entry_mode' => $entry->entry_mode, 'status' => $entry->status],
            $request
        );

        $entry->load(['visitor:id,name,phone,visitor_type', 'flat.building:id,name,code', 'gate:id,name,code']);

        app(NotificationDispatcherService::class)->notifyFlatResidents(
            $society,
            (int) $entry->flat_id,
            'visitor_arrival',
            $entry->status === 'inside'
                ? "Pre-approved visitor entered: {$entry->visitor?->name}"
                : "Visitor waiting at gate: {$entry->visitor?->name}",
            "Flat {$entry->flat?->flat_number} • {$entry->visitor_type} ("
                .($entry->status === 'inside' ? 'Checked in via pass' : 'Tap to approve or reject in Visitors').')',
            ['visitor_entry_id' => $entry->id, 'status' => $entry->status],
        );

        return ApiResponse::created(
            $entry,
            $entry->status === 'inside' ? 'Pre-approved visitor checked in.' : 'Visitor logged and awaiting resident approval.'
        );
    }

    public function offlineSync(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'entries' => ['required', 'array', 'min:1', 'max:100'],
            'entries.*.client_offline_id' => ['required', 'string', 'max:80'],
            'entries.*.flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'entries.*.name' => ['required', 'string', 'max:150'],
            'entries.*.phone' => ['required', 'regex:'.IndianFormats::MOBILE_REGEX],
            'entries.*.visitor_type' => ['nullable', Rule::in(['guest', 'delivery', 'cab', 'service', 'vendor', 'other'])],
            'entries.*.entered_at' => ['required', 'date'],
        ]);

        $synced = [];
        $skipped = [];

        foreach ($validated['entries'] as $item) {
            $existing = VisitorEntry::query()->where('client_offline_id', $item['client_offline_id'])->first();
            if ($existing !== null) {
                $skipped[] = $item['client_offline_id'];

                continue;
            }

            $item['entry_mode'] = 'offline_sync';
            $entry = $this->createEntryTransaction($society, $user, $item, null, true);
            $synced[] = $entry->id;
        }

        return ApiResponse::success([
            'synced_count' => count($synced),
            'skipped_duplicates' => count($skipped),
            'synced_entry_ids' => $synced,
        ], 'Offline gate entries synchronized.');
    }

    public function approve(Request $request, VisitorEntry $entry): JsonResponse
    {
        return $this->decideApproval($request, $entry, 'approved');
    }

    public function reject(Request $request, VisitorEntry $entry): JsonResponse
    {
        return $this->decideApproval($request, $entry, 'rejected');
    }

    public function checkOut(Request $request, VisitorEntry $entry): JsonResponse
    {
        if ($entry->status === 'exited') {
            return ApiResponse::error('Visitor has already checked out.', 422, 'ALREADY_EXITED');
        }
        if ($entry->status === 'rejected') {
            return ApiResponse::error('Rejected visitor entry cannot be checked out.', 422, 'ENTRY_REJECTED');
        }

        $entry->update([
            'status' => 'exited',
            'exited_at' => now(),
        ]);

        return ApiResponse::success($entry->fresh(['visitor', 'flat.building']), 'Visitor checked out.');
    }

    public function passes(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $query = VisitorPass::query()->with(['flat.building:id,name,code'])->orderByDesc('id');

        if (! $user->hasSocietyPermission($society->id, 'society.visitors.manage')) {
            $flatIds = $this->resolveUserFlatIds($user);
            $query->whereIn('flat_id', $flatIds ?: [-1]);
        }

        return ApiResponse::success(['passes' => $query->limit(50)->get()]);
    }

    public function storePass(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['required', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'visitor_name' => ['required', 'string', 'max:150'],
            'visitor_phone' => ['nullable', 'regex:'.IndianFormats::MOBILE_REGEX],
            'visitor_type' => ['nullable', Rule::in(['guest', 'delivery', 'cab', 'service', 'vendor', 'other'])],
            'pass_kind' => ['nullable', Rule::in(['single_use', 'recurring', 'group'])],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:50'],
            'valid_from' => ['nullable', 'date'],
            'valid_until' => ['required', 'date', 'after:now'],
        ]);

        if (! $user->hasSocietyPermission($society->id, 'society.visitors.manage')) {
            $flatIds = $this->resolveUserFlatIds($user);
            if (! in_array((int) $validated['flat_id'], $flatIds, true)) {
                return ApiResponse::error('You can only issue passes for your assigned flats.', 403, 'FLAT_ACCESS_DENIED');
            }
        }

        $pass = VisitorPass::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'],
            'created_by_user_id' => $user->id,
            'visitor_name' => $validated['visitor_name'],
            'visitor_phone' => isset($validated['visitor_phone']) ? IndianFormats::normalizeMobile($validated['visitor_phone']) : null,
            'visitor_type' => $validated['visitor_type'] ?? 'guest',
            'pass_code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'qr_token' => Str::random(32),
            'pass_kind' => $validated['pass_kind'] ?? 'single_use',
            'max_uses' => $validated['max_uses'] ?? 1,
            'used_count' => 0,
            'valid_from' => $validated['valid_from'] ?? now(),
            'valid_until' => $validated['valid_until'],
            'status' => 'active',
        ]);

        return ApiResponse::created($pass->load('flat.building:id,name,code'), 'Visitor pass created.');
    }

    public function cancelPass(Request $request, VisitorPass $pass): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $user->hasSocietyPermission($society->id, 'society.visitors.manage')) {
            $flatIds = $this->resolveUserFlatIds($user);
            if (! in_array((int) $pass->flat_id, $flatIds, true)) {
                return ApiResponse::error('You can only cancel passes for your assigned flats.', 403, 'FLAT_ACCESS_DENIED');
            }
        }

        $pass->update(['status' => 'cancelled']);

        return ApiResponse::success($pass->fresh(), 'Visitor pass cancelled.');
    }

    private function decideApproval(Request $request, VisitorEntry $entry, string $decision): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $isSupervisor = $user->hasSocietyPermission($society->id, 'society.visitors.manage');
        if (! $isSupervisor) {
            $flatIds = $this->resolveUserFlatIds($user);
            if (! in_array((int) $entry->flat_id, $flatIds, true)) {
                return ApiResponse::error('You can only decide visitor entries for your own flat.', 403, 'FLAT_ACCESS_DENIED');
            }
        }

        if ($entry->status !== 'pending_approval') {
            return ApiResponse::error('Visitor entry is no longer awaiting approval.', 422, 'INVALID_ENTRY_STATE');
        }

        $validated = $request->validate([
            'decision_channel' => ['nullable', Rule::in(['mobile_app', 'web', 'intercom', 'guard_override'])],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);

        DB::transaction(function () use ($entry, $decision, $user, $society, $validated, $isSupervisor): void {
            VisitorApproval::create([
                'society_id' => $society->id,
                'visitor_entry_id' => $entry->id,
                'user_id' => $user->id,
                'decision' => $decision,
                'decision_channel' => $validated['decision_channel'] ?? ($isSupervisor ? 'guard_override' : 'mobile_app'),
                'remarks' => $validated['remarks'] ?? null,
                'decided_at' => now(),
                'created_at' => now(),
            ]);

            if ($decision === 'approved') {
                $entry->update([
                    'approval_status' => 'approved',
                    'status' => 'inside',
                    'approved_by_user_id' => $user->id,
                    'entered_at' => $entry->entered_at ?? now(),
                ]);
            } else {
                $entry->update([
                    'approval_status' => 'rejected',
                    'status' => 'rejected',
                    'approved_by_user_id' => $user->id,
                ]);
            }
        });

        $freshEntry = $entry->fresh(['visitor', 'flat.building', 'approvals']);
        if ($entry->guard_user_id) {
            $guardUser = User::query()->find($entry->guard_user_id);
            if ($guardUser !== null) {
                app(NotificationDispatcherService::class)->notifyUser(
                    $society,
                    $guardUser,
                    'visitor_decision',
                    "Visitor {$decision}: {$freshEntry?->visitor?->name}",
                    "Flat {$freshEntry?->flat?->flat_number} resident marked visitor as {$decision}.",
                    ['visitor_entry_id' => $entry->id, 'decision' => $decision],
                );
            }
        }

        return ApiResponse::success(
            $freshEntry,
            "Visitor {$decision}."
        );
    }

    private function createEntryTransaction(
        Society $society,
        User $user,
        array $validated,
        ?string $photoPath,
        bool $isOfflineSync = false,
    ): VisitorEntry {
        return DB::transaction(function () use ($society, $user, $validated, $photoPath, $isOfflineSync): VisitorEntry {
            /** @var VisitorPass|null $pass */
            $pass = null;
            if (! empty($validated['qr_token']) || ! empty($validated['pass_code'])) {
                $passQuery = VisitorPass::query()->where('status', 'active');
                if (! empty($validated['qr_token'])) {
                    $passQuery->where('qr_token', $validated['qr_token']);
                } else {
                    $passQuery->where('pass_code', $validated['pass_code']);
                }
                $pass = $passQuery->first();

                if ($pass === null || ! $pass->isCurrentlyUsable()) {
                    throw new \RuntimeException('PASS_INVALID_OR_EXPIRED');
                }
            }

            $flatId = $pass?->flat_id ?? (int) $validated['flat_id'];
            $name = $pass?->visitor_name ?? (string) $validated['name'];
            $rawPhone = $pass?->visitor_phone ?? ($validated['phone'] ?? null);
            $normalizedPhone = $rawPhone !== null ? IndianFormats::normalizeMobile($rawPhone) : 'UNKNOWN';
            $visitorType = $pass?->visitor_type ?? ($validated['visitor_type'] ?? 'guest');
            $vehicleNumber = ! empty($validated['vehicle_number'])
                ? strtoupper(preg_replace('/\s+/', '', $validated['vehicle_number']) ?? '')
                : null;

            $visitor = $normalizedPhone !== 'UNKNOWN'
                ? Visitor::query()->where('phone', $normalizedPhone)->first()
                : null;

            if ($visitor !== null && $visitor->is_blacklisted) {
                throw new \RuntimeException('VISITOR_BLACKLISTED');
            }

            if ($visitor === null) {
                $visitor = Visitor::create([
                    'society_id' => $society->id,
                    'name' => $name,
                    'phone' => $normalizedPhone,
                    'visitor_type' => $visitorType,
                    'company_name' => $validated['company_name'] ?? null,
                    'vehicle_number' => $vehicleNumber,
                    'photo_path' => $photoPath,
                    'is_blacklisted' => false,
                ]);
            } elseif ($photoPath !== null) {
                $visitor->update(['photo_path' => $photoPath]);
            }

            $preApproved = $pass !== null;
            if ($pass !== null) {
                $newUses = $pass->used_count + 1;
                $pass->update([
                    'used_count' => $newUses,
                    'status' => $newUses >= $pass->max_uses ? 'used' : 'active',
                ]);
            }

            return VisitorEntry::create([
                'society_id' => $society->id,
                'gate_id' => $validated['gate_id'] ?? null,
                'visitor_id' => $visitor->id,
                'flat_id' => $flatId,
                'guard_user_id' => $user->id,
                'approved_by_user_id' => $preApproved ? $pass->created_by_user_id : null,
                'pass_id' => $pass?->id,
                'visitor_type' => $visitorType,
                'purpose' => $validated['purpose'] ?? null,
                'vehicle_number' => $vehicleNumber,
                'guest_count' => $validated['guest_count'] ?? 1,
                'entry_mode' => $isOfflineSync ? 'offline_sync' : ($preApproved ? 'qr_pass' : 'walk_in'),
                'approval_status' => $preApproved ? 'auto_approved' : 'pending',
                'status' => ($preApproved || $isOfflineSync) ? 'inside' : 'pending_approval',
                'entered_at' => $validated['entered_at'] ?? ($preApproved || $isOfflineSync ? now() : null),
                'client_offline_id' => $validated['client_offline_id'] ?? null,
            ]);
        });
    }

    /**
     * @return array<int, int>
     */
    private function resolveUserFlatIds(User $user): array
    {
        return Resident::resolveActiveFlatIdsForUser($user);
    }
}
