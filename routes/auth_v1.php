<?php

use App\Modules\Society\Http\Controllers\MobileAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function (): void {
    // Public mobile/unified society auth endpoints
    Route::post('login', [MobileAuthController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('otp/request', [MobileAuthController::class, 'requestOtp'])->middleware('throttle:auth-otp');
    Route::post('otp/verify', [MobileAuthController::class, 'verifyOtp'])->middleware('throttle:auth-otp');

    // Authenticated Bearer / Sanctum endpoints
    Route::middleware(['auth:sanctum'])->group(function (): void {
        Route::get('me', [MobileAuthController::class, 'me']);
        Route::post('select-society', [MobileAuthController::class, 'selectSociety']);
        Route::post('devices/register', [MobileAuthController::class, 'registerDevice']);
        Route::post('logout', [MobileAuthController::class, 'logout']);
    });
});

