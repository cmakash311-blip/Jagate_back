<?php

namespace App\Core\Http\Controllers;

use App\Core\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class HealthCheckController extends Controller
{
    public function show(): JsonResponse
    {
        $dbOk = false;
        try {
            DB::connection()->getPdo();
            $dbOk = true;
        } catch (\Throwable) {
            $dbOk = false;
        }

        $storageWritable = is_writable(storage_path('app'));
        $healthy = $dbOk && $storageWritable;

        $payload = [
            'status' => $healthy ? 'healthy' : 'degraded',
            'database' => $dbOk ? 'ok' : 'error',
            'storage' => $storageWritable ? 'ok' : 'error',
            'timezone' => config('app.timezone', 'Asia/Kolkata'),
            'timestamp' => now()->toIso8601String(),
        ];

        return $healthy
            ? ApiResponse::success($payload, 'Service healthy.')
            : ApiResponse::error('Service dependency degraded.', 503, 'SERVICE_DEGRADED', $payload);
    }
}
