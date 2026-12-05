<?php

use App\Modules\Platform\Http\Controllers\FileStreamController;
use App\Modules\Platform\Http\Controllers\PlatformAuthController;
use App\Modules\Platform\Http\Controllers\PlatformCommunicationController;
use App\Modules\Platform\Http\Controllers\PlatformDashboardController;
use App\Modules\Platform\Http\Controllers\PlatformSettingsController;
use App\Modules\Platform\Http\Controllers\PlatformUserController;
use App\Modules\Platform\Http\Controllers\SocietyManagementController;
use App\Modules\Platform\Http\Controllers\SubscriptionController;
use App\Modules\Platform\Http\Controllers\SubscriptionPlanController;
use App\Modules\Platform\Http\Controllers\SupportTicketController;
use Illuminate\Support\Facades\Route;

// Public safe file streaming for society logos (non-executable, nosniff)
Route::get('files/society-logo/{society}', [FileStreamController::class, 'societyLogo'])
    ->name('api.v1.files.society_logo');

Route::prefix('platform')->group(function (): void {
    // Public auth endpoints (strictly rate-limited)
    Route::prefix('auth')->group(function (): void {
        Route::post('login', [PlatformAuthController::class, 'login'])->middleware('throttle:auth-login');
        Route::post('verify-otp', [PlatformAuthController::class, 'verifyOtp'])->middleware('throttle:auth-otp');
        Route::post('forgot-password', [PlatformAuthController::class, 'forgotPassword'])->middleware('throttle:auth-otp');
        Route::post('reset-password', [PlatformAuthController::class, 'resetPassword'])->middleware('throttle:auth-otp');
    });

    // Protected Platform Admin routes
    Route::middleware(['auth:sanctum', 'platform.admin'])->group(function (): void {
        Route::prefix('auth')->group(function (): void {
            Route::get('me', [PlatformAuthController::class, 'me']);
            Route::post('logout', [PlatformAuthController::class, 'logout']);
            Route::post('change-password', [PlatformAuthController::class, 'changePassword']);
            Route::get('sessions', [PlatformAuthController::class, 'sessions']);
            Route::post('sessions/{sessionKey}/revoke', [PlatformAuthController::class, 'revokeSession']);
            Route::get('login-history', [PlatformAuthController::class, 'loginHistory']);
        });

        Route::get('dashboard', [PlatformDashboardController::class, 'index'])
            ->middleware('platform.permission:platform.dashboard.view');

        // Societies
        Route::get('societies', [SocietyManagementController::class, 'index'])
            ->middleware('platform.permission:platform.societies.view');
        Route::post('societies', [SocietyManagementController::class, 'store'])
            ->middleware('platform.permission:platform.societies.create');
        Route::get('societies/{society}', [SocietyManagementController::class, 'show'])
            ->middleware('platform.permission:platform.societies.view');
        Route::post('societies/{society}/update', [SocietyManagementController::class, 'update'])
            ->middleware('platform.permission:platform.societies.edit');
        Route::patch('societies/{society}', [SocietyManagementController::class, 'update'])
            ->middleware('platform.permission:platform.societies.edit');
        Route::post('societies/{society}/status', [SocietyManagementController::class, 'toggleStatus'])
            ->middleware('platform.permission:platform.societies.manage');
        Route::post('societies/{society}/assign-admin', [SocietyManagementController::class, 'assignAdmin'])
            ->middleware('platform.permission:platform.societies.manage');
        Route::get('societies/{society}/usage', [SocietyManagementController::class, 'usage'])
            ->middleware('platform.permission:platform.societies.view');
        Route::post('societies/{society}/modules', [SocietyManagementController::class, 'toggleModule'])
            ->middleware('platform.permission:platform.modules.manage');

        // Subscription Plans
        Route::get('plans', [SubscriptionPlanController::class, 'index'])
            ->middleware('platform.permission:platform.plans.view');
        Route::post('plans', [SubscriptionPlanController::class, 'store'])
            ->middleware('platform.permission:platform.plans.manage');
        Route::get('plans/{plan}', [SubscriptionPlanController::class, 'show'])
            ->middleware('platform.permission:platform.plans.view');
        Route::patch('plans/{plan}', [SubscriptionPlanController::class, 'update'])
            ->middleware('platform.permission:platform.plans.manage');

        // Subscriptions, Invoices & Payments
        Route::get('subscriptions', [SubscriptionController::class, 'index'])
            ->middleware('platform.permission:platform.subscriptions.view');
        Route::post('subscriptions/activate', [SubscriptionController::class, 'activate'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/sync-reminders', [SubscriptionController::class, 'runLifecycleAndReminders'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::get('subscriptions/{subscription}', [SubscriptionController::class, 'show'])
            ->middleware('platform.permission:platform.subscriptions.view');
        Route::post('subscriptions/{subscription}/upgrade', [SubscriptionController::class, 'upgrade'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/downgrade', [SubscriptionController::class, 'downgrade'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/extend', [SubscriptionController::class, 'extend'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/suspend', [SubscriptionController::class, 'suspend'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/renew', [SubscriptionController::class, 'renew'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/invoices', [SubscriptionController::class, 'generateInvoice'])
            ->middleware('platform.permission:platform.subscriptions.manage');
        Route::post('subscriptions/{subscription}/payments', [SubscriptionController::class, 'recordPayment'])
            ->middleware('platform.permission:platform.subscriptions.manage');

        Route::get('invoices', [SubscriptionController::class, 'invoices'])
            ->middleware('platform.permission:platform.subscriptions.view');
        Route::get('invoices/{invoice}', [SubscriptionController::class, 'showInvoice'])
            ->middleware('platform.permission:platform.subscriptions.view');
        Route::get('payments', [SubscriptionController::class, 'payments'])
            ->middleware('platform.permission:platform.subscriptions.view');

        // Platform Staff Users
        Route::get('users', [PlatformUserController::class, 'index'])
            ->middleware('platform.permission:platform.users.view');
        Route::post('users', [PlatformUserController::class, 'store'])
            ->middleware('platform.permission:platform.users.manage');
        Route::patch('users/{user}', [PlatformUserController::class, 'update'])
            ->middleware('platform.permission:platform.users.manage');
        Route::post('users/{user}/status', [PlatformUserController::class, 'toggleStatus'])
            ->middleware('platform.permission:platform.users.manage');

        // Support Tickets
        Route::get('support-tickets', [SupportTicketController::class, 'index'])
            ->middleware('platform.permission:platform.support.view');
        Route::post('support-tickets', [SupportTicketController::class, 'store'])
            ->middleware('platform.permission:platform.support.manage');
        Route::get('support-tickets/{ticket}', [SupportTicketController::class, 'show'])
            ->middleware('platform.permission:platform.support.view');
        Route::post('support-tickets/{ticket}/reply', [SupportTicketController::class, 'reply'])
            ->middleware('platform.permission:platform.support.manage');
        Route::post('support-tickets/{ticket}/status', [SupportTicketController::class, 'updateStatus'])
            ->middleware('platform.permission:platform.support.manage');

        // Announcements & Notifications
        Route::get('announcements', [PlatformCommunicationController::class, 'announcementsIndex'])
            ->middleware('platform.permission:platform.announcements.manage');
        Route::post('announcements', [PlatformCommunicationController::class, 'announcementStore'])
            ->middleware('platform.permission:platform.announcements.manage');
        Route::patch('announcements/{announcement}', [PlatformCommunicationController::class, 'announcementUpdate'])
            ->middleware('platform.permission:platform.announcements.manage');
        Route::get('notifications', [PlatformCommunicationController::class, 'notificationsIndex'])
            ->middleware('platform.permission:platform.announcements.manage');

        // Global Settings, Audit Logs, System Health
        Route::get('settings', [PlatformSettingsController::class, 'index'])
            ->middleware('platform.permission:platform.settings.configure');
        Route::post('settings', [PlatformSettingsController::class, 'update'])
            ->middleware('platform.permission:platform.settings.configure');
        Route::get('audit-logs', [PlatformSettingsController::class, 'auditLogs'])
            ->middleware('platform.permission:platform.audit_logs.view');
        Route::get('health', [PlatformSettingsController::class, 'systemHealth'])
            ->middleware('platform.permission:platform.health.view');
    });
});
