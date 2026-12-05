<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\PlatformAnnouncement;
use App\Modules\Platform\Models\PlatformNotification;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformCommunicationController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function announcementsIndex(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $paginator = PlatformAnnouncement::query()
            ->with('creator:id,name')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return ApiResponse::paginated($paginator);
    }

    public function announcementStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'content' => ['required', 'string', 'max:4000'],
            'audience' => ['required', Rule::in(['all_societies', 'active_societies', 'trial_societies', 'specific_societies'])],
            'target_society_ids' => ['nullable', 'array'],
            'target_society_ids.*' => ['integer', 'exists:societies,id'],
            'priority' => ['required', Rule::in(['info', 'warning', 'critical'])],
            'is_published' => ['boolean'],
        ]);

        $announcement = PlatformAnnouncement::create([
            'title' => $validated['title'],
            'content' => $validated['content'],
            'audience' => $validated['audience'],
            'target_society_ids' => $validated['target_society_ids'] ?? null,
            'priority' => $validated['priority'],
            'starts_at' => now(),
            'is_published' => (bool) ($validated['is_published'] ?? true),
            'created_by' => $request->user()?->id,
        ]);

        if ($announcement->is_published) {
            $societiesQuery = Society::query();
            if ($announcement->audience === 'active_societies') {
                $societiesQuery->where('status', 'active');
            } elseif ($announcement->audience === 'trial_societies') {
                $societiesQuery->where('status', 'trial');
            } elseif ($announcement->audience === 'specific_societies' && ! empty($announcement->target_society_ids)) {
                $societiesQuery->whereIn('id', $announcement->target_society_ids);
            }

            foreach ($societiesQuery->get(['id', 'primary_admin_user_id']) as $soc) {
                PlatformNotification::create([
                    'society_id' => $soc->id,
                    'user_id' => $soc->primary_admin_user_id,
                    'channel' => 'in_app',
                    'type' => 'announcement',
                    'title' => $announcement->title,
                    'body' => $announcement->content,
                    'status' => 'sent',
                    'sent_at' => now(),
                    'meta' => ['announcement_id' => $announcement->id, 'priority' => $announcement->priority],
                ]);
            }
        }

        $this->auditLogger->log('announcement.created', 'announcements', $request->user()?->id, null, PlatformAnnouncement::class, $announcement->id, null, $announcement->toArray(), $request);

        return ApiResponse::created($announcement, 'Announcement created.');
    }

    public function announcementUpdate(Request $request, PlatformAnnouncement $announcement): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'max:200'],
            'content' => ['sometimes', 'string', 'max:4000'],
            'priority' => ['sometimes', Rule::in(['info', 'warning', 'critical'])],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $announcement->update($validated);

        return ApiResponse::success($announcement->fresh(), 'Announcement updated.');
    }

    public function notificationsIndex(Request $request): JsonResponse
    {
        $perPage = min(50, max(5, (int) $request->integer('per_page', 15)));
        $paginator = PlatformNotification::query()
            ->with(['society:id,name,code', 'user:id,name,email'])
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return ApiResponse::paginated($paginator);
    }
}
