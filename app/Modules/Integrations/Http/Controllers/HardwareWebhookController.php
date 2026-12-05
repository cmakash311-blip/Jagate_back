<?php

namespace App\Modules\Integrations\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Gatekeeper\Models\VehicleGateLog;
use App\Modules\Integrations\Models\GateHardwareDevice;
use App\Modules\Society\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class HardwareWebhookController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function handle(Request $request, string $deviceCode): JsonResponse
    {
        $societyId = (int) $request->header('X-Society-ID', 0);
        $plainToken = (string) $request->header('X-Device-Token', '');

        if ($societyId <= 0 || $plainToken === '') {
            return ApiResponse::error('Missing hardware authentication headers.', 401, 'MISSING_DEVICE_CREDENTIALS');
        }

        $device = GateHardwareDevice::withoutGlobalScope('society')
            ->where('society_id', $societyId)
            ->where('device_code', strtoupper(trim($deviceCode)))
            ->first();

        if ($device === null || $device->status === 'disabled') {
            return ApiResponse::error('Hardware device not registered or disabled.', 401, 'INVALID_DEVICE');
        }

        $expectedHash = $device->api_token_hash;
        $providedHash = hash('sha256', $plainToken);

        if (! hash_equals($expectedHash, $providedHash)) {
            return ApiResponse::error('Invalid hardware device token.', 401, 'INVALID_DEVICE_TOKEN');
        }

        $validated = $request->validate([
            'event_type' => ['required', Rule::in(['heartbeat', 'vehicle_plate', 'boom_open', 'rfid_scan'])],
            'vehicle_number' => ['nullable', 'string', 'max:30'],
            'metadata' => ['nullable', 'array'],
        ]);

        $this->tenantContext->set($societyId);

        try {
            $device->update([
                'status' => 'online',
                'last_heartbeat_at' => now(),
                'last_event_payload' => $validated,
            ]);

            $matchedVehicleId = null;
            if ($validated['event_type'] === 'vehicle_plate' && ! empty($validated['vehicle_number'])) {
                $plate = strtoupper(preg_replace('/\s+/', '', $validated['vehicle_number']) ?? '');
                $vehicle = Vehicle::query()->where('vehicle_number', $plate)->where('is_active', true)->first();
                $matchedVehicleId = $vehicle?->id;

                VehicleGateLog::create([
                    'society_id' => $societyId,
                    'gate_id' => $device->gate_id,
                    'flat_id' => $vehicle?->flat_id,
                    'vehicle_id' => $matchedVehicleId,
                    'vehicle_number' => $plate,
                    'vehicle_type' => $vehicle?->vehicle_type ?? 'car',
                    'driver_type' => $vehicle !== null ? 'resident' : 'visitor',
                    'status' => 'inside',
                    'entered_at' => now(),
                    'notes' => 'Auto-captured via '.$device->device_code,
                ]);
            }

            $this->auditLogger->log(
                module: 'integrations',
                action: 'hardware.event',
                recordId: $device->id,
                newValues: ['event_type' => $validated['event_type'], 'matched_vehicle_id' => $matchedVehicleId],
                societyId: $societyId,
            );

            return ApiResponse::success([
                'device_code' => $device->device_code,
                'event_type' => $validated['event_type'],
                'matched_vehicle_id' => $matchedVehicleId,
            ], 'Hardware telemetry processed.');
        } finally {
            $this->tenantContext->clear();
        }
    }
}
