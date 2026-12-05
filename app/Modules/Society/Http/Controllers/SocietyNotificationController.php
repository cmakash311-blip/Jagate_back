<?php

namespace App\Modules\Society\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Integrations\Models\WebPushSubscription;
use App\Modules\Integrations\Services\WebPushVapidService;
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

    public function vapidKey(WebPushVapidService $vapid): JsonResponse
    {
        $keys = $vapid->getOrGenerateKeypair();

        return ApiResponse::success([
            'public_key' => $keys['public_key'],
        ]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:1000'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'max:30'],
        ]);

        $endpointHash = hash('sha256', $validated['endpoint']);
        $sub = WebPushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'user_id' => $user->id,
                'society_id' => $society->id,
                'endpoint' => $validated['endpoint'],
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'content_encoding' => $validated['content_encoding'] ?? 'aes128gcm',
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'is_active' => true,
            ]
        );

        return ApiResponse::created(['subscription_id' => $sub->id], 'VAPID Web Push subscription active.');
    }

    public function unsubscribePush(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'max:1000'],
        ]);

        WebPushSubscription::query()
            ->where('user_id', $user->id)
            ->where('endpoint_hash', hash('sha256', $validated['endpoint']))
            ->update(['is_active' => false]);

        return ApiResponse::success(null, 'Web Push subscription disabled.');
    }
}
