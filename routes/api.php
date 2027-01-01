<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AuditTrailController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AutomotiveController;
use App\Http\Controllers\AutomotivePortalController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\BiometricAttendanceController;
use App\Http\Controllers\BiometricAgentController;
use App\Http\Controllers\BankController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\CashierShiftController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ClearDataController;
use App\Http\Controllers\ColorController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CrmController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\CrmAnalyticsController;
use App\Http\Controllers\AdvancedAccessController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProductLedgerController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\DeleveryManController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeFinancialReportController;
use App\Http\Controllers\EmployeeFinancialReportsController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\InventoryLogController;
use App\Http\Controllers\InventoryTransferRequestController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceTransferRequestController;
use App\Http\Controllers\JournalEntryController;
use App\Http\Controllers\AccountingCoreController;
use App\Http\Controllers\AccountingDocumentController;
use App\Http\Controllers\LoyaltySettingController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\ManufacturingController;
use App\Http\Controllers\AgriInvestmentController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PurchaseInvoiceController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\ReturnInvoiceController;
use App\Http\Controllers\RevenueController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SalesInvoiceController;
use App\Http\Controllers\SalesInvoiceReturnController;
use App\Http\Controllers\SalesRepresentativeController;
use App\Http\Controllers\SuppliersController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\TreasuryController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SuperAdminTenantController;
use App\Http\Controllers\TrialSignupController;
use App\Http\Controllers\TrialManagementController;
use App\Http\Controllers\PublicContactController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\GoogleIntegrationController;
use App\Http\Controllers\SuperAdminOverviewController;
use App\Http\Controllers\AIChatController;
use App\Http\Controllers\WhatsappAccountController;
use App\Http\Controllers\WhatsappWebhookController;
use App\Http\Controllers\TenantWhatsappController;
use App\Http\Controllers\WhatsappAgentController;
use App\RecipeProduction\Http\Controllers\RecipeProductionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| Authenticated User
|--------------------------------------------------------------------------
*/


Route::middleware(['auth:sanctum', 'resolve.tenant', 'module.enabled:agri_investment'])
    ->prefix('agri')
    ->group(function () {
        $agri = AgriInvestmentController::class;
        Route::get('summary', [$agri, 'summary']);
        Route::get('reports', [$agri, 'reports']);
        Route::get('customers', [$agri, 'customers']);
        Route::get('settings', [$agri, 'settings']);
        Route::put('settings', [$agri, 'updateSettings']);
        Route::get('locations', [$agri, 'locations']);
        Route::post('locations', [$agri, 'storeLocation']);
        Route::put('locations/{location}', [$agri, 'updateLocation']);
        Route::delete('locations/{location}', [$agri, 'destroyLocation']);
        Route::get('services', [$agri, 'services']);
        Route::post('services', [$agri, 'storeService']);
        Route::put('services/{service}', [$agri, 'updateService']);
        Route::delete('services/{service}', [$agri, 'destroyService']);
        Route::get('contracts', [$agri, 'contracts']);
        Route::post('contracts', [$agri, 'storeContract']);
        Route::get('contracts/{contract}', [$agri, 'showContract']);
        Route::post('contracts/{contract}/cancel', [$agri, 'cancelContract']);
        Route::post('contracts/{contract}/refund', [$agri, 'refundContract']);
        Route::post('contracts/{contract}/refund-plan', [$agri, 'storeRefundPlan']);
        Route::post('contracts/{contract}/refund-plan/pay', [$agri, 'payRefundInstallment']);
        Route::post('contracts/{contract}/refund-plan/cancel', [$agri, 'cancelRefundPlan']);
        Route::post('contracts/{contract}/installments/pay', [$agri, 'payInstallment']);
       
        Route::post('contracts/{contract}/reschedule', [AgriInvestmentController::class, 'rescheduleContract']);
      
        Route::get('installments', [\App\Http\Controllers\AgriInstallmentReportController::class, 'index']);
       Route::get('installments', [\App\Http\Controllers\AgriInstallmentReportController::class, 'index']);
        });

Route::middleware(['auth:sanctum', 'resolve.tenant'])
    ->get('/user', function (Request $request) {
        $user = $request->user();
        $user->setAttribute('business_type', $user->tenant_id
            ? (\App\Models\Tenant::withoutGlobalScopes()->whereKey($user->tenant_id)->value('business_type') ?? 'general')
            : 'general');
        return $user;
    });


/*
|--------------------------------------------------------------------------
| AI
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'module.enabled:ai_assistant',
])->prefix('ai')->group(function () {

    Route::post('/chat', [AIChatController::class, 'chat'])
        ->middleware('throttle:60,1');

    Route::get('/schema', [AIChatController::class, 'schema']);
});


/*
|--------------------------------------------------------------------------
| Public Routes
|--------------------------------------------------------------------------
*/

Route::post('/public/trial-signup', [TrialSignupController::class, 'store'])
    ->middleware('throttle:signup');

Route::post('/public/contact', [PublicContactController::class, 'store'])
    ->middleware('throttle:signup');

Route::get('/auth/google/url', [GoogleAuthController::class, 'url'])
    ->middleware('throttle:signup');

Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('throttle:signup');

Route::get('/integrations/google/callback', [GoogleIntegrationController::class, 'callback'])
    ->middleware('throttle:signup');

Route::get('/integrations/whatsapp/webhook/{webhookKey}', [WhatsappWebhookController::class, 'verify'])
    ->middleware('throttle:120,1');
Route::post('/integrations/whatsapp/webhook/{webhookKey}', [WhatsappWebhookController::class, 'receive'])
    ->middleware('throttle:600,1');
Route::get('/integrations/whatsapp/webhook', [WhatsappWebhookController::class, 'verifyGlobal'])
    ->middleware('throttle:120,1');
Route::post('/integrations/whatsapp/webhook', [WhatsappWebhookController::class, 'receiveGlobal'])
    ->middleware('throttle:600,1');

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'subscription',
    'module.enabled:whatsapp',
])->prefix('whatsapp')->group(function (): void {
    Route::get('/account', [WhatsappAccountController::class, 'show']);
    Route::get('/embedded-signup/config', [\App\Http\Controllers\WhatsappEmbeddedSignupController::class, 'config']);
    Route::post('/embedded-signup/complete', [\App\Http\Controllers\WhatsappEmbeddedSignupController::class, 'complete'])->middleware('throttle:10,1');
    Route::put('/account', [WhatsappAccountController::class, 'update']);
    Route::post('/account/test', [WhatsappAccountController::class, 'test']);
    Route::get('/templates', [TenantWhatsappController::class, 'templates']);
    Route::get('/messages', [TenantWhatsappController::class, 'messages']);
    Route::post('/customers/{customer}/send', [TenantWhatsappController::class, 'sendToCustomer']);
    Route::get('/agent/settings', [WhatsappAgentController::class, 'settings']);
    Route::put('/agent/settings', [WhatsappAgentController::class, 'updateSettings']);
    Route::get('/agent/conversations', [WhatsappAgentController::class, 'conversations']);
    Route::patch('/agent/conversations/{conversation}', [WhatsappAgentController::class, 'updateConversation']);
    Route::post('/agent/conversations/{conversation}/send', [WhatsappAgentController::class, 'sendReply']);
    Route::get('/agent/appointment-requests', [WhatsappAgentController::class, 'appointmentRequests']);
    Route::patch('/agent/appointment-requests/{appointmentRequest}', [WhatsappAgentController::class, 'updateAppointmentRequest']);
});


/*
|--------------------------------------------------------------------------
| Google Integration
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'subscription',
    'module.enabled:google_calendar',
])->prefix('integrations/google')->group(function () {

    Route::get('/auth-url', [GoogleIntegrationController::class, 'authUrl']);

    Route::get('/status', [GoogleIntegrationController::class, 'status']);

    Route::post('/disconnect', [GoogleIntegrationController::class, 'disconnect']);

    Route::get('/events', [GoogleIntegrationController::class, 'events']);

    Route::post('/events', [GoogleIntegrationController::class, 'storeEvent']);
});


/*
|--------------------------------------------------------------------------
| Current Tenant / Super Admin / Notifications
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'subscription',
])->group(function () {

    Route::get('/me/enabled-modules', [
        SuperAdminTenantController::class,
        'enabledModules'
    ]);
    Route::post('/audit/page-view', static fn () => response()->noContent());
    Route::post('/audit/print', static fn () => response()->noContent());
    Route::get('/backup/export', [BackupController::class, 'export']);
    Route::post('/backup/import', [BackupController::class, 'import']);

    /*
    |--------------------------------------------------------------------------
    | Super Admin
    |--------------------------------------------------------------------------
    */

    Route::prefix('super-admin')->group(function () {

        Route::get('/audit-trail', [AuditTrailController::class, 'index']);
        Route::get('/module-defaults', [SuperAdminTenantController::class, 'moduleDefaults']);
        Route::patch('/module-defaults/{moduleKey}', [SuperAdminTenantController::class, 'updateModuleDefault']);

        Route::get('/overview', [
            SuperAdminOverviewController::class,
            'index'
        ]);

        Route::get('/tenants', [
            SuperAdminTenantController::class,
            'index'
        ]);

        Route::post('/tenants', [
            SuperAdminTenantController::class,
            'store'
        ]);
        Route::delete('/tenants/{tenant}', [
            SuperAdminTenantController::class,
            'destroy'
        ]);

        Route::patch('/tenants/{tenant}/status', [
            SuperAdminTenantController::class,
            'updateStatus'
        ]);

        Route::get('/tenants/{tenant}/modules', [
            SuperAdminTenantController::class,
            'modules'
        ]);

        Route::patch('/tenants/{tenant}/modules/{moduleKey}', [
            SuperAdminTenantController::class,
            'updateModule'
        ]);

        Route::get('/trials', [
            TrialManagementController::class,
            'index'
        ]);

        Route::post('/trials/{tenant}/extend', [
            TrialManagementController::class,
            'extend'
        ]);

        Route::post('/trials/{tenant}/activate', [
            TrialManagementController::class,
            'activate'
        ]);

        Route::post('/trials/{tenant}/suspend', [
            TrialManagementController::class,
            'suspend'
        ]);
    });


    /*
    |--------------------------------------------------------------------------
    | Permissions
    |--------------------------------------------------------------------------
    */

    Route::get('/me/permissions', [
        AdvancedAccessController::class,
        'mePermissions'
    ]);

    Route::middleware('manage.tenant.access')
        ->prefix('access-control')
        ->group(function () {

            Route::get('/permissions', [
                AdvancedAccessController::class,
                'permissions'
            ]);

            Route::get('/roles', [
                AdvancedAccessController::class,
                'roles'
            ]);

            Route::post('/roles', [
                AdvancedAccessController::class,
                'storeRole'
            ]);

            Route::put('/roles/{role}', [
                AdvancedAccessController::class,
                'updateRole'
            ]);
        });


    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    Route::get('/notifications', [
        NotificationController::class,
        'index'
    ]);

    Route::get('/notifications/unread-count', [
        NotificationController::class,
        'unreadCount'
    ]);

    Route::post('/notifications/{id}/read', [
        NotificationController::class,
        'read'
    ]);

    Route::post('/notifications/read-all', [
        NotificationController::class,
        'readAll'
    ]);
});


/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/

Route::post('login', [
    UserController::class,
    'login'
]);

Route::post('logout', [
    UserController::class,
    'logout'
])->middleware('auth:sanctum');


/*
|--------------------------------------------------------------------------
| Public Registration
|--------------------------------------------------------------------------
*/

Route::post('/admin', [
    AdminController::class,
    'store'
])->middleware('throttle:signup');

Route::post('application-form', [
    UserController::class,
    'applicationForm'
]);

Route::post('/log/index', [
    UserController::class,
    'logIndex'
]);

Route::get('/user-total-count-country', [
    UserController::class,
    'totalCountPerCountry'
]);


/*
|--------------------------------------------------------------------------
| User
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/user/index', [
        UserController::class,
        'index'
    ]);

    Route::post('user/restore', [
        UserController::class,
        'restore'
    ]);

    Route::delete('user/delete', [
        UserController::class,
        'destroy'
    ]);

    Route::put('/user/{id}/{column}', [
        UserController::class,
        'toggle'
    ]);

    Route::delete('user/force-delete', [
        UserController::class,
        'forceDelete'
    ]);

    Route::apiResource('user', UserController::class);
});


/*
|--------------------------------------------------------------------------
| Public User
|--------------------------------------------------------------------------
*/

Route::get('/get-user-public', [
    UserController::class,
    'indexPublic'
]);

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->get('/get-user-active', [
    UserController::class,
    'indexActive'
]);


/*
|--------------------------------------------------------------------------
| Admin
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/admin/index', [
        AdminController::class,
        'index'
    ]);

    Route::post('admin/restore', [
        AdminController::class,
        'restore'
    ]);

    Route::delete('admin/delete', [
        AdminController::class,
        'destroy'
    ]);

    Route::delete('admin/force-delete', [
        AdminController::class,
        'forceDelete'
    ]);

    Route::put('/admin/{id}/{column}', [
        AdminController::class,
        'toggle'
    ]);

    Route::post('/admin-select', [
        AdminController::class,
        'index'
    ]);

    Route::post('/admin-logout', [
        AdminController::class,
        'logout'
    ]);

    Route::get('/get-admin', [
        AdminController::class,
        'getCurrentAdmin'
    ]);

    Route::apiResource('admin', AdminController::class)
        ->except(['store']);
});


Route::post('/admin/login', [
    AdminController::class,
    'login'
]);

Route::middleware('resolve.tenant')->group(function () {
    Route::post('/customer-portal/login', [AutomotivePortalController::class, 'customerLogin']);
    Route::post('/technician-portal/login', [AutomotivePortalController::class, 'technicianLogin']);
});
Route::middleware(['auth:sanctum', 'resolve.tenant', 'module.enabled:automotive_service'])->group(function () {
    Route::get('/customer-portal/dashboard', [AutomotivePortalController::class, 'customerDashboard']);
    Route::post('/customer-portal/visits', [AutomotivePortalController::class, 'requestVisit']);
    Route::get('/technician-portal/orders', [AutomotivePortalController::class, 'technicianOrders']);
    Route::get('/technician-portal/visits', [AutomotivePortalController::class, 'technicianVisits']);
    Route::patch('/technician-portal/visits/{visit}', [AutomotivePortalController::class, 'technicianUpdateVisit']);
    Route::patch('/technician-portal/orders/{order}/status', [AutomotivePortalController::class, 'technicianUpdateStatus']);
    Route::patch('/technician-portal/orders/{order}/items/{item}/status', [AutomotivePortalController::class, 'technicianUpdateItemStatus']);
    Route::post('/technician-portal/orders/{order}/warranty', [AutomotivePortalController::class, 'technicianCreateWarranty']);
    Route::post('/technician-portal/orders/{order}/photos', [AutomotivePortalController::class, 'technicianUploadPhoto']);
    Route::post('/automotive/customer-accounts', [AutomotivePortalController::class, 'createCustomerAccount']);
});

Route::post('/sales-representative/login', [
    SalesRepresentativeController::class,
    'login'
]);

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->get('/sales-representative/me', [
    SalesRepresentativeController::class,
    'me'
]);

Route::middleware(['auth:sanctum', 'resolve.tenant'])->get('/sales-representative/dashboard', [
    SalesRepresentativeController::class,
    'dashboard',
]);


/*
|--------------------------------------------------------------------------
| Media
|--------------------------------------------------------------------------
*/

Route::group(['middleware' => ['api']], static function () {

    Route::get('/media', [
        MediaController::class,
        'index'
    ]);

    Route::get('/media/{media}', [
        MediaController::class,
        'show'
    ]);

    Route::post('/media', [
        MediaController::class,
        'store'
    ]);

    Route::delete('/media/{media}', [
        MediaController::class,
        'destroy'
    ]);

    Route::get('/get-unused-media', [
        MediaController::class,
        'getUnUsedImages'
    ]);

    Route::delete('/delete-unused-media', [
        MediaController::class,
        'deleteUnUsedImages'
    ]);
});

Route::get('/get-media/{media}', [
    MediaController::class,
    'show'
]);

Route::post('/media-array', [
    MediaController::class,
    'showMedia'
]);

Route::post('/media-upload-many', [
    MediaController::class,
    'storeMany'
]);


/*
|--------------------------------------------------------------------------
| Branch
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/branch/index', [
        BranchController::class,
        'index'
    ]);

    Route::post('branch/restore', [
        BranchController::class,
        'restore'
    ]);

    Route::delete('branch/delete', [
        BranchController::class,
        'destroy'
    ]);

    Route::put('/branch/{id}/{column}', [
        BranchController::class,
        'toggle'
    ]);

    Route::delete('branch/force-delete', [
        BranchController::class,
        'forceDelete'
    ]);

    Route::apiResource('branch', BranchController::class);
});


/*
|--------------------------------------------------------------------------
| Warehouse
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/warehouse/index', [
        WarehouseController::class,
        'index'
    ]);

    Route::post('warehouse/restore', [
        WarehouseController::class,
        'restore'
    ]);

    Route::delete('warehouse/delete', [
        WarehouseController::class,
        'destroy'
    ]);

    Route::put('/warehouse/{id}/{column}', [
        WarehouseController::class,
        'toggle'
    ]);

    Route::delete('warehouse/force-delete', [
        WarehouseController::class,
        'forceDelete'
    ]);

    Route::apiResource('warehouse', WarehouseController::class);

    Route::get('/reports/warehouse-inventory', [ReportController::class, 'warehouseInventory']);
    Route::get('/reports/warehouse-movements', [ReportController::class, 'warehouseMovements']);
    Route::post('/reports/inventory-movements', [ReportController::class, 'inventoryMovements']);


    Route::get('warehouses/{warehouse}/products', [
        WarehouseController::class,
        'warehouseProducts'
    ]);

    Route::post('warehouses/transfer', [
        WarehouseController::class,
        'transfer'
    ]);

    Route::post('warehouses/inventory-store', [
        WarehouseController::class,
        'inventoryStore'
    ]);

    Route::put('inventory-logs/{inventoryLog}/counted-stock', [
        WarehouseController::class,
        'updateCountedStock'
    ]);

    Route::get('inventory-logs/{inventoryLog}', [
        InventoryLogController::class,
        'show'
    ]);

    Route::post('/inventory/index', [
        InventoryLogController::class,
        'index'
    ]);

    Route::post('/warehouses/index-product', [
        InventoryLogController::class,
        'indexProduct'
    ]);
});

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->prefix('inventory-transfer-requests')->group(function () {
    Route::get('/branches', [InventoryTransferRequestController::class, 'branches']);
    Route::post('/products', [InventoryTransferRequestController::class, 'products']);
    Route::get('/', [InventoryTransferRequestController::class, 'index']);
    Route::post('/', [InventoryTransferRequestController::class, 'store']);
    Route::post('/{transferRequest}/approve', [InventoryTransferRequestController::class, 'approve']);
    Route::post('/{transferRequest}/reject', [InventoryTransferRequestController::class, 'reject']);
});


/*
|--------------------------------------------------------------------------
| Color
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/color/index', [
        ColorController::class,
        'index'
    ]);

    Route::post('color/restore', [
        ColorController::class,
        'restore'
    ]);

    Route::delete('color/delete', [
        ColorController::class,
        'destroy'
    ]);

    Route::put('/color/{id}/{column}', [
        ColorController::class,
        'toggle'
    ]);

    Route::delete('color/force-delete', [
        ColorController::class,
        'forceDelete'
    ]);

    Route::apiResource('color', ColorController::class);
});


/*
|--------------------------------------------------------------------------
| Unit
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/unit/index', [
        UnitController::class,
        'index'
    ]);

    Route::post('unit/restore', [
        UnitController::class,
        'restore'
    ]);

    Route::delete('unit/delete', [
        UnitController::class,
        'destroy'
    ]);

    Route::put('/unit/{id}/{column}', [
        UnitController::class,
        'toggle'
    ]);

    Route::delete('unit/force-delete', [
        UnitController::class,
        'forceDelete'
    ]);

    Route::apiResource('unit', UnitController::class);
});


/*
|--------------------------------------------------------------------------
| Category
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/category/index', [
        CategoryController::class,
        'index'
    ]);

    Route::post('category/restore', [
        CategoryController::class,
        'restore'
    ]);

    Route::delete('category/delete', [
        CategoryController::class,
        'destroy'
    ]);

    Route::put('/category/{id}/{column}', [
        CategoryController::class,
        'toggle'
    ]);

    Route::delete('category/force-delete', [
        CategoryController::class,
        'forceDelete'
    ]);

    Route::apiResource('category', CategoryController::class);

    Route::get('/index-sub-account', [
        CategoryController::class,
        'indexSubAccount'
    ]);
});


/*
|--------------------------------------------------------------------------
| Product
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/product/index', [
        ProductController::class,
        'index'
    ]);
    Route::get('/products/quick-edit', [ProductController::class, 'quickEditIndex']);
    Route::put('/products/{product}/quick-edit', [ProductController::class, 'quickEditUpdate']);
    Route::get('/product/low-stock-alerts', [
        ProductController::class,
        'lowStockAlerts'
    ]);

    Route::post('product/restore', [
        ProductController::class,
        'restore'
    ]);

    Route::delete('product/delete', [
        ProductController::class,
        'destroy'
    ]);

    Route::put('/product/{id}/{column}', [
        ProductController::class,
        'toggle'
    ]);

    Route::get('/products/purchasable', [ProductController::class, 'purchasable'])
        ->name('products.purchasable');

    Route::delete('product/force-delete', [
        ProductController::class,
        'forceDelete'
    ]);

    Route::post('/products/by-branch', [
        ProductController::class,
        'getProductsByBranch'
    ]);

    Route::post('/warehouse-stock/index', [
        ProductController::class,
        'warehouseStock'
    ]);

    Route::apiResource('product', ProductController::class);

    Route::get('/reports/revenue', [
        ProductController::class,
        'getRevenueReport'
    ]);

    Route::post('/products/import', [
        ProductController::class,
        'importProducts'
    ]);

    Route::post('/products/add-stock', [
        ProductController::class,
        'addStock'
    ]);

    Route::post('/products/update-stock', [
        ProductController::class,
        'updateStock'
    ]);

    Route::delete('/products/opening-balance/{product}', [
        ProductController::class,
        'deleteOpeningBalance'
    ]);

    Route::post('/products/stock-details', [
        ProductController::class,
        'stockDetails'
    ]);

    Route::post('/products/warehouses', [
        ProductController::class,
        'productWarehouses'
    ]);

    Route::post('/warehouse/index', [WarehouseController::class, 'index']);
});


/*
|--------------------------------------------------------------------------
| Offer
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/offer/index', [
        OfferController::class,
        'index'
    ]);

    Route::post('offer/restore', [
        OfferController::class,
        'restore'
    ]);

    Route::delete('offer/delete', [
        OfferController::class,
        'destroy'
    ]);

    Route::put('/offer/{id}/{column}', [
        OfferController::class,
        'toggle'
    ]);

    Route::delete('offer/force-delete', [
        OfferController::class,
        'forceDelete'
    ]);

    Route::apiResource('offer', OfferController::class);

    Route::get('/offer/reports', [
        OfferController::class,
        'reports'
    ]);
});


/*
|--------------------------------------------------------------------------
| Customer
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {
    Route::middleware('branch.scope')->group(function () {

        Route::post('/customer/index', [
            CustomerController::class,
            'index'
        ]);

        Route::get('/customer/{customer}/statement', [
            CustomerController::class,
            'statement'
        ]);

        Route::post('/customer/{customer}/statement', [
            CustomerController::class,
            'statement'
        ]);

        Route::match(
            ['get', 'post'],
            '/product/{product}/ledger',
            [ProductLedgerController::class, 'show']
        );

        Route::post('customer/restore', [
            CustomerController::class,
            'restore'
        ]);

        Route::delete('customer/delete', [
            CustomerController::class,
            'destroy'
        ]);

        Route::put('/customer/{id}/{column}', [
            CustomerController::class,
            'toggle'
        ]);

        Route::delete('customer/force-delete', [
            CustomerController::class,
            'forceDelete'
        ]);

        Route::apiResource('customer', CustomerController::class);

        Route::post('/customers/import', [
            CustomerController::class,
            'importCustomers'
        ]);
    });
});


/*
|--------------------------------------------------------------------------
| Workflow / Dashboard
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::get('/workflow/transactions', [
        WorkflowController::class,
        'index'
    ]);

    Route::get('/dashboard/summary', [
        DashboardController::class,
        'summary'
    ]);
    Route::get('/reports/unified-financial', [DashboardController::class, 'unifiedFinancialReport']);
});


/*
|--------------------------------------------------------------------------
| CRM
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'module.enabled:crm',
])->prefix('crm')->group(function () {

    Route::get('/dashboard', [
        CrmController::class,
        'dashboard'
    ]);

    Route::get('/reports/analytics', [
        CrmAnalyticsController::class,
        'overview'
    ])->middleware('permission:crm.view_reports');

    Route::get('/pipeline-stages', [
        CrmController::class,
        'stages'
    ]);

    Route::post('/pipeline-stages', [
        CrmController::class,
        'storeStage'
    ]);

    Route::put('/pipeline-stages/{pipelineStage}', [
        CrmController::class,
        'updateStage'
    ]);

    Route::delete('/pipeline-stages/{pipelineStage}', [
        CrmController::class,
        'destroyStage'
    ]);

    Route::get('/leads', [
        CrmController::class,
        'leads'
    ]);

    Route::post('/leads', [
        CrmController::class,
        'storeLead'
    ]);

    Route::get('/leads/{lead}', [
        CrmController::class,
        'showLead'
    ]);

    Route::put('/leads/{lead}', [
        CrmController::class,
        'updateLead'
    ]);

    Route::delete('/leads/{lead}', [
        CrmController::class,
        'destroyLead'
    ]);

    Route::get('/deals', [
        CrmController::class,
        'deals'
    ]);

    Route::post('/deals', [
        CrmController::class,
        'storeDeal'
    ]);

    Route::get('/deals/{deal}', [
        CrmController::class,
        'showDeal'
    ]);

    Route::put('/deals/{deal}', [
        CrmController::class,
        'updateDeal'
    ]);

    Route::delete('/deals/{deal}', [
        CrmController::class,
        'destroyDeal'
    ]);

    Route::post('/deals/{deal}/move-stage', [
        CrmController::class,
        'moveStage'
    ]);

    Route::get('/activities', [
        CrmController::class,
        'activities'
    ]);

    Route::post('/activities', [
        CrmController::class,
        'storeActivity'
    ]);

    Route::get('/activities/{activity}', [
        CrmController::class,
        'showActivity'
    ]);

    Route::put('/activities/{activity}', [
        CrmController::class,
        'updateActivity'
    ]);

    Route::delete('/activities/{activity}', [
        CrmController::class,
        'destroyActivity'
    ]);

    Route::middleware('module.enabled:email')->group(function () {

        Route::get('/email/templates', [
            EmailController::class,
            'templates'
        ]);

        Route::post('/email/templates', [
            EmailController::class,
            'storeTemplate'
        ]);

        Route::put('/email/templates/{emailTemplate}', [
            EmailController::class,
            'updateTemplate'
        ]);

        Route::delete('/email/templates/{emailTemplate}', [
            EmailController::class,
            'destroyTemplate'
        ]);

        Route::get('/email/logs', [
            EmailController::class,
            'logs'
        ]);

        Route::post('/customers/{customer}/send-email', [
            EmailController::class,
            'sendToCustomer'
        ])->middleware('permission:crm.send_email');

        Route::post('/email/customers/{customer}/send', [
            EmailController::class,
            'sendToCustomer'
        ])->middleware('permission:crm.send_email');
    });
});


/*
|--------------------------------------------------------------------------
| Manufacturing (legacy V1)
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'module.enabled:manufacturing',
])->prefix('manufacturing')->group(function () {

    Route::get('/dashboard', [
        ManufacturingController::class,
        'dashboard'
    ]);

    Route::get('/boms', [
        ManufacturingController::class,
        'boms'
    ]);

    Route::post('/boms', [
        ManufacturingController::class,
        'storeBom'
    ]);

    Route::put('/boms/{bom}', [
        ManufacturingController::class,
        'updateBom'
    ]);

    Route::delete('/boms/{bom}', [
        ManufacturingController::class,
        'destroyBom'
    ]);

    Route::post('/work-centers', [
        ManufacturingController::class,
        'storeWorkCenter'
    ]);

    Route::get('/work-centers', [
        ManufacturingController::class,
        'workCenters'
    ]);

    Route::put('/work-centers/{workCenter}', [
        ManufacturingController::class,
        'updateWorkCenter'
    ]);

    Route::delete('/work-centers/{workCenter}', [
        ManufacturingController::class,
        'destroyWorkCenter'
    ]);

    Route::get('/orders', [
        ManufacturingController::class,
        'orders'
    ]);

    Route::post('/orders', [
        ManufacturingController::class,
        'storeOrder'
    ]);

    Route::put('/orders/{order}', [
        ManufacturingController::class,
        'updateOrder'
    ]);

    Route::post('/orders/{order}/start', [
        ManufacturingController::class,
        'start'
    ]);

    Route::get('/orders/{order}/operations', [
        ManufacturingController::class,
        'operations'
    ]);

    Route::post('/orders/{order}/operations', [
        ManufacturingController::class,
        'storeOperation'
    ]);

    Route::put('/operations/{operation}', [
        ManufacturingController::class,
        'updateOperation'
    ]);

    Route::post('/orders/{order}/complete', [
        ManufacturingController::class,
        'complete'
    ]);
});


/*
|--------------------------------------------------------------------------
| Projects
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'module.enabled:projects',
])->prefix('projects')->group(function () {

    Route::get('/dashboard', [
        ProjectController::class,
        'dashboard'
    ]);

    Route::get('/', [
        ProjectController::class,
        'index'
    ]);

    Route::post('/', [
        ProjectController::class,
        'store'
    ]);

    Route::get('/{project}/wbs', [
        ProjectController::class,
        'wbs'
    ]);

    Route::post('/{project}/wbs', [
        ProjectController::class,
        'storeWbs'
    ]);

    Route::put('/{project}/wbs/{wbsItem}', [
        ProjectController::class,
        'updateWbs'
    ]);

    Route::delete('/{project}/wbs/{wbsItem}', [
        ProjectController::class,
        'destroyWbs'
    ]);

    Route::post('/{project}/wbs/{wbsItem}/progress', [
        ProjectController::class,
        'recordProgress'
    ]);

    Route::post('/{project}/claims', [
        ProjectController::class,
        'createClaim'
    ]);

    Route::post('/{project}/costs', [
        ProjectController::class,
        'addCost'
    ]);

    Route::get('/{project}', [
        ProjectController::class,
        'show'
    ]);

    Route::put('/{project}', [
        ProjectController::class,
        'update'
    ]);

    Route::delete('/{project}', [
        ProjectController::class,
        'destroy'
    ]);

    Route::post('/claims/{claim}/approve', [
        ProjectController::class,
        'approveClaim'
    ]);

    Route::post('/claims/{claim}/collect', [
        ProjectController::class,
        'collectClaim'
    ]);
});


/*
|--------------------------------------------------------------------------
| Legacy Invoice
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {
    Route::middleware('branch.scope')->group(function () {

        Route::get('/invoice-transfer-requests', [InvoiceTransferRequestController::class, 'index']);
        Route::post('/invoice-transfer-requests', [InvoiceTransferRequestController::class, 'store']);
        Route::post('/invoice-transfer-requests/{transfer}/approve', [InvoiceTransferRequestController::class, 'approve']);
        Route::post('/invoice-transfer-requests/{transfer}/reject', [InvoiceTransferRequestController::class, 'reject']);

        Route::post('/invoices/cashier-access', [InvoiceController::class, 'cashierAccess']);
        Route::post('/invoices/sales-rep-access', [InvoiceController::class, 'salesRepAccess']);

        Route::post('/invoice/store', [
            InvoiceController::class,
            'store'
        ]);
        Route::post('/invoices/{invoice}/complimentary', [InvoiceController::class, 'makeComplimentary']);

        Route::post('/invoice-return/store', [
            ReturnInvoiceController::class,
            'storeReturn'
        ]);

        Route::post('/invoice-return/direct/store', [
            SalesInvoiceReturnController::class,
            'storeDirectReturn'
        ]);

        Route::get('/invoices/search', [
            InvoiceController::class,
            'searchByInvoiceNumber'
        ]);

        Route::get('/invoices/{id}', [
            InvoiceController::class,
            'show'
        ]);

        Route::post('/invoices/index', [
            InvoiceController::class,
            'invoiceIndex'
        ]);

        Route::post('/return-invoices/index', [
            ReturnInvoiceController::class,
            'invoiceReturnIndex'
        ]);

        Route::get('products/search', [
            ProductController::class,
            'searchByProductName'
        ]);
    });
});


/*
|--------------------------------------------------------------------------
| Employee
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {
    Route::get('/employee-financial-reports', [EmployeeFinancialReportsController::class, 'index']);
    Route::get('/employee-financial-reports/{employee}/statement', [EmployeeFinancialReportsController::class, 'statement']);
    Route::post('/employee-financial-reports/payrolls', [EmployeeFinancialReportsController::class, 'storePayroll']);
    Route::patch('/employee-financial-reports/payrolls/{payroll}', [EmployeeFinancialReportsController::class, 'updatePayroll']);
    Route::post('/employee-financial-reports/advances', [EmployeeFinancialReportsController::class, 'storeAdvance']);
    Route::post('/employee-financial-reports/advances/{advance}/payments', [EmployeeFinancialReportsController::class, 'storeAdvancePayment']);
    Route::post('/employee-financial-reports/transactions', [EmployeeFinancialReportsController::class, 'storeTransaction']);
    Route::post('/employee-financial-reports/bonuses', [EmployeeFinancialReportsController::class, 'storeBonus']);
    Route::post('/employee-financial-reports/bonuses/{bonus}/collect', [EmployeeFinancialReportsController::class, 'collectBonus']);
    Route::post('/employee/index', [
        EmployeeController::class,
        'index'
    ]);

    Route::post('employee/restore', [
        EmployeeController::class,
        'restore'
    ]);

    Route::delete('employee/delete', [
        EmployeeController::class,
        'destroy'
    ]);

    Route::put('/employee/{id}/{column}', [
        EmployeeController::class,
        'toggle'
    ]);

    Route::delete('employee/force-delete', [
        EmployeeController::class,
        'forceDelete'
    ]);

    Route::get('/employee/{employee}/financial-report', [EmployeeFinancialReportController::class, 'show']);
    Route::apiResource('employee', EmployeeController::class);
});


/*
|--------------------------------------------------------------------------
| Automotive Service
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:sanctum', 'resolve.tenant'])->group(function () {
    Route::get('/automotive/vehicles', [AutomotiveController::class, 'vehicles']);
    Route::post('/automotive/vehicles', [AutomotiveController::class, 'storeVehicle']);
    Route::get('/automotive/vehicles/{vehicle}', [AutomotiveController::class, 'showVehicle']);
    Route::patch('/automotive/vehicles/{vehicle}', [AutomotiveController::class, 'updateVehicle']);
    Route::get('/automotive/services', [AutomotiveController::class, 'services']);
    Route::post('/automotive/services', [AutomotiveController::class, 'storeService']);
    Route::patch('/automotive/services/{service}', [AutomotiveController::class, 'updateService']);
    Route::get('/automotive/service-orders', [AutomotiveController::class, 'orders']);
    Route::post('/automotive/service-orders', [AutomotiveController::class, 'storeOrder']);
    Route::get('/automotive/service-orders/{order}', [AutomotiveController::class, 'showOrder']);
    Route::patch('/automotive/service-orders/{order}/status', [AutomotiveController::class, 'updateOrderStatus']);
    Route::patch('/automotive/service-orders/{order}/items/{item}/status', [AutomotiveController::class, 'updateItemStatus']);
    Route::put('/automotive/service-orders/{order}/technicians', [AutomotiveController::class, 'assignTechnicians']);
    Route::get('/automotive/reports/profitability', [AutomotiveController::class, 'profitabilityReport']);
    Route::get('/automotive/reports/technician-performance', [AutomotiveController::class, 'technicianPerformanceReport']);
    Route::post('/automotive/services/{service}/stock', [AutomotiveController::class, 'adjustStock']);
    Route::get('/automotive/stock-movements', [AutomotiveController::class, 'stockMovements']);
});


/*
|--------------------------------------------------------------------------
| Sales Representative
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/sales-representative/index', [
        SalesRepresentativeController::class,
        'index'
    ]);

    Route::post('/sales-representative/{salesRepresentative}/bonus/collect', [SalesRepresentativeController::class, 'collectBonus']);
    Route::get('/sales-representative/{salesRepresentative}/report', [
        SalesRepresentativeController::class,
        'report',
    ]);

    Route::post('sales-representative/restore', [
        SalesRepresentativeController::class,
        'restore'
    ]);

    Route::delete('sales-representative/delete', [
        SalesRepresentativeController::class,
        'destroy'
    ]);

    Route::put('/sales-representative/{id}/{column}', [
        SalesRepresentativeController::class,
        'toggle'
    ]);

    Route::delete('sales-representative/force-delete', [
        SalesRepresentativeController::class,
        'forceDelete'
    ]);

    Route::apiResource(
        'sales-representative',
        SalesRepresentativeController::class
    );
});


/*
|--------------------------------------------------------------------------
| Delivery Man
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/delevery-man/index', [
        DeleveryManController::class,
        'index'
    ]);

    Route::post('delevery-man/restore', [
        DeleveryManController::class,
        'restore'
    ]);

    Route::delete('delevery-man/delete', [
        DeleveryManController::class,
        'destroy'
    ]);

    Route::put('/delevery-man/{id}/{column}', [
        DeleveryManController::class,
        'toggle'
    ]);

    Route::delete('delevery-man/force-delete', [
        DeleveryManController::class,
        'forceDelete'
    ]);

    Route::apiResource('delevery-man', DeleveryManController::class);
});


Route::middleware(['resolve.tenant', 'throttle:10,1'])
    ->post('/biometric/agents/pair', [BiometricAgentController::class, 'pair']);


/*
|--------------------------------------------------------------------------
| Attendance
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/attendance/index', [
        AttendanceController::class,
        'index'
    ]);
    Route::get('/attendance/dashboard-today', [AttendanceController::class, 'dashboardToday']);

    Route::post('attendance/restore', [
        AttendanceController::class,
        'restore'
    ]);

    Route::delete('attendance/delete', [
        AttendanceController::class,
        'destroy'
    ]);

    Route::put('/attendance/{id}/{column}', [
        AttendanceController::class,
        'toggle'
    ]);

    Route::delete('attendance/force-delete', [
        AttendanceController::class,
        'forceDelete'
    ]);

    Route::apiResource('attendance', AttendanceController::class);

    Route::post('/attendance/import', [
        AttendanceController::class,
        'importAttendance'
    ]);

    Route::prefix('biometric')->group(function () {
        Route::get('/agents', [BiometricAgentController::class, 'index']);
        Route::post('/agents/pairing-codes', [BiometricAgentController::class, 'createPairingCode'])->middleware('throttle:10,1');
        Route::delete('/agents/{agent}', [BiometricAgentController::class, 'revoke']);
        Route::get('/devices', [BiometricAttendanceController::class, 'devices']);
        Route::post('/devices', [BiometricAttendanceController::class, 'storeDevice']);
        Route::patch('/devices/{device}', [BiometricAttendanceController::class, 'updateDevice']);
        Route::post('/devices/{device}/test', [BiometricAttendanceController::class, 'testDevice']);
        Route::post('/devices/{device}/sync', [BiometricAttendanceController::class, 'syncDevice']);
        Route::get('/devices/{device}/users', [BiometricAttendanceController::class, 'deviceUsers']);
        Route::post('/devices/{device}/users/{userId}/assign', [BiometricAttendanceController::class, 'assignDeviceUser']);
        Route::post('/devices/{device}/users', [BiometricAttendanceController::class, 'storeDeviceUser']);
        Route::get('/mappings', [BiometricAttendanceController::class, 'mappings']);
        Route::patch('/mappings/{employee}', [BiometricAttendanceController::class, 'updateMapping']);
        Route::get('/shifts', [BiometricAttendanceController::class, 'shifts']);
        Route::post('/shifts', [BiometricAttendanceController::class, 'storeShift']);
        Route::patch('/shifts/{shift}', [BiometricAttendanceController::class, 'updateShift']);
        Route::post('/shifts/{shift}/assign', [BiometricAttendanceController::class, 'assignShift']);
        Route::get('/rules', [BiometricAttendanceController::class, 'rules']);
        Route::post('/rules', [BiometricAttendanceController::class, 'storeRule']);
        Route::patch('/rules/{rule}', [BiometricAttendanceController::class, 'updateRule']);
        Route::get('/report', [BiometricAttendanceController::class, 'report']);
        Route::get('/payroll-preview/{employee}', [BiometricAttendanceController::class, 'payrollPreview']);
    });
});

Route::middleware(['resolve.tenant', 'auth.biometric-agent', 'throttle:120,1'])
    ->prefix('biometric/agents')
    ->group(function (): void {
        Route::get('/devices', [BiometricAgentController::class, 'devices']);
        Route::post('/events', [BiometricAgentController::class, 'ingestEvents']);
        Route::post('/heartbeat', [BiometricAgentController::class, 'heartbeat']);
    });


/*
|--------------------------------------------------------------------------
| Loyalty
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/loyalty-points/index', [
        LoyaltySettingController::class,
        'index'
    ]);

    Route::post('/loyalty-points/restore', [
        LoyaltySettingController::class,
        'restore'
    ]);

    Route::delete('/loyalty-points/delete', [
        LoyaltySettingController::class,
        'destroy'
    ]);

    Route::put('/loyalty-points/{id}/{level}', [
        LoyaltySettingController::class,
        'toggleLevel'
    ]);

    Route::apiResource(
        'loyalty-points',
        LoyaltySettingController::class
    );
});


/*
|--------------------------------------------------------------------------
| Currency
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/currency/index', [
        CurrencyController::class,
        'index'
    ]);

    Route::post('/currency/restore', [
        CurrencyController::class,
        'restore'
    ]);

    Route::delete('/currency/delete', [
        CurrencyController::class,
        'destroy'
    ]);

    Route::put('/currency/{id}/{column}', [
        CurrencyController::class,
        'toggle'
    ]);

    Route::apiResource('currency', CurrencyController::class);
});


/*
|--------------------------------------------------------------------------
| Tax
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/tax/index', [
        TaxController::class,
        'index'
    ]);

    Route::post('/tax/restore', [
        TaxController::class,
        'restore'
    ]);

    Route::delete('/tax/delete', [
        TaxController::class,
        'destroy'
    ]);

    Route::put('/tax/{id}/{column}', [
        TaxController::class,
        'toggle'
    ]);

    Route::apiResource('tax', TaxController::class);
});


/*
|--------------------------------------------------------------------------
| Sales Invoice
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {
    Route::middleware('branch.scope')->group(function () {

        Route::post('/sales-invoice/store', [
            SalesInvoiceController::class,
            'store'
        ]);

        Route::post('/sales-invoices/index', [
            SalesInvoiceController::class,
            'invoiceIndex'
        ]);

        Route::get('/sales-invoices/{id}', [
            SalesInvoiceController::class,
            'show'
        ]);

        Route::post('/sales-invoices/{id}/cancel', [
            SalesInvoiceController::class,
            'cancel'
        ]);

        Route::post('/sales-invoices/{id}/pay', [
            SalesInvoiceController::class,
            'collectPayment'
        ]);

        Route::post('/sales-invoice-return/store', [
            SalesInvoiceReturnController::class,
            'storeReturn'
        ]);

        Route::post('/sales-return/index', [
            SalesInvoiceReturnController::class,
            'index'
        ]);

        Route::get('/sales-return/{id}', [
            SalesInvoiceReturnController::class,
            'show'
        ]);

        Route::post('/sales-return/{id}/cancel', [
            SalesInvoiceReturnController::class,
            'cancel'
        ]);
    });
});


/*
|--------------------------------------------------------------------------
| Suppliers
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/suppliers/index', [
        SuppliersController::class,
        'index'
    ]);

    Route::post('/suppliers/restore', [
        SuppliersController::class,
        'restore'
    ]);

    Route::delete('/suppliers/delete', [
        SuppliersController::class,
        'destroy'
    ]);

    Route::put('/suppliers/{id}/{column}', [
        SuppliersController::class,
        'toggle'
    ]);

    Route::apiResource('suppliers', SuppliersController::class);

    Route::post('/suppliers/import', [
        SuppliersController::class,
        'importSuppliers'
    ]);
});


/*
|--------------------------------------------------------------------------
| Purchase Orders
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/purchases-orders/store', [
        PurchaseOrderController::class,
        'store'
    ]);

    Route::post('/purchases-orders/index', [
        PurchaseOrderController::class,
        'index'
    ]);

    Route::get('/purchases-orders/{id}', [
        PurchaseOrderController::class,
        'show'
    ]);
});


/*
|--------------------------------------------------------------------------
| Purchase Invoices
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/purchases-invoices/read-supplier-invoice', [
        PurchaseInvoiceController::class,
        'readSupplierInvoice'
    ]);

    Route::post('/purchases-invoices/store', [
        PurchaseInvoiceController::class,
        'store'
    ]);

    Route::post('/purchases-invoices/index', [
        PurchaseInvoiceController::class,
        'index'
    ]);

    Route::get('/purchases-invoices/{id}', [
        PurchaseInvoiceController::class,
        'show'
    ]);

    Route::patch(
        'purchase-invoices/{invoice}/pay',
        [PurchaseInvoiceController::class, 'pay']
    );

    Route::put('/purchases-invoices/update/{id}', [
        PurchaseInvoiceController::class,
        'update'
    ]);
});


/*
|--------------------------------------------------------------------------
| Purchase Returns
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/purchase-returns/store', [
        PurchaseReturnController::class,
        'store'
    ]);

    Route::post('/purchase-returns/index', [
        PurchaseReturnController::class,
        'index'
    ]);

    Route::get('/purchase-returns/{id}', [
        PurchaseReturnController::class,
        'show'
    ]);

    Route::post('/purchase-returns/{id}/cancel', [
        PurchaseReturnController::class,
        'destroy'
    ]);
});


/*
|--------------------------------------------------------------------------
| Roles
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/role/index', [
        RoleController::class,
        'index'
    ]);

    Route::post('role/restore', [
        RoleController::class,
        'restore'
    ]);

    Route::delete('role/delete', [
        RoleController::class,
        'destroy'
    ]);

    Route::put('/role/{id}/{column}', [
        RoleController::class,
        'toggle'
    ]);

    Route::delete('role/force-delete', [
        RoleController::class,
        'forceDelete'
    ]);

    Route::apiResource('role', RoleController::class);
});


/*
|--------------------------------------------------------------------------
| Cashier Shifts
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::get('shifts', [
        CashierShiftController::class,
        'index'
    ]);

    Route::get('shifts/current', [
        CashierShiftController::class,
        'getCurrentShift'
    ]);

    Route::get('shifts/{shift}/report', [
        CashierShiftController::class,
        'report'
    ]);

    Route::get('shifts/{shift}', [
        CashierShiftController::class,
        'show'
    ]);

    Route::post('shifts/open', [
        CashierShiftController::class,
        'openShift'
    ]);

    Route::post('shifts/close', [
        CashierShiftController::class,
        'closeShift'
    ]);
});


/*
|--------------------------------------------------------------------------
| Revenue
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/revenue/index', [
        RevenueController::class,
        'index'
    ]);

    Route::post('revenue/restore', [
        RevenueController::class,
        'restore'
    ]);

    Route::delete('revenue/delete', [
        RevenueController::class,
        'destroy'
    ]);

    Route::put('/revenue/{id}/{column}', [
        RevenueController::class,
        'toggle'
    ]);

    Route::delete('revenue/force-delete', [
        RevenueController::class,
        'forceDelete'
    ]);

    Route::apiResource('revenue', RevenueController::class);
});


/*
|--------------------------------------------------------------------------
| Finance
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {
    Route::post('/pos/expenses', [
        FinanceController::class,
        'storePosExpense'
    ]);
    Route::post('/finance/index', [
        FinanceController::class,
        'index'
    ]);
    Route::post('/finance/supplier-payment', [FinanceController::class, 'storeSupplierPaymentExpense']);

    Route::post('finance/restore', [
        FinanceController::class,
        'restore'
    ]);

    Route::delete('finance/delete', [
        FinanceController::class,
        'destroy'
    ]);

    Route::put('/finance/{id}/{column}', [
        FinanceController::class,
        'toggle'
    ]);

    Route::delete('finance/force-delete', [
        FinanceController::class,
        'forceDelete'
    ]);

    Route::apiResource('finance', FinanceController::class);
});


/*
|--------------------------------------------------------------------------
| Bank
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/bank/index', [
        BankController::class,
        'index'
    ]);

    Route::post('bank/restore', [
        BankController::class,
        'restore'
    ]);

    Route::delete('bank/delete', [
        BankController::class,
        'destroy'
    ]);

    Route::put('/bank/{id}/{column}', [
        BankController::class,
        'toggle'
    ]);

    Route::delete('bank/force-delete', [
        BankController::class,
        'forceDelete'
    ]);

    Route::apiResource('bank', BankController::class);
});


/*
|--------------------------------------------------------------------------
| Treasury
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/treasury/index', [
        TreasuryController::class,
        'index'
    ]);

    Route::post('treasury/restore', [
        TreasuryController::class,
        'restore'
    ]);

    Route::put('treasury/update/{id}', [
        TreasuryController::class,
        'update'
    ]);

    Route::delete('treasury/delete', [
        TreasuryController::class,
        'destroy'
    ]);

    Route::put('/treasury/{id}/{column}', [
        TreasuryController::class,
        'toggle'
    ]);

    Route::delete('treasury/force-delete', [
        TreasuryController::class,
        'forceDelete'
    ]);

    Route::apiResource('treasury', TreasuryController::class);

    Route::post('transfer', [
        TransferController::class,
        'transfer'
    ]);

    Route::post('/treasury-movement/index', [
        TransferController::class,
        'treasuryMovements'
    ]);

    Route::post('/bank-movement/index', [
        TransferController::class,
        'bankMovements'
    ]);
});


/*
|--------------------------------------------------------------------------
| Accounts
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->prefix('accounts')->group(function () {

    Route::get('/', [
        AccountController::class,
        'index'
    ])->name('accounts.index');

    Route::get('{code}', [
        AccountController::class,
        'show'
    ])
        ->name('accounts.show')
        ->where('code', '[0-9]+');

    Route::get('/flat/tree', [
        AccountController::class,
        'flatTree'
    ])->name('accounts.flat.tree');

    Route::get('/stats', [
        AccountController::class,
        'treeStats'
    ])->name('accounts.stats');

    Route::post('/', [AccountController::class, 'store'])->name('accounts.store');
    Route::patch('{account}', [AccountController::class, 'update'])->name('accounts.update')->whereNumber('account');
    Route::post('{account}/deactivate', [AccountController::class, 'deactivate'])->name('accounts.deactivate')->whereNumber('account');
});


Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->get('chart-of-accounts', [
    AccountController::class,
    'index'
]);


/*
|--------------------------------------------------------------------------
| Journal Entries
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->group(function () {

    Route::post('/journal-entries', [
        JournalEntryController::class,
        'store'
    ]);

    Route::patch(
        'journal-entries/{journalEntry}/post',
        [JournalEntryController::class, 'post']
    );

    Route::get('journal-entries/{id}', [
        JournalEntryController::class,
        'show'
    ])->whereNumber('id');

    Route::post('/journal-entries/index', [
        JournalEntryController::class,
        'journalEntryIndex'
    ]);

    Route::get('/journal-entries/reports', [
        JournalEntryController::class,
        'reports'
    ]);

    Route::get('/accounting/periods', [AccountingCoreController::class, 'periods']);
    Route::post('/accounting/periods', [AccountingCoreController::class, 'storePeriod']);
    Route::post('/accounting/periods/{period}/close', [AccountingCoreController::class, 'closePeriod']);
    Route::post('/accounting/periods/{period}/reopen', [AccountingCoreController::class, 'reopenPeriod']);
    Route::get('/accounting/cost-centers', [AccountingCoreController::class, 'costCenters']);
    Route::post('/accounting/cost-centers', [AccountingCoreController::class, 'storeCostCenter']);
    Route::patch('/accounting/cost-centers/{costCenter}', [AccountingCoreController::class, 'updateCostCenter']);
    Route::get('/accounting/accounts/{account}/ledger', [AccountingCoreController::class, 'ledger']);
    Route::get('/accounting/reports/trial-balance', [AccountingCoreController::class, 'trialBalance']);
    Route::get('/accounting/reports/income-statement', [AccountingCoreController::class, 'incomeStatement']);
    Route::get('/accounting/reports/balance-sheet', [AccountingCoreController::class, 'balanceSheet']);
    Route::get('/accounting/reports/cash-flow', [AccountingCoreController::class, 'cashFlow']);
    Route::post('/journal-entries/{journalEntry}/reverse', [AccountingCoreController::class, 'reverse']);
    Route::get('/accounting/documents', [AccountingDocumentController::class, 'index']);
    Route::post('/accounting/documents', [AccountingDocumentController::class, 'store']);
});


/*
|--------------------------------------------------------------------------
| Activity Logs
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->get('activity-logs', [
    ActivityLogController::class,
    'index'
]);


/*
|--------------------------------------------------------------------------
| Clear All
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
])->delete('clear-all', [
    ActivityLogController::class,
    'clearAll'
]);


/*
|--------------------------------------------------------------------------
| Manufacturing V2
|--------------------------------------------------------------------------
| ⚠️ NOTE: 'subscription' middleware was intentionally REMOVED to match V1.
| If you need subscription enforcement, add it to BOTH V1 and V2.
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'module.enabled:manufacturing',
])->prefix('manufacturing/v2')->group(function () {
    $c = \App\Http\Controllers\ManufacturingV2Controller::class;

    // Overview and reports
    Route::get('overview', [$c, 'overview']);
    Route::get('reports', [$c, 'reports']);

    // BOM
    Route::get('boms', [$c, 'bomIndex']);
    Route::post('boms', [$c, 'bomStore']);
    Route::get('boms/{bomVersion}', [$c, 'bomShow']);
    Route::put('boms/{bomVersion}', [$c, 'bomUpdate']);
    Route::delete('boms/{bomVersion}', [$c, 'bomDestroy']);
    Route::post('boms/{bomVersion}/activate', [$c, 'bomActivate']);
    Route::post('boms/{bomVersion}/obsolete', [$c, 'bomObsolete']);

    // Products
    Route::get('products', [$c, 'productIndex']);
    Route::post('products', [$c, 'productStore']);
    Route::put('products/{product}', [$c, 'productUpdate']);

    // Equipment
    Route::get('equipment', [$c, 'equipmentIndex']);
    Route::post('equipment', [$c, 'equipmentStore']);
    Route::put('equipment/{equipment}', [$c, 'equipmentUpdate']);
    Route::delete('equipment/{equipment}', [$c, 'equipmentDestroy']);

    // Manufacturing orders
    Route::get('orders', [$c, 'orderIndex']);
    Route::post('orders/preview', [$c, 'orderPreview']);
    Route::post('orders', [$c, 'orderStore']);
    Route::post('orders/from-invoice/{invoice}', [$c, 'orderFromInvoice']);
    Route::get('orders/{manufacturingOrder}', [$c, 'orderShow']);

    Route::get('orders/{o}/availability', [$c, 'availability']);
    Route::post('orders/{o}/reserve', [$c, 'reserve']);
    Route::post('orders/{o}/start', [$c, 'start']);
    Route::post('orders/{o}/pause', [$c, 'pause']);
    Route::post('orders/{o}/resume', [$c, 'resume']);
    Route::post('orders/{o}/issue', [$c, 'issue']);
    Route::post('orders/{o}/return', [$c, 'returnMaterial']);
    Route::post('orders/{o}/scrap', [$c, 'scrap']);

    // Operations and quality
    Route::post('orders/{o}/operations/{operation}', [$c, 'operation']);
    Route::post('orders/{o}/quality', [$c, 'quality']);
    Route::post('orders/{o}/receive', [$c, 'receive']);

    // Order lifecycle
    Route::post('orders/{o}/cancel', [$c, 'cancel']);
    Route::post('orders/{o}/close', [$c, 'close']);
});


/*
|--------------------------------------------------------------------------
| Independent Recipe & Production Management module
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth:sanctum',
    'resolve.tenant',
    'subscription',
])->prefix('recipe-production')->group(function () {
    $c = RecipeProductionController::class;

    Route::get('dashboard', [$c, 'dashboard']);

    // Products
    Route::get('products', [$c, 'products']);

    // Categories
    Route::get('categories', [$c, 'categories']);
    Route::post('categories', [$c, 'categoryStore']);
    Route::put('categories/{category}', [$c, 'categoryUpdate']);
    Route::delete('categories/{category}', [$c, 'categoryDestroy']);

    // Materials
    Route::get('materials', [$c, 'materials']);
    Route::post('materials', [$c, 'materialStore']);
    Route::put('materials/{material}', [$c, 'materialUpdate']);
    Route::delete('materials/{material}', [$c, 'materialDestroy']);

    // Recipes
    Route::get('recipes', [$c, 'recipes']);
    Route::post('recipes', [$c, 'recipeStore']);
    Route::put('recipes/{recipe}', [$c, 'recipeUpdate']);
    Route::delete('recipes/{recipe}', [$c, 'recipeDestroy']);

    // Production orders
    Route::get('orders', [$c, 'orders']);
    Route::post('orders', [$c, 'orderStore']);
    Route::get('orders/{order}', [$c, 'orderShow']);
    Route::post('orders/{order}/confirm', [$c, 'confirm']);

    // Reports
    Route::get('reports/costs', [$c, 'report']);
});