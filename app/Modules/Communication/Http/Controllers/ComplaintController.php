<?php

namespace App\Modules\Communication\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Services\FileStorageService;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Communication\Models\Complaint;
use App\Modules\Communication\Models\ComplaintComment;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Platform\Services\SubscriptionLimitService;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Resident;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ComplaintController extends Controller
{
    private const SLA_HOURS_BY_PRIORITY = [
        'urgent' => 4,
        'high' => 24,
        'medium' => 48,
        'low' => 72,
    ];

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

        $query = Complaint::query()
            ->with(['flat:id,flat_number,building_id', 'raisedBy:id,name', 'assignedTo:id,name'])
            ->orderByDesc('id');

        $isSupervisor = $user->hasSocietyPermission($society->id, 'society.complaints.assign');
        $isResolver = $user->hasSocietyPermission($society->id, 'society.complaints.resolve');

        if (! $isSupervisor) {
            if ($isResolver) {
                $query->where(function ($q) use ($user): void {
                    $q->where('assigned_to_user_id', $user->id)
                        ->orWhere('raised_by_user_id', $user->id);
                });
            } else {
                $flatIds = $this->resolveUserFlatIds($user);
                $query->where(function ($q) use ($user, $flatIds): void {
                    $q->where('raised_by_user_id', $user->id);
                    if ($flatIds !== []) {
                        $q->orWhereIn('flat_id', $flatIds);
                    }
                });
            }
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('priority')) {
            $query->where('priority', (string) $request->input('priority'));
        }
        if ($request->filled('category')) {
            $query->where('category', (string) $request->input('category'));
        }

        return ApiResponse::paginated($query->paginate($perPage));
    }

    public function show(Request $request, Complaint $complaint): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $this->canViewComplaint($user, $society, $complaint)) {
            return ApiResponse::error('You do not have access to this ticket.', 403, 'COMPLAINT_ACCESS_DENIED');
        }

        $isStaffOrAdmin = $user->hasSocietyPermission($society->id, 'society.complaints.assign')
            || $user->hasSocietyPermission($society->id, 'society.complaints.resolve');

        $complaint->load([
            'flat.building:id,name,code',
            'raisedBy:id,name',
            'assignedTo:id,name',
            'comments' => function ($q) use ($isStaffOrAdmin): void {
                if (! $isStaffOrAdmin) {
                    $q->where('is_internal', false);
                }
                $q->with('user:id,name')->orderBy('id');
            },
        ]);

        return ApiResponse::success(['complaint' => $complaint]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'flat_id' => ['nullable', 'integer', Rule::exists('flats', 'id')->where('society_id', $society->id)],
            'category' => ['required', Rule::in(['plumbing', 'electrical', 'housekeeping', 'lift', 'parking', 'security', 'billing', 'other'])],
            'priority' => ['nullable', Rule::in(['low', 'medium', 'high', 'urgent'])],
            'scope' => ['nullable', Rule::in(['flat', 'common_area'])],
            'title' => ['required', 'string', 'max:180'],
            'description' => ['required', 'string', 'max:5000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:4096'],
        ]);

        if (! empty($validated['flat_id']) && ! $user->hasSocietyPermission($society->id, 'society.complaints.assign')) {
            $flatIds = $this->resolveUserFlatIds($user);
            if (! in_array((int) $validated['flat_id'], $flatIds, true)) {
                return ApiResponse::error('You can only raise flat tickets for your assigned flat.', 403, 'FLAT_ACCESS_DENIED');
            }
        }

        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            if (! $this->limitService->canStoreBytes($society, (int) ($file->getSize() ?? 0))) {
                return ApiResponse::error('Society storage quota exceeded.', 422, 'STORAGE_LIMIT_EXCEEDED');
            }
            try {
                $attachmentPath = $this->fileStorage->storeSocietyFile(
                    $file,
                    $society->id,
                    'complaints',
                    'private',
                    ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
                    4194304
                );
            } catch (\InvalidArgumentException $e) {
                return ApiResponse::error($e->getMessage(), 422, 'INVALID_FILE');
            }
        }

        $priority = $validated['priority'] ?? 'medium';
        $slaHours = self::SLA_HOURS_BY_PRIORITY[$priority] ?? 48;
        $ticketNo = sprintf(
            'TKT-%s-%s',
            strtoupper(preg_replace('/[^A-Z0-9]/i', '', $society->code) ?: 'SOC'),
            strtoupper(substr(bin2hex(random_bytes(4)), 0, 8))
        );

        $complaint = Complaint::create([
            'society_id' => $society->id,
            'flat_id' => $validated['flat_id'] ?? null,
            'raised_by_user_id' => $user->id,
            'ticket_number' => $ticketNo,
            'category' => $validated['category'],
            'priority' => $priority,
            'scope' => $validated['scope'] ?? (! empty($validated['flat_id']) ? 'flat' : 'common_area'),
            'title' => $validated['title'],
            'description' => $validated['description'],
            'attachment_path' => $attachmentPath,
            'status' => 'open',
            'sla_due_at' => now()->addHours($slaHours),
            'escalation_level' => 0,
        ]);

        $this->auditLogger->log('complaint.created', 'complaints', $user->id, $society->id, Complaint::class, $complaint->id, null, ['ticket_number' => $ticketNo, 'priority' => $priority], $request);

        return ApiResponse::created($complaint->load(['flat:id,flat_number', 'raisedBy:id,name']), 'Helpdesk ticket raised.');
    }

    public function assign(Request $request, Complaint $complaint): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'assigned_to_user_id' => ['required', 'integer'],
        ]);

        $isActiveMember = UserSociety::query()
            ->where('society_id', $society->id)
            ->where('user_id', (int) $validated['assigned_to_user_id'])
            ->where('status', 'active')
            ->exists();

        if (! $isActiveMember) {
            return ApiResponse::error('Assignee must be an active member of this society.', 422, 'INVALID_ASSIGNEE');
        }

        $complaint->update([
            'assigned_to_user_id' => (int) $validated['assigned_to_user_id'],
            'status' => $complaint->status === 'open' ? 'assigned' : $complaint->status,
        ]);

        return ApiResponse::success($complaint->fresh(['assignedTo:id,name', 'flat:id,flat_number']), 'Ticket assigned.');
    }

    public function updateStatus(Request $request, Complaint $complaint): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $isSupervisor = $user->hasSocietyPermission($society->id, 'society.complaints.assign');
        $isAssignee = (int) $complaint->assigned_to_user_id === (int) $user->id;
        $isOwner = (int) $complaint->raised_by_user_id === (int) $user->id;

        if (! $isSupervisor && ! $isAssignee && ! $isOwner) {
            return ApiResponse::error('You are not authorized to change this ticket status.', 403, 'COMPLAINT_ACCESS_DENIED');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['in_progress', 'resolved', 'closed', 'reopened'])],
            'resolution_notes' => ['nullable', 'string', 'max:1000'],
            'resident_rating' => ['nullable', 'integer', 'between:1,5'],
        ]);

        // Residents who didn't resolve/assign can only close/reopen/rate
        if (! $isSupervisor && ! $isAssignee && ! in_array($validated['status'], ['closed', 'reopened'], true)) {
            return ApiResponse::error('Residents can only close or reopen tickets.', 403, 'COMPLAINT_ACTION_FORBIDDEN');
        }

        $payload = ['status' => $validated['status']];
        if (isset($validated['resolution_notes'])) {
            $payload['resolution_notes'] = $validated['resolution_notes'];
        }
        if (isset($validated['resident_rating']) && $isOwner) {
            $payload['resident_rating'] = $validated['resident_rating'];
        }
        if ($validated['status'] === 'resolved') {
            $payload['resolved_at'] = now();
        } elseif ($validated['status'] === 'closed') {
            $payload['closed_at'] = now();
        }

        $complaint->update($payload);

        return ApiResponse::success($complaint->fresh(['flat:id,flat_number', 'assignedTo:id,name']), 'Ticket status updated.');
    }

    public function escalateOverdue(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');
        $escalatedCount = 0;

        DB::transaction(function () use (&$escalatedCount): void {
            $overdue = Complaint::query()
                ->whereIn('status', ['open', 'assigned', 'in_progress'])
                ->where('sla_due_at', '<', now())
                ->lockForUpdate()
                ->get();

            foreach ($overdue as $ticket) {
                $ticket->update([
                    'status' => 'escalated',
                    'escalation_level' => $ticket->escalation_level + 1,
                    'escalated_at' => now(),
                ]);
                $escalatedCount++;
            }
        });

        $this->auditLogger->log('complaints.sla_escalated', 'complaints', $request->user()?->id, $society->id, null, null, null, ['escalated_count' => $escalatedCount], $request);

        return ApiResponse::success(['escalated_count' => $escalatedCount], 'SLA escalation check completed.');
    }

    public function addComment(Request $request, Complaint $complaint): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if (! $this->canViewComplaint($user, $society, $complaint)) {
            return ApiResponse::error('You cannot comment on this ticket.', 403, 'COMPLAINT_ACCESS_DENIED');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'is_internal' => ['boolean'],
        ]);

        $canPostInternal = $user->hasSocietyPermission($society->id, 'society.complaints.assign')
            || $user->hasSocietyPermission($society->id, 'society.complaints.resolve');

        $comment = ComplaintComment::create([
            'society_id' => $society->id,
            'complaint_id' => $complaint->id,
            'user_id' => $user->id,
            'body' => $validated['body'],
            'is_internal' => $canPostInternal && (bool) ($validated['is_internal'] ?? false),
            'created_at' => now(),
        ]);

        return ApiResponse::created($comment->load('user:id,name'), 'Comment added.');
    }

    private function canViewComplaint(User $user, Society $society, Complaint $complaint): bool
    {
        if ($user->hasSocietyPermission($society->id, 'society.complaints.assign')) {
            return true;
        }
        if ((int) $complaint->assigned_to_user_id === (int) $user->id) {
            return true;
        }
        if ((int) $complaint->raised_by_user_id === (int) $user->id) {
            return true;
        }
        if ($complaint->flat_id !== null && in_array((int) $complaint->flat_id, $this->resolveUserFlatIds($user), true)) {
            return true;
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    private function resolveUserFlatIds(User $user): array
    {
        $residentFlats = Resident::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id);
                if ($user->phone) {
                    $q->orWhere('mobile', $user->phone);
                }
            })
            ->where('account_status', 'active')
            ->pluck('flat_id')
            ->all();

        $familyFlats = FamilyMember::query()
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id);
                if ($user->phone) {
                    $q->orWhere('mobile', $user->phone);
                }
            })
            ->where('is_active', true)
            ->pluck('flat_id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($residentFlats, $familyFlats))));
    }
}
