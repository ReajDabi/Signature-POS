<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Commission;
use App\Models\Discount;
use App\Models\ImportBatch;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TenantContext;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_seeder_populates_all_wave_2_portals_cleanly(): void
    {
        $this->seed([RoleSeeder::class, DemoDataSeeder::class]);

        $this->assertSame(3, Branch::query()->count());
        $this->assertSame(7, User::query()->count());
        $this->assertTrue(Discount::withoutGlobalScopes()->whereNull('branch_id')->where('label', 'Holiday Glam 15% Off')->exists());
        $this->assertSame(5, Transaction::withoutGlobalScopes()->where('status', TransactionStatus::Completed->value)->count());
        $this->assertSame(1, Transaction::withoutGlobalScopes()->where('status', TransactionStatus::Voided->value)->count());
        $this->assertTrue(Commission::withoutGlobalScopes()->where('is_paid', true)->exists());
        $this->assertTrue(Commission::withoutGlobalScopes()->where('is_paid', false)->exists());
        $this->assertSame(1, ImportBatch::withoutGlobalScopes()->count());
        $this->assertGreaterThanOrEqual(7, AuditLog::query()->count());

        $hq = User::query()->where('username', 'hq.admin')->firstOrFail();
        $manager = User::query()->where('username', 'mgr.center')->firstOrFail();
        $cashier = User::query()->where('username', 'cashier.center')->firstOrFail();

        foreach ([
            'hq.dashboard',
            'hq.branches.index',
            'hq.services.index',
            'hq.products.index',
            'hq.discounts.index',
            'hq.users.index',
            'hq.reports.index',
            'hq.audit.index',
        ] as $routeName) {
            app()->forgetInstance(TenantContext::class);
            $this->actingAs($hq)->get(route($routeName))->assertOk();
        }

        foreach ([
            'manager.dashboard',
            'manager.transactions.index',
            'manager.inventory.index',
            'manager.imports.index',
            'manager.technicians.index',
            'manager.catalog.index',
            'manager.staff.index',
            'manager.audit.index',
        ] as $routeName) {
            app()->forgetInstance(TenantContext::class);
            $this->actingAs($manager)->get(route($routeName))->assertOk();
        }

        foreach ([
            'cashier.pos',
            'cashier.transactions.index',
        ] as $routeName) {
            app()->forgetInstance(TenantContext::class);
            $this->actingAs($cashier)->get(route($routeName))->assertOk();
        }
    }
}
