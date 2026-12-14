<?php

use App\Enums\UserRole;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Cashier\PosController as CashierPosController;
use App\Http\Controllers\Cashier\ShiftTransactionController as CashierShiftTransactionController;
use App\Http\Controllers\Hq\AuditController as HqAuditController;
use App\Http\Controllers\Hq\DashboardController as HqDashboardController;
use App\Http\Controllers\Hq\ProductController as HqProductController;
use App\Http\Controllers\Hq\ReportController as HqReportController;
use App\Http\Controllers\Hq\ServiceController as HqServiceController;
use App\Http\Controllers\Hq\UserController as HqUserController;
use App\Http\Controllers\Manager\AuditController as ManagerAuditController;
use App\Http\Controllers\Manager\ImportController as ManagerImportController;
use App\Http\Controllers\Manager\InventoryController as ManagerInventoryController;
use App\Http\Controllers\Manager\StaffController as ManagerStaffController;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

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
        Route::get('/branches', fn (): View => view('hq.branches.index'))->name('branches.index');
        Route::get('/services', [HqServiceController::class, 'index'])->name('services.index');
        Route::post('/services', [HqServiceController::class, 'store'])->name('services.store');
        Route::put('/services/{service}', [HqServiceController::class, 'update'])->name('services.update');
        Route::patch('/services/{service}/toggle', [HqServiceController::class, 'toggle'])->name('services.toggle');
        Route::put('/services/{service}/bom', [HqServiceController::class, 'syncBom'])->name('services.bom.update');
        Route::get('/products', [HqProductController::class, 'index'])->name('products.index');
        Route::post('/products', [HqProductController::class, 'store'])->name('products.store');
        Route::put('/products/{product}', [HqProductController::class, 'update'])->name('products.update');
        Route::patch('/products/{product}/toggle', [HqProductController::class, 'toggle'])->name('products.toggle');
        Route::get('/discounts', fn (): View => view('hq.discounts.index'))->name('discounts.index');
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
        Route::get('/', fn (): View => view('manager.dashboard'))->name('dashboard');
        Route::get('/transactions', fn (): View => view('manager.transactions.index'))->name('transactions.index');
        Route::get('/inventory', [ManagerInventoryController::class, 'index'])->name('inventory.index');
        Route::patch('/inventory/{inventory}', [ManagerInventoryController::class, 'update'])->name('inventory.update');
        Route::get('/imports', [ManagerImportController::class, 'index'])->name('imports.index');
        Route::post('/imports', [ManagerImportController::class, 'store'])->name('imports.store');
        Route::get('/technicians', fn (): View => view('manager.technicians.index'))->name('technicians.index');
        Route::get('/catalog', fn (): View => view('manager.catalog.index'))->name('catalog.index');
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
