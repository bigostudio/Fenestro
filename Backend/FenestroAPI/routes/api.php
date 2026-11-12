<?php

use App\Http\Controllers\WhatsappWebhookController;
use App\Http\Controllers\Admin\ActionHubController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\ArchiveController;
use App\Http\Controllers\Admin\CnsDashboardController;
use App\Http\Controllers\Admin\InventoryStockController;
use App\Http\Controllers\Admin\LeadController as AdminLeadController;
use App\Http\Controllers\Admin\ReceivablesController;
use App\Http\Controllers\Admin\OrderManagementController;
use App\Http\Controllers\Admin\PartnerApplicationController;
use App\Http\Controllers\Admin\PartnerCommonCodeController;
use App\Http\Controllers\Admin\OpsDisplayAccessController;
use App\Http\Controllers\Admin\PartnerController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\CommissionPaymentController;
use App\Http\Controllers\Admin\PartnerOfferController;
use App\Http\Controllers\Partner\CommissionController as PartnerCommissionController;
use App\Http\Controllers\Auth\AdminAuthController;
use App\Http\Controllers\Display\OperationsDisplayController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\MeasurementController;
use App\Support\AdminReports;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Auth Routes (Public) — Referral Partners (SMS/OTP)
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::post('/register',   [AuthController::class, 'register'])->middleware('throttle:partner-register');
    Route::post('/send-otp',   [AuthController::class, 'sendOtp'])->middleware('throttle:partner-send-otp');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:partner-verify-otp');
});

/*
|--------------------------------------------------------------------------
| Admin Auth Routes (Public) — Email/Password
|--------------------------------------------------------------------------
*/
// No public admin registration or self-service reset: admins are provisioned
// with `php artisan admin:create` / `php artisan admin:reset-password`.
Route::prefix('admin/auth')->group(function () {
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:admin-login');
});

/*
|--------------------------------------------------------------------------
| Auth Routes (Protected)
|--------------------------------------------------------------------------
*/
// partner_session: a session opened with a temporary access code ends when that code is revoked.
Route::middleware(['auth:api', 'partner_session'])->prefix('auth')->group(function () {
    Route::post('/logout',  [AuthController::class, 'logout']);
    Route::get('/me',       [AuthController::class, 'me']);
    Route::post('/refresh', [AuthController::class, 'refresh']);
});

/*
|--------------------------------------------------------------------------
| Admin Routes (Protected — admin role required)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:api', 'admin'])->prefix('admin')->group(function () {
    Route::get('/partners/approved',         [PartnerController::class, 'approved']);
    Route::get('/partners/pending',          [PartnerController::class, 'pending']);
    Route::patch('/partners/{user}/status', [PartnerController::class, 'updateStatus']);
    // ONE common partner access code for all approved partners (shown once on generation; stored hashed).
    Route::get('/partner-common-code',    [PartnerCommonCodeController::class, 'show']);
    Route::post('/partner-common-code',   [PartnerCommonCodeController::class, 'store'])->middleware('throttle:10,1,partner-common-code');
    Route::delete('/partner-common-code', [PartnerCommonCodeController::class, 'destroy']);
    // Settings → TV Display Access: the admin-chosen Operations Dashboard TV key (hashed for checks, encrypted for Show).
    Route::get('/ops-display-access',     [OpsDisplayAccessController::class, 'show']);
    Route::put('/ops-display-access',     [OpsDisplayAccessController::class, 'update'])->middleware('throttle:10,1,ops-display-access');
    Route::get('/ops-display-access/key', [OpsDisplayAccessController::class, 'reveal'])->middleware('throttle:20,1,ops-display-access-show');
    Route::delete('/ops-display-access',  [OpsDisplayAccessController::class, 'destroy']);
    // The signed-in administrator's own referral-partner application (same account and number).
    Route::get('/partner-application',  [PartnerApplicationController::class, 'show']);
    Route::post('/partner-application', [PartnerApplicationController::class, 'store'])->middleware('throttle:10,1,partner-application');

    Route::get('/measurements',              [MeasurementController::class, 'index']);

    // Partner offers (catalogue + per-partner assignments with history) and commission paid to partners.
    Route::get('/partner-offers',                     [PartnerOfferController::class, 'index']);
    Route::post('/partner-offers',                    [PartnerOfferController::class, 'store']);
    Route::put('/partner-offers/{offer}',             [PartnerOfferController::class, 'update'])->whereNumber('offer');
    Route::get('/partner-offers/assignments',         [PartnerOfferController::class, 'assignments']);
    Route::get('/partners/{user}/offers',             [PartnerOfferController::class, 'partnerOffers'])->whereNumber('user');
    Route::post('/partners/{user}/offers',            [PartnerOfferController::class, 'assign'])->whereNumber('user');
    Route::post('/partners/{user}/offers/end',        [PartnerOfferController::class, 'end'])->whereNumber('user');
    Route::get('/commission-payments',                [CommissionPaymentController::class, 'index']);
    Route::get('/commission-payments/payable',        [CommissionPaymentController::class, 'payable']);
    Route::post('/commission-payments',               [CommissionPaymentController::class, 'store'])->middleware('throttle:30,1,commission-payments');
    Route::post('/commission-payments/{payment}/void', [CommissionPaymentController::class, 'void'])->whereNumber('payment');

    // Admin accounts (Settings → Admin users) and own account (Settings → Account)
    Route::get('/users',            [AdminUserController::class, 'index']);
    Route::post('/users',           [AdminUserController::class, 'store']);
    Route::patch('/users/{user}',   [AdminUserController::class, 'update']);
    Route::patch('/users/{user}/phone', [AdminUserController::class, 'updatePhone']); // any admin's mobile number, incl. your own
    Route::put('/profile',          [AdminUserController::class, 'updateProfile']);
    Route::put('/profile/password', [AdminUserController::class, 'updatePassword'])->middleware('throttle:6,1');

    // Export report (PDF / Excel drawn in the browser from this read-only data)
    Route::get('/reports/{type}', [ReportController::class, 'show'])
        ->whereIn('type', AdminReports::TYPES)
        ->middleware('throttle:30,1,reports'); // own counter, not shared with other limited routes

    // Fenestro → Leads (14 statuses, RAG, Lead IDs, assignment, scheduling, WhatsApp drafts; history in lead_events)
    Route::prefix('leads')->middleware('throttle:120,1,admin-leads')->group(function () {
        Route::get('/config',            [AdminLeadController::class, 'config']);
        Route::get('/',                  [AdminLeadController::class, 'index']);
        Route::post('/',                 [AdminLeadController::class, 'store']);
        Route::get('/linkable-orders',   [AdminLeadController::class, 'linkableOrders']); // projects a referral can be linked to
        Route::get('/{lead}',            [AdminLeadController::class, 'show'])->whereNumber('lead');
        Route::put('/{lead}',            [AdminLeadController::class, 'update'])->whereNumber('lead');
        Route::get('/{lead}/history',    [AdminLeadController::class, 'history'])->whereNumber('lead');
        Route::post('/{lead}/whatsapp',  [AdminLeadController::class, 'whatsapp'])->whereNumber('lead');
    });

    // Workspace → Action Hub (appointments; every save is audited in action_hub_events)
    Route::prefix('action-hub')->middleware('throttle:120,1,action-hub')->group(function () {
        Route::get('/actions',                  [ActionHubController::class, 'index']);
        Route::post('/actions',                 [ActionHubController::class, 'store']);
        Route::put('/actions/{action}',         [ActionHubController::class, 'update'])->whereNumber('action');
        Route::get('/actions/{action}/history', [ActionHubController::class, 'history'])->whereNumber('action');
        Route::get('/actions/{action}/whatsapp',  [ActionHubController::class, 'whatsappPreview'])->whereNumber('action'); // sends nothing
        Route::post('/actions/{action}/whatsapp', [ActionHubController::class, 'sendWhatsapp'])->whereNumber('action');
        Route::post('/actions/{action}/ticket',   [ActionHubController::class, 'createTicket'])->whereNumber('action'); // older eligible actions; sends nothing
        Route::post('/holidays',                [ActionHubController::class, 'storeHoliday']);
        Route::delete('/holidays/{holiday}',    [ActionHubController::class, 'destroyHoliday'])->whereNumber('holiday');
    });
});

/*
|--------------------------------------------------------------------------
| Order Management (Protected — admin role required)
|--------------------------------------------------------------------------
*/
// Prestige Ventures – Operations Dashboard (TV display, /dashboard/display). Read-only; no admin login.
// The TV signs in once with the display key from Settings → TV Display Access and then uses only its session
// token (header X-Display-Session). Key attempts are limited separately (ops-display-signin).
Route::middleware('throttle:ops-display-signin')->post('/display/session', [OperationsDisplayController::class, 'open']);
Route::middleware(['throttle:ops-display', 'ops_display'])->group(function () {
    Route::get('/display/session',    [OperationsDisplayController::class, 'check']);
    Route::delete('/display/session', [OperationsDisplayController::class, 'close']);
    Route::get('/display/operations', [OperationsDisplayController::class, 'index']);
});

Route::middleware(['auth:api', 'admin'])->prefix('admin/order-management')->group(function () {
    Route::get('/data', [OrderManagementController::class, 'index']);
    // CNS Dashboard: red / orange overview of Production Readiness, Receivables, Action Hub and Inventory (read-only).
    Route::get('/cns-dashboard', [CnsDashboardController::class, 'index']);

    Route::post('/orders',          [OrderManagementController::class, 'storeOrder']);
    Route::put('/orders/{code}',    [OrderManagementController::class, 'updateOrder']);

    Route::post('/inventory',       [OrderManagementController::class, 'storeInventory']);
    Route::put('/inventory/{code}', [OrderManagementController::class, 'updateInventory']);
    // Edit profile: code / item description / unit only (never stock, cost or usage).
    Route::put('/inventory/{code}/profile', [OrderManagementController::class, 'updateInventoryProfile']);
    // Delete Profile Code: only codes with no project usage and no stock history (confirmed by typing the code).
    Route::get('/inventory/{code}/delete-check', [OrderManagementController::class, 'inventoryDeleteCheck']);
    Route::delete('/inventory/{code}',           [OrderManagementController::class, 'destroyInventory']);

    Route::post('/orders/{code}/installation-date', [OrderManagementController::class, 'setInstallationDate']);
    Route::get('/orders/{code}/abort-summary',      [OrderManagementController::class, 'abortSummary']);
    Route::post('/orders/{code}/abort',             [OrderManagementController::class, 'abortProject']);
    Route::post('/orders/{code}/write-off',         [OrderManagementController::class, 'writeOff']); // Receivables → Write Off
    // Delete Project: only projects with no payment/refund/statement/inventory history (confirmed by typing the ID).
    Route::get('/orders/{code}/delete-check',       [OrderManagementController::class, 'deleteCheck']);
    Route::delete('/orders/{code}',                 [OrderManagementController::class, 'destroyOrder']);

    // Archive: completed (PROJECT COMPLETED) projects, read-only
    Route::get('/archive',                  [ArchiveController::class, 'index']);

    // Receivables (read-only) and payment statements
    Route::get('/receivables',              [ReceivablesController::class, 'index']);
    Route::post('/receivables/statements',  [ReceivablesController::class, 'statements']);
    Route::post('/receivables/reminders',   [ReceivablesController::class, 'reminders']); // read-only: messages to send by hand
    Route::post('/receivables/statements/{code}/whatsapp', [ReceivablesController::class, 'sendStatement']);
    Route::get('/whatsapp/status',          [ReceivablesController::class, 'whatsappStatus']);
    Route::post('/receivables/statements/deliveries', [ReceivablesController::class, 'deliveries']);

    // Inventory → Add Stock / Bulk Data
    Route::post('/inventory-stock/add',     [InventoryStockController::class, 'add']);
    Route::post('/inventory-stock/bulk',    [InventoryStockController::class, 'bulk']);

});

/*
|--------------------------------------------------------------------------
| Lead Routes
|--------------------------------------------------------------------------
*/

// Approved partner: submit a lead
Route::middleware(['auth:api', 'partner_session', 'approved_partner'])->group(function () {
    Route::post('/leads', [LeadController::class, 'store']);
});

// Approved partner (partner session): My Offers, My Referrals and commission payments — read-only, own records only.
Route::middleware(['auth:api', 'partner_session', 'approved_partner'])->prefix('partner')->group(function () {
    Route::get('/offer',               [PartnerCommissionController::class, 'offer']);
    Route::get('/dashboard',           [PartnerCommissionController::class, 'dashboard']);
    Route::get('/referrals',           [PartnerCommissionController::class, 'referrals']);
    Route::get('/commission-payments', [PartnerCommissionController::class, 'payments']);
});

// Admin / internal team: view all leads; approved partner: view own leads
Route::middleware(['auth:api', 'partner_session'])->group(function () {
    Route::get('/leads', [LeadController::class, 'index']);
});

// Admin / internal team: delete a lead (cascades to its measurements/apertures)
Route::middleware(['auth:api', 'internal'])->group(function () {
    Route::delete('/leads/{lead}', [LeadController::class, 'destroy']);
});

/*
|--------------------------------------------------------------------------
| Measurement Routes (Protected)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:api', 'internal'])->group(function () {
    Route::post('/measurements',                              [MeasurementController::class, 'store']);
    Route::put('/measurements/{measurement}',                 [MeasurementController::class, 'update']);
    Route::get('/measurements/{measurement}',                 [MeasurementController::class, 'show']);
    Route::get('/measurements/{measurement}/export/excel',    [MeasurementController::class, 'exportExcel']);
});

/*
|--------------------------------------------------------------------------
| WhatsApp Cloud API webhook (delivery statuses for Send Statement)
|--------------------------------------------------------------------------
| Called by Meta, not by the admin site: GET verifies the subscription with
| WHATSAPP_VERIFY_TOKEN; POST is accepted only with a valid
| X-Hub-Signature-256 made with WHATSAPP_APP_SECRET.
*/
Route::get('/whatsapp/webhook', [WhatsappWebhookController::class, 'verify'])->middleware('throttle:30,1');
Route::post('/whatsapp/webhook', [WhatsappWebhookController::class, 'receive'])->middleware('throttle:600,1');
