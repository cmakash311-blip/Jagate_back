<?php

use App\Core\Http\Controllers\HealthCheckController;
use App\Modules\Billing\Http\Controllers\PaymentWebhookController;
use App\Modules\Integrations\Http\Controllers\HardwareWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:api')->group(function (): void {
    Route::get('health', [HealthCheckController::class, 'show']);

    require __DIR__.'/auth_v1.php';
    require __DIR__.'/platform_v1.php';
    require __DIR__.'/society_v1.php';

    Route::post('webhooks/payments/{gateway}', [PaymentWebhookController::class, 'handle']);
    Route::post('webhooks/hardware/{deviceCode}', [HardwareWebhookController::class, 'handle']);
});
