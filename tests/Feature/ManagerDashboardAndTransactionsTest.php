<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Commission;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerDashboardAndTransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_dashboard_displays_live_branch_kpis_watchlist_and_transactions(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();
        $cashier = User::factory()->cashier($branch)->create();

        $product = Product::create(['name' => 'Rebond Cream', 'unit' => 'jar', 'is_active' => true]);
        BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'qty_on_hand' => '2.00',
            'low_stock_threshold' => '2.00',
        ]);

        $tech = Technician::create([
            'branch_id' => $branch->id,
            'name' => 'Maria Santos',
            'commission_rate' => '15.00',
            'is_active' => true,
        ]);

        $service = Service::create([
            'branch_id' => null,
            'name' => 'Rebond',
            'category' => 'Hair',
            'price' => '2500.00',
            'duration_min' => 180,
            'is_active' => true,
        ]);
        $service->products()->attach($product->id, ['qty_consumed' => '1.00']);

        $this->actingAs($cashier)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'dash-live-001',
                'cash_tendered' => '2500.00',
                'items' => [
                    ['service_id' => $service->id, 'technician_id' => $tech->id, 'qty' => 1],
                ],
            ])
            ->assertSuccessful();

        app()->forgetInstance(TenantContext::class);

        $this->actingAs($manager)
            ->get(route('manager.dashboard'))
            ->assertOk()
            ->assertSee('Tagum City Center')
            ->assertSee('2,500.00')
            ->assertSee('375.00')
            ->assertSee('Rebond Cream')
            ->assertSee('TX-TCC-001');
    }

    public function test_branch_manager_can_void_completed_transaction_reversing_stock_and_unpaid_commissions(): void
    {
        $branchA = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $branchB = Branch::factory()->create(['name' => 'Apokon', 'code' => 'APK']);
        $managerA = User::factory()->manager($branchA)->create();
        $managerB = User::factory()->manager($branchB)->create();
        $cashierA = User::factory()->cashier($branchA)->create();

        $product = Product::create(['name' => 'Hair Color Tube', 'unit' => 'tube', 'is_active' => true]);
        $inventoryA = BranchInventory::create([
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'qty_on_hand' => '10.00',
            'low_stock_threshold' => '3.00',
        ]);

        $techA = Technician::create([
            'branch_id' => $branchA->id,
            'name' => 'Jun Reyes',
            'commission_rate' => '12.00',
            'is_active' => true,
        ]);

        $service = Service::create([
            'branch_id' => null,
            'name' => 'Hair Color (Full)',
            'category' => 'Hair',
            'price' => '1800.00',
            'duration_min' => 120,
            'is_active' => true,
        ]);
        $service->products()->attach($product->id, ['qty_consumed' => '2.50']);

        $this->actingAs($cashierA)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'void-flow-001',
                'cash_tendered' => '2000.00',
                'items' => [
                    ['service_id' => $service->id, 'technician_id' => $techA->id, 'qty' => 1],
                ],
            ])
            ->assertSuccessful();

        $tx = Transaction::withoutGlobalScopes()->where('branch_id', $branchA->id)->firstOrFail();

        $this->assertSame('7.50', (string) $inventoryA->fresh()->qty_on_hand);
        $this->assertSame(1, Commission::withoutGlobalScopes()->where('branch_id', $branchA->id)->count());

        app()->forgetInstance(TenantContext::class);

        // Manager from Branch B cannot void Branch A's transaction.
        $this->actingAs($managerB)
            ->patch(route('manager.transactions.void', $tx), [
                'void_reason' => 'Cross-tenant attempt',
            ])
            ->assertForbidden();

        app()->forgetInstance(TenantContext::class);

        // Manager A voids the transaction with a valid reason.
        $this->actingAs($managerA)
            ->patch(route('manager.transactions.void', $tx), [
                'void_reason' => 'Duplicate entry by cashier',
            ])
            ->assertRedirect(route('manager.transactions.index'))
            ->assertSessionHas('status', "{$tx->reference} marked as voided.");

        $freshTx = Transaction::withoutGlobalScopes()->findOrFail($tx->id);
        $this->assertSame(TransactionStatus::Voided, $freshTx->status);
        $this->assertSame('Duplicate entry by cashier', $freshTx->void_reason);
        $this->assertSame($managerA->id, $freshTx->voided_by);
        $this->assertNotNull($freshTx->voided_at);

        // Stock restored to 10.00 with an append-only 'void' inventory log entry.
        $this->assertSame('10.00', (string) $inventoryA->fresh()->qty_on_hand);
        $this->assertDatabaseHas('inventory_logs', [
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'user_id' => $managerA->id,
            'change_qty' => '2.50',
            'reason' => 'void',
        ]);
        $this->assertSame(2, InventoryLog::withoutGlobalScopes()->where('branch_id', $branchA->id)->count());

        // Unpaid commission removed.
        $this->assertSame(0, Commission::withoutGlobalScopes()->where('branch_id', $branchA->id)->count());

        // Append-only audit log recorded.
        $this->assertDatabaseHas('audit_logs', [
            'branch_id' => $branchA->id,
            'user_id' => $managerA->id,
            'action' => 'transaction.voided',
            'subject_type' => 'Transaction',
            'subject_id' => $tx->id,
        ]);

        // Re-voiding an already voided transaction is rejected.
        $this->actingAs($managerA)
            ->patch(route('manager.transactions.void', $tx), [
                'void_reason' => 'Second void attempt',
            ])
            ->assertSessionHasErrors('void_reason');

        $this->assertSame(1, AuditLog::query()->where('action', 'transaction.voided')->count());
    }

    public function test_branch_manager_cannot_void_transaction_with_already_paid_commission(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();
        $cashier = User::factory()->cashier($branch)->create();

        $tech = Technician::create([
            'branch_id' => $branch->id,
            'name' => 'Ana Dela Cruz',
            'commission_rate' => '10.00',
            'is_active' => true,
        ]);

        $service = Service::create([
            'branch_id' => null,
            'name' => 'Pedicure',
            'category' => 'Nail',
            'price' => '300.00',
            'duration_min' => 45,
            'is_active' => true,
        ]);

        $this->actingAs($cashier)
            ->postJson(route('cashier.checkout.store'), [
                'idempotency_key' => 'void-paid-comm-001',
                'cash_tendered' => '500.00',
                'items' => [
                    ['service_id' => $service->id, 'technician_id' => $tech->id, 'qty' => 1],
                ],
            ])
            ->assertSuccessful();

        $tx = Transaction::withoutGlobalScopes()->where('branch_id', $branch->id)->firstOrFail();

        Commission::withoutGlobalScopes()->update(['is_paid' => true, 'paid_at' => now()]);

        app()->forgetInstance(TenantContext::class);

        $this->actingAs($manager)
            ->patch(route('manager.transactions.void', $tx), [
                'void_reason' => 'Late void request',
            ])
            ->assertSessionHasErrors('void_reason');

        $this->assertSame(TransactionStatus::Completed, Transaction::withoutGlobalScopes()->findOrFail($tx->id)->status);
    }
}
