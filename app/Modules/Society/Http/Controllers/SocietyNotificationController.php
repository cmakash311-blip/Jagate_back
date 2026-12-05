<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Platform\Models\PlatformNotification;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SocietyNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $notifications = PlatformNotification::query()
            ->where('society_id', $society->id)
            ->where(function ($q) use ($user): void {
                $q->where('user_id', $user->id)->orWhereNull('user_id');
            })
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $unreadCount = PlatformNotification::query()
            ->where('society_id', $society->id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->count();

        return ApiResponse::success([
            'notifications' => $notifications,
            'unread_count' => $unreadCount,
        ]);
    }

    public function markRead(Request $request, PlatformNotification $notification): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        if ((int) $notification->society_id !== (int) $society->id
            || ($notification->user_id !== null && (int) $notification->user_id !== (int) $user->id)) {
            return ApiResponse::error('Notification not found.', 404, 'NOT_FOUND');
        }

        if ($notification->user_id !== null && $notification->read_at === null) {
            $notification->update(['read_at' => now(), 'status' => 'read']);
        }

        return ApiResponse::success(['notification' => $notification->fresh()], 'Notification marked as read.');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        PlatformNotification::query()
            ->where('society_id', $society->id)
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'status' => 'read']);

        return ApiResponse::success(null, 'All notifications marked as read.');
    }
}
