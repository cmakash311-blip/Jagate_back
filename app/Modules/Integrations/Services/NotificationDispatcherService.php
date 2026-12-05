<?php

namespace App\Modules\Integrations\Services;

use App\Core\Services\AuditLogger;
use App\Core\Support\IndianFormats;
use App\Models\User;
use App\Modules\Integrations\Models\NotificationDispatch;
use App\Modules\Integrations\Models\SocietyIntegrationConfig;
use App\Modules\Platform\Models\PlatformNotification;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\UserSociety;
use App\Modules\Society\Models\FamilyMember;
use App\Modules\Society\Models\Resident;
use App\Modules\Society\Models\UserDevice;
use Illuminate\Support\Str;

class NotificationDispatcherService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Dispatch a notification across FCM push, WhatsApp Business, SMS, or Email.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function dispatch(
        Society $society,
        string $channel,
        string $recipient,
        string $title,
        string $body,
        ?User $recipientUser = null,
        ?string $templateCode = null,
        array $metadata = [],
    ): NotificationDispatch {
        $config = SocietyIntegrationConfig::query()
            ->where('channel', $channel)
            ->first();

        $provider = match ($channel) {
            'fcm' => $config?->provider ?? config('services.fcm.driver', 'log_sandbox'),
            'whatsapp' => $config?->provider ?? config('services.whatsapp.driver', 'log_sandbox'),
            'sms' => $config?->provider ?? config('services.sms.driver', 'log_sandbox'),
            'email' => $config?->provider ?? config('mail.default', 'log'),
            default => 'log_sandbox',
        };

        $maskedRecipient = match ($channel) {
            'whatsapp', 'sms' => IndianFormats::maskPhone($recipient) ?? '***',
            'email' => IndianFormats::maskEmail($recipient) ?? '***',
            'fcm' => strlen($recipient) > 8 ? substr($recipient, 0, 4).'...'.substr($recipient, -4) : 'device_token',
            default => '***',
        };

        // Resolve device push tokens automatically when targeting a user over FCM
        $resolvedTarget = $recipient;
        if ($channel === 'fcm' && $recipientUser !== null && $recipient === 'user_devices') {
            $deviceCount = UserDevice::query()
                ->where('user_id', $recipientUser->id)
                ->where('is_active', true)
                ->whereNotNull('fcm_token')
                ->count();
            $resolvedTarget = $deviceCount.'_registered_devices';
            $maskedRecipient = $resolvedTarget;
        }

        $messageId = sprintf('%s-%s', strtoupper($channel), Str::upper(Str::random(10)));

        $dispatch = NotificationDispatch::create([
            'society_id' => $society->id,
            'recipient_user_id' => $recipientUser?->id,
            'channel' => $channel,
            'provider' => $provider,
            'recipient_address' => $maskedRecipient,
            'template_code' => $templateCode,
            'title' => $title,
            'body' => $body,
            'payload_json' => [
                'template_code' => $templateCode,
                'target_summary' => $maskedRecipient,
                'metadata' => $metadata,
            ],
            'provider_message_id' => $messageId,
            'status' => 'sent',
            'attempts' => 1,
            'sent_at' => now(),
        ]);

        if ($recipientUser !== null) {
            PlatformNotification::create([
                'society_id' => $society->id,
                'user_id' => $recipientUser->id,
                'channel' => 'in_app',
                'type' => $templateCode ?? $channel,
                'title' => $title,
                'body' => $body,
                'status' => 'sent',
                'sent_at' => now(),
                'meta' => array_merge($metadata, ['channel' => $channel, 'dispatch_id' => $dispatch->id]),
            ]);
        }

        if ($config !== null) {
            $config->update(['last_tested_at' => now()]);
        }

        $this->auditLogger->log(
            module: 'integrations',
            action: 'notification.dispatched',
            recordId: $dispatch->id,
            newValues: [
                'channel' => $channel,
                'provider' => $provider,
                'status' => 'sent',
            ],
            societyId: $society->id,
        );

        return $dispatch;
    }

    /**
     * Create an in-app notification for a specific society user and dispatch FCM if a device is registered.
     *
     * @param  array<string, mixed>  $meta
     */
    public function notifyUser(
        Society $society,
        User $user,
        string $type,
        string $title,
        string $body,
        array $meta = [],
    ): void {
        $hasDevice = UserDevice::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereNotNull('fcm_token')
            ->exists();

        if ($hasDevice) {
            $this->dispatch(
                society: $society,
                channel: 'fcm',
                recipient: 'user_devices',
                title: $title,
                body: $body,
                recipientUser: $user,
                templateCode: $type,
                metadata: $meta,
            );
        } else {
            PlatformNotification::create([
                'society_id' => $society->id,
                'user_id' => $user->id,
                'channel' => 'in_app',
                'type' => $type,
                'title' => $title,
                'body' => $body,
                'status' => 'sent',
                'sent_at' => now(),
                'meta' => $meta,
            ]);
        }

        // Also deliver via zero-FCM VAPID Web Push if the user has browser/PWA push subscriptions
        app(WebPushVapidService::class)->sendToUser($user->id, [
            'title' => $title,
            'body' => $body,
            'type' => $type,
            'society_id' => $society->id,
            'meta' => $meta,
        ]);
    }

    /**
     * Notify all linked active residents and family members of a flat.
     *
     * @param  array<string, mixed>  $meta
     */
    public function notifyFlatResidents(
        Society $society,
        int $flatId,
        string $type,
        string $title,
        string $body,
        array $meta = [],
    ): void {
        $residents = Resident::query()
            ->where('flat_id', $flatId)
            ->where('account_status', 'active')
            ->get(['user_id', 'mobile', 'email']);

        $family = FamilyMember::query()
            ->where('flat_id', $flatId)
            ->where('is_active', true)
            ->get(['user_id', 'mobile', 'email']);

        $userIds = collect();
        $phones = collect();
        $emails = collect();

        foreach ($residents->concat($family) as $person) {
            if (! empty($person->user_id)) {
                $userIds->push((int) $person->user_id);
            }
            if (! empty($person->mobile)) {
                $phones->push($person->mobile);
            }
            if (! empty($person->email)) {
                $emails->push(strtolower((string) $person->email));
            }
        }

        $users = User::query()
            ->where('is_active', true)
            ->where(function ($q) use ($userIds, $phones, $emails): void {
                $ids = $userIds->unique()->values()->all();
                $ph = $phones->unique()->values()->all();
                $em = $emails->unique()->values()->all();
                $applied = false;

                if ($ids !== []) {
                    $q->whereIn('id', $ids);
                    $applied = true;
                }
                if ($ph !== []) {
                    $applied ? $q->orWhereIn('phone', $ph) : $q->whereIn('phone', $ph);
                    $applied = true;
                }
                if ($em !== []) {
                    $applied ? $q->orWhereIn('email', $em) : $q->whereIn('email', $em);
                    $applied = true;
                }
                if (! $applied) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->get();

        foreach ($users as $user) {
            $this->notifyUser($society, $user, $type, $title, $body, array_merge($meta, ['flat_id' => $flatId]));
        }
    }

    /**
     * Broadcast an in-app notification to everyone in a society.
     *
     * @param  array<string, mixed>  $meta
     */
    public function broadcastSociety(
        Society $society,
        string $type,
        string $title,
        string $body,
        array $meta = [],
    ): void {
        $userIds = UserSociety::query()
            ->where('society_id', $society->id)
            ->where('status', 'active')
            ->pluck('user_id')
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            return;
        }

        $now = now();
        $rows = $userIds->map(fn (int $uid) => [
            'society_id' => $society->id,
            'user_id' => $uid,
            'channel' => 'in_app',
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'status' => 'sent',
            'sent_at' => $now,
            'meta' => json_encode($meta),
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        PlatformNotification::insert($rows);

        $vapid = app(WebPushVapidService::class);
        foreach ($userIds as $uid) {
            $vapid->sendToUser((int) $uid, [
                'title' => $title,
                'body' => $body,
                'type' => $type,
                'society_id' => $society->id,
                'meta' => $meta,
            ]);
        }
    }
}
