<?php

use App\Modules\Billing\Http\Controllers\BillingController;
use App\Modules\Accounting\Http\Controllers\AccountingController;
use App\Modules\Accounting\Http\Controllers\VendorAndInventoryController;
use App\Modules\Communication\Http\Controllers\CommunicationController;
use App\Modules\Communication\Http\Controllers\ComplaintController;
use App\Modules\Community\Http\Controllers\CommunityFeedController;
use App\Modules\Community\Http\Controllers\EventAndMarketplaceController;
use App\Modules\Gatekeeper\Http\Controllers\DeliveryGateController;
use App\Modules\Gatekeeper\Http\Controllers\DomesticHelpGateController;
use App\Modules\Gatekeeper\Http\Controllers\GateController;
use App\Modules\Gatekeeper\Http\Controllers\VehicleGateController;
use App\Modules\Gatekeeper\Http\Controllers\VisitorGateController;
use App\Modules\Integrations\Http\Controllers\IntegrationController;
use App\Modules\Operations\Http\Controllers\FacilityController;
use App\Modules\Operations\Http\Controllers\ParkingController;
use App\Modules\Operations\Http\Controllers\StaffOperationsController;
use App\Modules\Resident\Http\Controllers\ResidentPortalController;
use App\Modules\Society\Http\Controllers\BuildingController;
use App\Modules\Society\Http\Controllers\BulkImportController;
use App\Modules\Society\Http\Controllers\FamilyAndVehicleController;
use App\Modules\Society\Http\Controllers\FlatController;
use App\Modules\Society\Http\Controllers\ResidentController;
use App\Modules\Society\Http\Controllers\SocietyAuthController;
use App\Modules\Society\Http\Controllers\SocietyDashboardController;
use App\Modules\Society\Http\Controllers\SocietyMemberController;
use App\Modules\Society\Http\Controllers\SocietyNotificationController;
use App\Modules\Society\Http\Controllers\SocietyProfileController;
use App\Modules\Society\Http\Controllers\SocietyRoleController;
use App\Modules\Society\Http\Controllers\TenantController;
use Illuminate\Support\Facades\Route;

Route::prefix('society')->group(function (): void {
    // Public society portal authentication
    Route::prefix('auth')->group(function (): void {
        Route::post('login', [SocietyAuthController::class, 'login'])->middleware('throttle:auth-login');
    });

    // Authenticated user (pre-society-context selection)
    Route::middleware(['auth:sanctum'])->prefix('auth')->group(function (): void {
        Route::get('me', [SocietyAuthController::class, 'me']);
        Route::post('logout', [SocietyAuthController::class, 'logout']);
    });

    // Tenant-scoped + Granular RBAC protected routes (all 13 society roles)
    Route::middleware(['auth:sanctum', 'society.context'])->group(function (): void {
        // Role-tailored Dashboard & In-App Notifications
        Route::get('dashboard', [SocietyDashboardController::class, 'index'])
            ->middleware('society.permission:society.dashboard.view');
        Route::get('notifications', [SocietyNotificationController::class, 'index'])
            ->middleware('society.permission:society.dashboard.view');
        Route::post('notifications/{notification}/read', [SocietyNotificationController::class, 'markRead'])
            ->middleware('society.permission:society.dashboard.view');
        Route::post('notifications/read-all', [SocietyNotificationController::class, 'markAllRead'])
            ->middleware('society.permission:society.dashboard.view');
        Route::get('push/vapid-key', [SocietyNotificationController::class, 'vapidKey'])
            ->middleware('society.permission:society.dashboard.view');
        Route::post('push/subscribe', [SocietyNotificationController::class, 'subscribePush'])
            ->middleware('society.permission:society.dashboard.view');
        Route::post('push/unsubscribe', [SocietyNotificationController::class, 'unsubscribePush'])
            ->middleware('society.permission:society.dashboard.view');

        // Society Profile & Settings
        Route::get('profile', [SocietyProfileController::class, 'show'])
            ->middleware('society.permission:society.profile.view');
        Route::post('profile', [SocietyProfileController::class, 'update'])
            ->middleware('society.permission:society.profile.edit');
        Route::patch('profile', [SocietyProfileController::class, 'update'])
            ->middleware('society.permission:society.profile.edit');

        // Society Roles & Members
        Route::get('roles', [SocietyRoleController::class, 'roles'])
            ->middleware('society.permission:society.roles.view');
        Route::get('permissions', [SocietyRoleController::class, 'permissions'])
            ->middleware('society.permission:society.roles.view');
        Route::post('roles/{slug}/permissions', [SocietyRoleController::class, 'updateRolePermissions'])
            ->middleware('society.permission:society.roles.manage');

        Route::get('users', [SocietyMemberController::class, 'index'])
            ->middleware('society.permission:society.users.view');
        Route::post('users', [SocietyMemberController::class, 'store'])
            ->middleware('society.permission:society.users.manage');
        Route::patch('users/{membershipId}', [SocietyMemberController::class, 'update'])
            ->middleware('society.permission:society.users.manage');

        // Buildings, Wings & Floors
        Route::get('buildings', [BuildingController::class, 'index'])
            ->middleware('society.permission:society.buildings.view');
        Route::post('buildings', [BuildingController::class, 'store'])
            ->middleware('society.permission:society.buildings.manage');
        Route::patch('buildings/{building}', [BuildingController::class, 'update'])
            ->middleware('society.permission:society.buildings.manage');
        Route::post('buildings/{building}/wings', [BuildingController::class, 'storeWing'])
            ->middleware('society.permission:society.buildings.manage');
        Route::post('buildings/{building}/floors', [BuildingController::class, 'storeFloor'])
            ->middleware('society.permission:society.buildings.manage');

        // Flats & Ownership Transfer
        Route::get('flats', [FlatController::class, 'index'])
            ->middleware('society.permission:society.flats.view');
        Route::post('flats', [FlatController::class, 'store'])
            ->middleware('society.permission:society.flats.create');
        Route::get('flats/{flat}', [FlatController::class, 'show'])
            ->middleware('society.permission:society.flats.view');
        Route::patch('flats/{flat}', [FlatController::class, 'update'])
            ->middleware('society.permission:society.flats.edit');
        Route::post('flats/{flat}/transfer-ownership', [FlatController::class, 'transferOwnership'])
            ->middleware('society.permission:society.flats.transfer');

        // Residents
        Route::get('residents', [ResidentController::class, 'index'])
            ->middleware('society.permission:society.residents.view');
        Route::post('residents', [ResidentController::class, 'store'])
            ->middleware('society.permission:society.residents.manage');
        Route::get('residents/{resident}', [ResidentController::class, 'show'])
            ->middleware('society.permission:society.residents.view');
        Route::patch('residents/{resident}', [ResidentController::class, 'update'])
            ->middleware('society.permission:society.residents.manage');
        Route::post('residents/{resident}/verify', [ResidentController::class, 'verify'])
            ->middleware('society.permission:society.residents.verify');
        Route::post('residents/{resident}/status', [ResidentController::class, 'toggleStatus'])
            ->middleware('society.permission:society.residents.manage');
        Route::post('residents/{resident}/create-login', [ResidentController::class, 'createLogin'])
            ->middleware('society.permission:society.users.manage');
        Route::get('residents/{resident}/photo', [ResidentController::class, 'downloadPhoto'])
            ->middleware('society.permission:society.residents.view');

        // Tenants & Private Tenant Documents
        Route::get('tenants', [TenantController::class, 'index'])
            ->middleware('society.permission:society.tenants.view');
        Route::post('tenants', [TenantController::class, 'store'])
            ->middleware('society.permission:society.tenants.manage');
        Route::post('tenants/{tenant}/approve', [TenantController::class, 'approve'])
            ->middleware('society.permission:society.tenants.approve');
        Route::post('tenants/{tenant}/renew', [TenantController::class, 'renew'])
            ->middleware('society.permission:society.tenants.manage');
        Route::post('tenants/{tenant}/move-out', [TenantController::class, 'moveOut'])
            ->middleware('society.permission:society.tenants.manage');
        Route::get('tenants/{tenant}/documents', [TenantController::class, 'documents'])
            ->middleware('society.permission:society.tenants.documents');
        Route::post('tenants/{tenant}/documents', [TenantController::class, 'uploadDocument'])
            ->middleware('society.permission:society.tenants.documents');
        Route::get('tenants/{tenant}/documents/{document}/download', [TenantController::class, 'downloadDocument'])
            ->middleware('society.permission:society.tenants.documents');

        // Family Members & Vehicles
        Route::get('family-members', [FamilyAndVehicleController::class, 'familyIndex'])
            ->middleware('society.permission:society.family.view');
        Route::post('family-members', [FamilyAndVehicleController::class, 'familyStore'])
            ->middleware('society.permission:society.family.manage');
        Route::patch('family-members/{familyMember}', [FamilyAndVehicleController::class, 'familyUpdate'])
            ->middleware('society.permission:society.family.manage');

        Route::get('vehicles', [FamilyAndVehicleController::class, 'vehicleIndex'])
            ->middleware('society.permission:society.vehicles.view');
        Route::post('vehicles', [FamilyAndVehicleController::class, 'vehicleStore'])
            ->middleware('society.permission:society.vehicles.manage');
        Route::patch('vehicles/{vehicle}', [FamilyAndVehicleController::class, 'vehicleUpdate'])
            ->middleware('society.permission:society.vehicles.manage');

        // Bulk Import (CSV / XLSX)
        Route::get('bulk-imports', [BulkImportController::class, 'index'])
            ->middleware('society.permission:society.bulk_imports.manage');
        Route::get('bulk-imports/template/{type}', [BulkImportController::class, 'template'])
            ->middleware('society.permission:society.bulk_imports.manage');
        Route::post('bulk-imports', [BulkImportController::class, 'import'])
            ->middleware('society.permission:society.bulk_imports.manage');
        Route::get('bulk-imports/{bulkImport}', [BulkImportController::class, 'show'])
            ->middleware('society.permission:society.bulk_imports.manage');

        // Phase 4: Gatekeeper & Visitor Management
        Route::get('gates', [GateController::class, 'index'])
            ->middleware('society.permission:society.visitors.view');
        Route::post('gates', [GateController::class, 'store'])
            ->middleware('society.permission:society.buildings.manage|society.visitors.manage');
        Route::get('gate/flats', [GateController::class, 'flatLookup'])
            ->middleware('society.permission:society.flats.view');
        Route::get('guard-shifts', [GateController::class, 'shifts'])
            ->middleware('society.permission:society.staff.attendance|society.visitors.manage');
        Route::post('guard-shifts/start', [GateController::class, 'startShift'])
            ->middleware('society.permission:society.staff.attendance');
        Route::post('guard-shifts/{shift}/end', [GateController::class, 'endShift'])
            ->middleware('society.permission:society.staff.attendance|society.staff.manage');

        Route::get('visitors', [VisitorGateController::class, 'index'])
            ->middleware('society.permission:society.visitors.view');
        Route::get('visitors/directory', [VisitorGateController::class, 'directory'])
            ->middleware('society.permission:society.visitors.checkin|society.visitors.manage');
        Route::get('visitors/overstays', [VisitorGateController::class, 'overstays'])
            ->middleware('society.permission:society.visitors.checkin|society.visitors.manage');
        Route::post('visitors/check-in', [VisitorGateController::class, 'checkIn'])
            ->middleware('society.permission:society.visitors.checkin|society.visitors.manage');
        Route::post('visitors/offline-sync', [VisitorGateController::class, 'offlineSync'])
            ->middleware('society.permission:society.visitors.checkin|society.visitors.manage');
        Route::post('visitors/{entry}/approve', [VisitorGateController::class, 'approve'])
            ->middleware('society.permission:society.visitors.approve|society.visitors.manage');
        Route::post('visitors/{entry}/reject', [VisitorGateController::class, 'reject'])
            ->middleware('society.permission:society.visitors.approve|society.visitors.manage');
        Route::post('visitors/{entry}/check-out', [VisitorGateController::class, 'checkOut'])
            ->middleware('society.permission:society.visitors.checkin|society.visitors.manage');

        Route::get('visitor-passes', [VisitorGateController::class, 'passes'])
            ->middleware('society.permission:society.visitors.view');
        Route::post('visitor-passes', [VisitorGateController::class, 'storePass'])
            ->middleware('society.permission:society.visitors.approve|society.visitors.manage');
        Route::post('visitor-passes/{pass}/cancel', [VisitorGateController::class, 'cancelPass'])
            ->middleware('society.permission:society.visitors.approve|society.visitors.manage');

        Route::get('deliveries', [DeliveryGateController::class, 'index'])
            ->middleware('society.permission:society.deliveries.view');
        Route::post('deliveries', [DeliveryGateController::class, 'store'])
            ->middleware('society.permission:society.deliveries.manage');
        Route::post('deliveries/{delivery}/collect', [DeliveryGateController::class, 'collect'])
            ->middleware('society.permission:society.deliveries.manage');

        Route::get('domestic-help', [DomesticHelpGateController::class, 'index'])
            ->middleware('society.permission:society.domestic_help.view');
        Route::post('domestic-help', [DomesticHelpGateController::class, 'store'])
            ->middleware('society.permission:society.domestic_help.manage');
        Route::get('domestic-help/attendance', [DomesticHelpGateController::class, 'attendance'])
            ->middleware('society.permission:society.domestic_help.view');
        Route::post('domestic-help/{worker}/check-in', [DomesticHelpGateController::class, 'checkIn'])
            ->middleware('society.permission:society.domestic_help.checkin|society.domestic_help.manage');
        Route::post('domestic-help/{worker}/check-out', [DomesticHelpGateController::class, 'checkOut'])
            ->middleware('society.permission:society.domestic_help.checkin|society.domestic_help.manage');
        Route::patch('domestic-help/{worker}/status', [DomesticHelpGateController::class, 'toggleStatus'])
            ->middleware('society.permission:society.domestic_help.manage');

        Route::get('vehicle-logs', [VehicleGateController::class, 'index'])
            ->middleware('society.permission:society.vehicles.view');
        Route::post('vehicle-logs/entry', [VehicleGateController::class, 'entry'])
            ->middleware('society.permission:society.visitors.checkin|society.vehicles.manage');
        Route::post('vehicle-logs/{log}/exit', [VehicleGateController::class, 'exit'])
            ->middleware('society.permission:society.visitors.checkin|society.vehicles.manage');

        // Phase 5: Resident Mobile Portal & Move-In / Move-Out Requests
        Route::prefix('resident')->group(function (): void {
            Route::get('household', [ResidentPortalController::class, 'household'])
                ->middleware('society.permission:society.flats.view');
            Route::post('family-members', [ResidentPortalController::class, 'addFamilyMember'])
                ->middleware('society.permission:society.family.manage');
            Route::post('vehicles', [ResidentPortalController::class, 'addVehicle'])
                ->middleware('society.permission:society.vehicles.manage');
            Route::post('pets', [ResidentPortalController::class, 'storePet'])
                ->middleware('society.permission:society.family.manage');
            Route::get('preferences', [ResidentPortalController::class, 'preferences'])
                ->middleware('society.permission:society.flats.view');
            Route::patch('preferences', [ResidentPortalController::class, 'updatePreferences'])
                ->middleware('society.permission:society.flats.view');
            Route::get('directory', [ResidentPortalController::class, 'directory'])
                ->middleware('society.permission:society.flats.view');
            Route::get('dues', [ResidentPortalController::class, 'duesSummary'])
                ->middleware('society.permission:society.billing.view');
            Route::get('move-requests', [ResidentPortalController::class, 'myMoveRequests'])
                ->middleware('society.permission:society.flats.view');
            Route::post('move-requests', [ResidentPortalController::class, 'storeMoveRequest'])
                ->middleware('society.permission:society.flats.view');
        });

        Route::get('move-requests', [ResidentPortalController::class, 'adminMoveRequests'])
            ->middleware('society.permission:society.residents.view');
        Route::post('move-requests/{moveRequest}/review', [ResidentPortalController::class, 'reviewMoveRequest'])
            ->middleware('society.permission:society.residents.manage|society.tenants.approve');

        // Phase 6: Maintenance Billing & Payments
        Route::prefix('billing')->group(function (): void {
            Route::get('charge-heads', [BillingController::class, 'chargeHeads'])
                ->middleware('society.permission:society.billing.view');
            Route::post('charge-heads', [BillingController::class, 'storeChargeHead'])
                ->middleware('society.permission:society.billing.manage');

            Route::get('invoices', [BillingController::class, 'invoices'])
                ->middleware('society.permission:society.billing.view');
            Route::post('invoices/generate', [BillingController::class, 'generate'])
                ->middleware('society.permission:society.billing.manage');
            Route::post('invoices/apply-late-fees', [BillingController::class, 'applyLateFees'])
                ->middleware('society.permission:society.billing.manage');
            Route::get('invoices/{invoice}', [BillingController::class, 'showInvoice'])
                ->middleware('society.permission:society.billing.view');
            Route::get('invoices/{invoice}/download', [BillingController::class, 'downloadInvoice'])
                ->middleware('society.permission:society.billing.view');
            Route::post('invoices/{invoice}/gateway-order', [BillingController::class, 'createGatewayOrder'])
                ->middleware('society.permission:society.billing.view');
            Route::post('invoices/{invoice}/payments', [BillingController::class, 'recordPayment'])
                ->middleware('society.permission:society.billing.view|society.payments.record');

            Route::get('payments', [BillingController::class, 'payments'])
                ->middleware('society.permission:society.billing.view');
            Route::post('payments/{payment}/verify', [BillingController::class, 'verifyPayment'])
                ->middleware('society.permission:society.payments.record');

            Route::get('reports/ageing', [BillingController::class, 'ageingReport'])
                ->middleware('society.permission:society.reports.view|society.billing.manage');
        });

        // Phase 7: Helpdesk Complaints, Notices, Polls & Discussions
        Route::prefix('complaints')->group(function (): void {
            Route::get('/', [ComplaintController::class, 'index'])
                ->middleware('society.permission:society.complaints.view');
            Route::post('/', [ComplaintController::class, 'store'])
                ->middleware('society.permission:society.complaints.create|society.complaints.assign');
            Route::post('escalate-overdue', [ComplaintController::class, 'escalateOverdue'])
                ->middleware('society.permission:society.complaints.assign');
            Route::get('{complaint}', [ComplaintController::class, 'show'])
                ->middleware('society.permission:society.complaints.view');
            Route::post('{complaint}/assign', [ComplaintController::class, 'assign'])
                ->middleware('society.permission:society.complaints.assign');
            Route::post('{complaint}/status', [ComplaintController::class, 'updateStatus'])
                ->middleware('society.permission:society.complaints.resolve|society.complaints.assign|society.complaints.create');
            Route::post('{complaint}/comments', [ComplaintController::class, 'addComment'])
                ->middleware('society.permission:society.complaints.view');
        });

        Route::get('notices', [CommunicationController::class, 'notices'])
            ->middleware('society.permission:society.notices.view');
        Route::post('notices', [CommunicationController::class, 'storeNotice'])
            ->middleware('society.permission:society.notices.manage');
        Route::post('notices/{notice}/acknowledge', [CommunicationController::class, 'acknowledgeNotice'])
            ->middleware('society.permission:society.notices.view');

        Route::get('polls', [CommunicationController::class, 'polls'])
            ->middleware('society.permission:society.notices.view');
        Route::post('polls', [CommunicationController::class, 'storePoll'])
            ->middleware('society.permission:society.notices.manage');
        Route::post('polls/{poll}/vote', [CommunicationController::class, 'votePoll'])
            ->middleware('society.permission:society.notices.view');
        Route::post('polls/{poll}/close', [CommunicationController::class, 'closePoll'])
            ->middleware('society.permission:society.notices.manage');

        Route::get('discussions', [CommunicationController::class, 'threads'])
            ->middleware('society.permission:society.notices.view');
        Route::post('discussions', [CommunicationController::class, 'storeThread'])
            ->middleware('society.permission:society.notices.view');
        Route::get('discussions/{thread}/posts', [CommunicationController::class, 'threadPosts'])
            ->middleware('society.permission:society.notices.view');
        Route::post('discussions/{thread}/posts', [CommunicationController::class, 'addThreadPost'])
            ->middleware('society.permission:society.notices.view');

        // Phase 8: Parking, Staff Operations & Facility Bookings
        Route::prefix('parking')->group(function (): void {
            Route::get('slots', [ParkingController::class, 'slots'])
                ->middleware('society.permission:society.parking.view');
            Route::post('slots', [ParkingController::class, 'storeSlot'])
                ->middleware('society.permission:society.parking.manage');
            Route::get('allocations', [ParkingController::class, 'allocations'])
                ->middleware('society.permission:society.parking.view');
            Route::post('slots/{slot}/allocate', [ParkingController::class, 'allocate'])
                ->middleware('society.permission:society.parking.manage');
            Route::post('allocations/{allocation}/release', [ParkingController::class, 'release'])
                ->middleware('society.permission:society.parking.manage');
        });

        Route::prefix('staff')->group(function (): void {
            Route::get('my-profile', [StaffOperationsController::class, 'myProfile'])
                ->middleware('society.permission:society.staff.attendance|society.staff.view');
            Route::get('members', [StaffOperationsController::class, 'index'])
                ->middleware('society.permission:society.staff.view');
            Route::post('members', [StaffOperationsController::class, 'store'])
                ->middleware('society.permission:society.staff.manage');
            Route::patch('members/{staffMember}', [StaffOperationsController::class, 'update'])
                ->middleware('society.permission:society.staff.manage');
            Route::get('attendances', [StaffOperationsController::class, 'attendances'])
                ->middleware('society.permission:society.staff.view|society.staff.attendance');
            Route::post('members/{staffMember}/attendance', [StaffOperationsController::class, 'markAttendance'])
                ->middleware('society.permission:society.staff.attendance|society.staff.manage');
            Route::get('leaves', [StaffOperationsController::class, 'leaves'])
                ->middleware('society.permission:society.staff.view|society.staff.attendance');
            Route::post('leaves', [StaffOperationsController::class, 'requestLeave'])
                ->middleware('society.permission:society.staff.attendance|society.staff.manage');
            Route::post('leaves/{leave}/review', [StaffOperationsController::class, 'reviewLeave'])
                ->middleware('society.permission:society.staff.manage');
        });

        Route::prefix('facilities')->group(function (): void {
            Route::get('/', [FacilityController::class, 'index'])
                ->middleware('society.permission:society.facilities.view');
            Route::post('/', [FacilityController::class, 'store'])
                ->middleware('society.permission:society.facilities.manage');
            Route::get('bookings', [FacilityController::class, 'bookings'])
                ->middleware('society.permission:society.facilities.view');
            Route::post('{facility}/book', [FacilityController::class, 'book'])
                ->middleware('society.permission:society.facilities.book|society.facilities.manage');
            Route::post('bookings/{booking}/review', [FacilityController::class, 'reviewBooking'])
                ->middleware('society.permission:society.facilities.manage');
            Route::post('bookings/{booking}/cancel', [FacilityController::class, 'cancelBooking'])
                ->middleware('society.permission:society.facilities.book|society.facilities.manage');
        });

        // Phase 9: Accounting, Vendors, Purchases, Inventory & Assets
        Route::prefix('accounting')->group(function (): void {
            Route::get('accounts', [AccountingController::class, 'accounts'])
                ->middleware('society.permission:society.accounting.view');
            Route::post('accounts', [AccountingController::class, 'storeAccount'])
                ->middleware('society.permission:society.accounting.manage');
            Route::get('journals', [AccountingController::class, 'journals'])
                ->middleware('society.permission:society.accounting.view');
            Route::post('journals', [AccountingController::class, 'storeJournal'])
                ->middleware('society.permission:society.accounting.manage');
            Route::post('journals/{entry}/reverse', [AccountingController::class, 'reverseJournal'])
                ->middleware('society.permission:society.accounting.manage');

            Route::get('expenses', [AccountingController::class, 'expenses'])
                ->middleware('society.permission:society.accounting.view');
            Route::post('expenses', [AccountingController::class, 'storeExpense'])
                ->middleware('society.permission:society.accounting.manage');
            Route::post('expenses/{expense}/pay', [AccountingController::class, 'payExpense'])
                ->middleware('society.permission:society.accounting.manage');

            Route::get('reports', [AccountingController::class, 'reports'])
                ->middleware('society.permission:society.accounting.view|society.reports.view');

            Route::get('vendors', [VendorAndInventoryController::class, 'vendors'])
                ->middleware('society.permission:society.accounting.view|society.assets.view');
            Route::post('vendors', [VendorAndInventoryController::class, 'storeVendor'])
                ->middleware('society.permission:society.accounting.manage|society.assets.manage');

            Route::get('purchase-orders', [VendorAndInventoryController::class, 'purchaseOrders'])
                ->middleware('society.permission:society.accounting.view|society.assets.view');
            Route::post('purchase-orders', [VendorAndInventoryController::class, 'storePurchaseOrder'])
                ->middleware('society.permission:society.accounting.manage|society.assets.manage');
            Route::post('purchase-orders/{purchaseOrder}/receive-grn', [VendorAndInventoryController::class, 'receiveGrn'])
                ->middleware('society.permission:society.accounting.manage|society.assets.manage');
        });

        Route::get('inventory/items', [VendorAndInventoryController::class, 'inventoryItems'])
            ->middleware('society.permission:society.assets.view');
        Route::post('inventory/items', [VendorAndInventoryController::class, 'storeInventoryItem'])
            ->middleware('society.permission:society.assets.manage');
        Route::post('inventory/items/{item}/transactions', [VendorAndInventoryController::class, 'recordStockTransaction'])
            ->middleware('society.permission:society.assets.manage');

        Route::get('assets', [VendorAndInventoryController::class, 'assets'])
            ->middleware('society.permission:society.assets.view');
        Route::post('assets', [VendorAndInventoryController::class, 'storeAsset'])
            ->middleware('society.permission:society.assets.manage');
        Route::patch('assets/{asset}', [VendorAndInventoryController::class, 'updateAsset'])
            ->middleware('society.permission:society.assets.manage');

        // Phase 10: Community Feed, Society Events, Marketplace & Local Services
        Route::prefix('community')->group(function (): void {
            Route::get('posts', [CommunityFeedController::class, 'posts'])
                ->middleware('society.permission:society.notices.view');
            Route::post('posts', [CommunityFeedController::class, 'storePost'])
                ->middleware('society.permission:society.notices.view');
            Route::post('posts/{post}/like', [CommunityFeedController::class, 'toggleLike'])
                ->middleware('society.permission:society.notices.view');
            Route::post('posts/{post}/comments', [CommunityFeedController::class, 'comment'])
                ->middleware('society.permission:society.notices.view');
            Route::post('posts/{post}/moderate', [CommunityFeedController::class, 'moderatePost'])
                ->middleware('society.permission:society.notices.manage');

            Route::get('events', [EventAndMarketplaceController::class, 'events'])
                ->middleware('society.permission:society.notices.view');
            Route::post('events', [EventAndMarketplaceController::class, 'storeEvent'])
                ->middleware('society.permission:society.notices.manage');
            Route::post('events/{event}/rsvp', [EventAndMarketplaceController::class, 'rsvpEvent'])
                ->middleware('society.permission:society.notices.view');
            Route::post('events/{event}/expenses', [EventAndMarketplaceController::class, 'recordEventExpense'])
                ->middleware('society.permission:society.notices.manage');

            Route::get('marketplace', [EventAndMarketplaceController::class, 'listings'])
                ->middleware('society.permission:society.notices.view');
            Route::post('marketplace', [EventAndMarketplaceController::class, 'storeListing'])
                ->middleware('society.permission:society.notices.view');
            Route::patch('marketplace/{listing}', [EventAndMarketplaceController::class, 'updateListingStatus'])
                ->middleware('society.permission:society.notices.view');

            Route::get('service-providers', [EventAndMarketplaceController::class, 'serviceProviders'])
                ->middleware('society.permission:society.notices.view');
            Route::post('service-providers', [EventAndMarketplaceController::class, 'storeServiceProvider'])
                ->middleware('society.permission:society.notices.view');
            Route::post('service-providers/{provider}/verify', [EventAndMarketplaceController::class, 'verifyServiceProvider'])
                ->middleware('society.permission:society.notices.manage');
        });

        // Phase 11: External Integrations, Gateway Reconciliation & Hardening
        Route::prefix('integrations')->group(function (): void {
            Route::get('overview', [IntegrationController::class, 'overview'])
                ->middleware('society.permission:society.profile.edit|society.reports.view');
            Route::post('configs', [IntegrationController::class, 'upsertConfig'])
                ->middleware('society.permission:society.profile.edit');
            Route::post('dispatch', [IntegrationController::class, 'sendDispatch'])
                ->middleware('society.permission:society.notices.manage|society.profile.edit');
            Route::get('reconcile-payments', [IntegrationController::class, 'reconcilePayments'])
                ->middleware('society.permission:society.billing.manage|society.reports.view');
            Route::post('hardware', [IntegrationController::class, 'registerHardwareDevice'])
                ->middleware('society.permission:society.profile.edit');
            Route::get('hardening-status', [IntegrationController::class, 'hardeningStatus'])
                ->middleware('society.permission:society.profile.edit|society.reports.view');
        });
    });
});
