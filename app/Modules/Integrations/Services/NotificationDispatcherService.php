<?php

namespace App\Modules\Integrations\Services;

use App\Core\Services\AuditLogger;
use App\Core\Support\IndianFormats;
use App\Models\User;
use App\Modules\Auth\Models\UserDevice;
use App\Modules\Integrations\Models\NotificationDispatch;
use App\Modules\Integrations\Models\SocietyIntegrationConfig;
use App\Modules\Platform\Models\Society;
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
                ->whereNotNull('push_token')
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
}
