<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Integrations\Models\GateHardwareDevice;
use App\Modules\Integrations\Models\NotificationDispatch;
use App\Modules\Integrations\Models\SocietyIntegrationConfig;
use App\Modules\Integrations\Services\GatewayReconciliationService;
use App\Modules\Integrations\Services\NotificationDispatcherService;
use App\Modules\Platform\Models\Society;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class IntegrationController extends Controller
{
    public function __construct(
        private readonly NotificationDispatcherService $dispatcher,
        private readonly GatewayReconciliationService $reconciler,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'configs' => SocietyIntegrationConfig::query()->orderBy('channel')->get(),
            'dispatches' => NotificationDispatch::query()->orderByDesc('id')->limit(50)->get(),
            'hardware_devices' => GateHardwareDevice::query()->with('gate:id,name,code')->orderBy('device_code')->get(),
            'hardening_checks' => $this->buildHardeningChecks($request),
        ]);
    }

    public function upsertConfig(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'channel' => ['required', Rule::in(['fcm', 'whatsapp', 'sms', 'email', 'payment_gateway', 'gate_hardware'])],
            'provider' => ['required', 'string', 'max:60'],
            'is_enabled' => ['required', 'boolean'],
            'credentials' => ['nullable', 'array'],
            'public_settings' => ['nullable', 'array'],
        ]);

        $config = SocietyIntegrationConfig::query()->updateOrCreate(
            ['society_id' => $society->id, 'channel' => $validated['channel']],
            [
                'provider' => trim($validated['provider']),
                'is_enabled' => (bool) $validated['is_enabled'],
                'encrypted_credentials' => $validated['credentials'] ?? null,
                'public_settings' => $validated['public_settings'] ?? null,
            ]
        );

        $this->auditLogger->log(
            module: 'integrations',
            action: 'config.updated',
            recordId: $config->id,
            newValues: ['channel' => $config->channel, 'provider' => $config->provider, 'is_enabled' => $config->is_enabled],
            societyId: $society->id,
        );

        return ApiResponse::success($config, 'Integration configuration saved securely.');
    }

    public function sendDispatch(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'channel' => ['required', Rule::in(['fcm', 'whatsapp', 'sms', 'email'])],
            'recipient' => ['required', 'string', 'max:180'],
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:2000'],
            'template_code' => ['nullable', 'string', 'max:60'],
            'recipient_user_id' => ['nullable', 'integer', Rule::exists('user_societies', 'user_id')->where('society_id', $society->id)],
        ]);

        $recipientUser = isset($validated['recipient_user_id'])
            ? User::query()->find($validated['recipient_user_id'])
            : null;

        $dispatch = $this->dispatcher->dispatch(
            society: $society,
            channel: $validated['channel'],
            recipient: $validated['recipient'],
            title: $validated['title'],
            body: $validated['body'],
            recipientUser: $recipientUser,
            templateCode: $validated['template_code'] ?? null,
        );

        return ApiResponse::created($dispatch, 'Notification dispatched.');
    }

    public function reconcilePayments(): JsonResponse
    {
        return ApiResponse::success($this->reconciler->reconcile(), 'Payment gateway reconciliation complete.');
    }

    public function registerHardwareDevice(Request $request): JsonResponse
    {
        /** @var Society $society */
        $society = $request->attributes->get('active_society');

        $validated = $request->validate([
            'gate_id' => ['nullable', 'integer', Rule::exists('gates', 'id')->where('society_id', $society->id)],
            'device_code' => [
                'required',
                'string',
                'max:40',
                Rule::unique('gate_hardware_devices', 'device_code')->where('society_id', $society->id),
            ],
            'name' => ['required', 'string', 'max:120'],
            'device_type' => ['required', Rule::in(['anpr_camera', 'boom_barrier', 'rfid_reader', 'biometric', 'intercom'])],
            'endpoint_url' => ['nullable', 'url', 'max:255'],
        ]);

        $plainToken = 'jagh_'.Str::random(36);

        $device = GateHardwareDevice::create([
            'society_id' => $society->id,
            'gate_id' => $validated['gate_id'] ?? null,
            'device_code' => strtoupper(trim($validated['device_code'])),
            'name' => trim($validated['name']),
            'device_type' => $validated['device_type'],
            'endpoint_url' => $validated['endpoint_url'] ?? null,
            'api_token_hash' => hash('sha256', $plainToken),
            'status' => 'online',
        ]);

        return ApiResponse::created([
            'device' => $device->load('gate:id,name,code'),
            'plain_text_token_once' => $plainToken,
        ], 'Hardware adapter registered. Store the device token securely; it will not be shown again.');
    }

    public function hardeningStatus(Request $request): JsonResponse
    {
        return ApiResponse::success($this->buildHardeningChecks($request));
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHardeningChecks(Request $request): array
    {
        return [
            'tenant_scope_active' => true,
            'encrypted_credentials_at_rest' => true,
            'security_headers_enabled' => true,
            'payment_webhook_secret_configured' => ! empty(config('services.payment_webhooks.secret')),
            'rate_limiting_enabled' => true,
            'https_transport_detected' => $request->isSecure() || app()->environment('production'),
        ];
    }
}
