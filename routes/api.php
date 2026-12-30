<?php

use App\Http\Controllers\Api\V1\AdminFeesController;
use App\Http\Controllers\Api\V1\AgentTransactionsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CashAccountsController;
use App\Http\Controllers\Api\V1\DashboardReportsController;
use App\Http\Controllers\Api\V1\PhysicalPosController;
use App\Http\Controllers\Api\V1\UsersRolesController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', fn () => response()->json(['status' => 'ok', 'engine' => 'laravel']));
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware('auth.token')->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/verify-owner-pin', [AuthController::class, 'verifyOwnerPin']);

        // Dashboard & Reports
        Route::get('/dashboard/summary', [DashboardReportsController::class, 'summary']);
        Route::get('/reports/export-excel', [DashboardReportsController::class, 'exportExcel']);
        Route::get('/reports/whatsapp-summary', [DashboardReportsController::class, 'whatsappSummary']);

        // Cash Accounts & Ledger (Read)
        Route::get('/cash-accounts', [CashAccountsController::class, 'index']);
        Route::get('/cash-accounts/mutations', [CashAccountsController::class, 'mutations']);

        // Balance Management (Owner & Admin Saldo)
        Route::middleware('perm:can_edit_balance')->group(function () {
            Route::post('/cash-accounts', [CashAccountsController::class, 'store']);
            Route::patch('/cash-accounts/{id}', [CashAccountsController::class, 'update']);
            Route::delete('/cash-accounts/{id}', [CashAccountsController::class, 'destroy']);
            Route::post('/cash-accounts/{id}/adjust-initial', [CashAccountsController::class, 'adjustInitial']);
            Route::post('/cash-accounts/transfer', [CashAccountsController::class, 'transfer']);
            Route::post('/cash-accounts/operational', [CashAccountsController::class, 'operational']);
        });

        // Service Catalogs & Admin Fee Tiers
        Route::get('/service-catalogs', [AdminFeesController::class, 'listCatalogs']);
        Route::get('/admin-fee-tiers', [AdminFeesController::class, 'listTiers']);
        Route::get('/admin-fee-tiers/calculate', [AdminFeesController::class, 'calculate']);

        Route::middleware('perm:can_manage_tariffs')->group(function () {
            Route::post('/admin-fee-tiers', [AdminFeesController::class, 'createTier']);
            Route::patch('/admin-fee-tiers/{id}', [AdminFeesController::class, 'updateTier']);
            Route::delete('/admin-fee-tiers/{id}', [AdminFeesController::class, 'deleteTier']);
        });

        // Agent Transactions (Void enforces can_void_transactions OR valid PIN inside service)
        Route::get('/agent-transactions', [AgentTransactionsController::class, 'index']);
        Route::post('/agent-transactions', [AgentTransactionsController::class, 'store']);
        Route::post('/agent-transactions/{id}/void', [AgentTransactionsController::class, 'voidTx']);
        Route::post('/agent-transactions/{id}/settle-debt', [AgentTransactionsController::class, 'settleDebt']);
        Route::post('/agent-transactions/{id}/hand-over-cash', [AgentTransactionsController::class, 'handOverCash']);

        // Physical POS & Inventory
        Route::get('/products', [PhysicalPosController::class, 'listProducts']);
        Route::get('/products/stock-movements', [PhysicalPosController::class, 'listMovements']);
        Route::get('/products/by-barcode/{barcode}', [PhysicalPosController::class, 'findByBarcode']);

        Route::middleware('perm:can_manage_products')->group(function () {
            Route::post('/products', [PhysicalPosController::class, 'createProduct']);
            Route::patch('/products/{id}', [PhysicalPosController::class, 'updateProduct']);
            Route::post('/products/restock-batch', [PhysicalPosController::class, 'restockBatch']);
            Route::post('/products/{id}/restock', [PhysicalPosController::class, 'restock']);
            Route::post('/products/{id}/opname', [PhysicalPosController::class, 'opname']);
            Route::delete('/products/{id}', [PhysicalPosController::class, 'deleteProduct']);
            Route::get('/products-csv/template', [PhysicalPosController::class, 'productTemplate']);
            Route::get('/products-csv/export', [PhysicalPosController::class, 'exportProducts']);
            Route::post('/products-csv/import', [PhysicalPosController::class, 'importProducts']);
        });

        Route::get('/physical-sales', [PhysicalPosController::class, 'listSales']);
        Route::post('/physical-sales', [PhysicalPosController::class, 'createSale']);
        Route::post('/physical-sales/{id}/void', [PhysicalPosController::class, 'voidSale']);
        Route::post('/physical-sales/{id}/settle-debt', [PhysicalPosController::class, 'settleDebt']);

        // Users & Roles Management
        Route::middleware('perm:can_manage_users')->group(function () {
            Route::get('/roles', [UsersRolesController::class, 'listRoles']);
            Route::post('/roles', [UsersRolesController::class, 'createRole']);
            Route::patch('/roles/{id}', [UsersRolesController::class, 'updateRole']);
            Route::delete('/roles/{id}', [UsersRolesController::class, 'deleteRole']);

            Route::get('/users', [UsersRolesController::class, 'listUsers']);
            Route::post('/users', [UsersRolesController::class, 'createUser']);
            Route::patch('/users/{id}', [UsersRolesController::class, 'updateUser']);
        });
    });
});
