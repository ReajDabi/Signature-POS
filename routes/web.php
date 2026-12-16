<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Cashier\PosController as CashierPosController;
use App\Http\Controllers\Cashier\ShiftTransactionController as CashierShiftTransactionController;
use App\Http\Controllers\Hq\AuditController as HqAuditController;
use App\Http\Controllers\Hq\BranchController as HqBranchController;
use App\Http\Controllers\Hq\DashboardController as HqDashboardController;
use App\Http\Controllers\Hq\DiscountController as HqDiscountController;
use App\Http\Controllers\Hq\ProductController as HqProductController;
use App\Http\Controllers\Hq\ReportController as HqReportController;
use App\Http\Controllers\Hq\ServiceController as HqServiceController;
use App\Http\Controllers\Hq\UserController as HqUserController;
use App\Http\Controllers\Manager\AuditController as ManagerAuditController;
use App\Http\Controllers\Manager\CatalogController as ManagerCatalogController;
use App\Http\Controllers\Manager\DashboardController as ManagerDashboardController;
use App\Http\Controllers\Manager\ImportController as ManagerImportController;
use App\Http\Controllers\Manager\InventoryController as ManagerInventoryController;
use App\Http\Controllers\Manager\StaffController as ManagerStaffController;
use App\Http\Controllers\Manager\TechnicianController as ManagerTechnicianController;
use App\Http\Controllers\Manager\TransactionController as ManagerTransactionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('home');
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

// HQ Super Admin Portal routes
Route::prefix('hq')
    ->name('hq.')
    ->middleware(['auth', 'role:'.UserRole::HqAdmin->value])
    ->group(function (): void {
        Route::get('/', [HqDashboardController::class, 'index'])->name('dashboard');
        Route::get('/branches', [HqBranchController::class, 'index'])->name('branches.index');
        Route::post('/branches', [HqBranchController::class, 'store'])->name('branches.store');
        Route::put('/branches/{branch}', [HqBranchController::class, 'update'])->name('branches.update');
        Route::patch('/branches/{branch}/toggle', [HqBranchController::class, 'toggle'])->name('branches.toggle');
        Route::get('/services', [HqServiceController::class, 'index'])->name('services.index');
        Route::post('/services', [HqServiceController::class, 'store'])->name('services.store');
        Route::put('/services/{service}', [HqServiceController::class, 'update'])->name('services.update');
        Route::patch('/services/{service}/toggle', [HqServiceController::class, 'toggle'])->name('services.toggle');
        Route::put('/services/{service}/bom', [HqServiceController::class, 'syncBom'])->name('services.bom.update');
        Route::get('/products', [HqProductController::class, 'index'])->name('products.index');
        Route::post('/products', [HqProductController::class, 'store'])->name('products.store');
        Route::put('/products/{product}', [HqProductController::class, 'update'])->name('products.update');
        Route::patch('/products/{product}/toggle', [HqProductController::class, 'toggle'])->name('products.toggle');
        Route::get('/discounts', [HqDiscountController::class, 'index'])->name('discounts.index');
        Route::post('/discounts', [HqDiscountController::class, 'store'])->name('discounts.store');
        Route::put('/discounts/{discount}', [HqDiscountController::class, 'update'])->name('discounts.update');
        Route::patch('/discounts/{discount}/toggle', [HqDiscountController::class, 'toggle'])->name('discounts.toggle');
        Route::get('/users', [HqUserController::class, 'index'])->name('users.index');
        Route::post('/users', [HqUserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [HqUserController::class, 'update'])->name('users.update');
        Route::get('/audit', [HqAuditController::class, 'index'])->name('audit.index');
        Route::get('/reports', [HqReportController::class, 'index'])->name('reports.index');
    });

// Branch Manager Portal routes
Route::prefix('manager')
    ->name('manager.')
    ->middleware(['auth', 'role:'.UserRole::BranchManager->value])
    ->group(function (): void {
        Route::get('/', [ManagerDashboardController::class, 'index'])->name('dashboard');
        Route::get('/transactions', [ManagerTransactionController::class, 'index'])->name('transactions.index');
        Route::patch('/transactions/{transaction}/void', [ManagerTransactionController::class, 'void'])->name('transactions.void');
        Route::get('/inventory', [ManagerInventoryController::class, 'index'])->name('inventory.index');
        Route::patch('/inventory/{inventory}', [ManagerInventoryController::class, 'update'])->name('inventory.update');
        Route::get('/imports', [ManagerImportController::class, 'index'])->name('imports.index');
        Route::post('/imports', [ManagerImportController::class, 'store'])->name('imports.store');
        Route::get('/technicians', [ManagerTechnicianController::class, 'index'])->name('technicians.index');
        Route::post('/technicians', [ManagerTechnicianController::class, 'store'])->name('technicians.store');
        Route::put('/technicians/{technician}', [ManagerTechnicianController::class, 'update'])->name('technicians.update');
        Route::patch('/technicians/{technician}/toggle', [ManagerTechnicianController::class, 'toggle'])->name('technicians.toggle');
        Route::patch('/commissions/{commission}/pay', [ManagerTechnicianController::class, 'markPaid'])->name('commissions.pay');
        Route::post('/commissions/pay-bulk', [ManagerTechnicianController::class, 'markBulkPaid'])->name('commissions.pay_bulk');
        Route::get('/catalog', [ManagerCatalogController::class, 'index'])->name('catalog.index');
        Route::post('/catalog/discounts', [ManagerCatalogController::class, 'storeDiscount'])->name('catalog.discounts.store');
        Route::put('/catalog/discounts/{discount}', [ManagerCatalogController::class, 'updateDiscount'])->name('catalog.discounts.update');
        Route::patch('/catalog/discounts/{discount}/toggle', [ManagerCatalogController::class, 'toggleDiscount'])->name('catalog.discounts.toggle');
        Route::post('/catalog/services', [ManagerCatalogController::class, 'storeService'])->name('catalog.services.store');
        Route::put('/catalog/services/{service}', [ManagerCatalogController::class, 'updateService'])->name('catalog.services.update');
        Route::get('/staff', [ManagerStaffController::class, 'index'])->name('staff.index');
        Route::post('/staff', [ManagerStaffController::class, 'store'])->name('staff.store');
        Route::put('/staff/{staff}', [ManagerStaffController::class, 'update'])->name('staff.update');
        Route::get('/audit', [ManagerAuditController::class, 'index'])->name('audit.index');
    });

// Branch Cashier POS routes
Route::prefix('cashier')
    ->name('cashier.')
    ->middleware(['auth', 'role:'.UserRole::BranchCashier->value])
    ->group(function (): void {
        Route::get('/', [CashierPosController::class, 'index'])->name('pos');
        Route::post('/checkout', [CashierPosController::class, 'store'])
            ->middleware('throttle:checkout')
            ->name('checkout.store');
        Route::get('/transactions', [CashierShiftTransactionController::class, 'index'])->name('transactions.index');
    });

Route::get('/health', fn () => response()->json(['status' => 'ok'], 200))->name('health');
