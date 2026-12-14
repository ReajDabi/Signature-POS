<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagerInventoryAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_branch_manager_can_restock_and_deduct_inventory_with_logs_and_audit(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();
        $product = Product::create([
            'name' => 'Rebond Cream',
            'unit' => 'jar',
            'is_active' => true,
        ]);

        $inventory = BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'qty_on_hand' => '5.00',
            'low_stock_threshold' => '4.00',
        ]);

        // Restock +10.00 -> 15.00
        $this->actingAs($manager)
            ->patch(route('manager.inventory.update', $inventory), [
                'mode' => 'restock',
                'qty' => '10',
                'low_stock_threshold' => '6',
            ])
            ->assertRedirect(route('manager.inventory.index'))
            ->assertSessionHas('status', 'Updated Rebond Cream stock.');

        $inventory->refresh();
        $this->assertSame('15.00', $inventory->qty_on_hand);
        $this->assertSame('6.00', $inventory->low_stock_threshold);

        $this->assertDatabaseHas('inventory_logs', [
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'user_id' => $manager->id,
            'change_qty' => '10.00',
            'reason' => 'restock',
        ]);

        // Deduct -3.00 -> 12.00
        $this->actingAs($manager)
            ->patch(route('manager.inventory.update', $inventory), [
                'mode' => 'deduct',
                'qty' => '3',
                'low_stock_threshold' => '6',
            ])
            ->assertRedirect(route('manager.inventory.index'));

        $inventory->refresh();
        $this->assertSame('12.00', $inventory->qty_on_hand);

        $this->assertDatabaseHas('inventory_logs', [
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'user_id' => $manager->id,
            'change_qty' => '-3.00',
            'reason' => 'adjustment',
        ]);

        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', 'inventory.restocked')
                ->where('subject_id', $inventory->id)
                ->count()
        );
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('action', 'inventory.deducted')
                ->where('subject_id', $inventory->id)
                ->count()
        );
    }

    public function test_manager_cannot_overdraw_stock_or_modify_another_branches_inventory(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC']);
        $branchB = Branch::factory()->create(['code' => 'DVO']);
        $managerA = User::factory()->manager($branchA)->create();
        $cashierA = User::factory()->cashier($branchA)->create();

        $product = Product::create([
            'name' => 'Hair Serum 100ml',
            'unit' => 'bottle',
            'is_active' => true,
        ]);

        $inventoryA = BranchInventory::create([
            'branch_id' => $branchA->id,
            'product_id' => $product->id,
            'qty_on_hand' => '4.00',
            'low_stock_threshold' => '5.00',
        ]);

        $inventoryB = BranchInventory::create([
            'branch_id' => $branchB->id,
            'product_id' => $product->id,
            'qty_on_hand' => '20.00',
            'low_stock_threshold' => '5.00',
        ]);

        // Overdraft rejected
        $this->actingAs($managerA)
            ->from(route('manager.inventory.index'))
            ->patch(route('manager.inventory.update', $inventoryA), [
                'mode' => 'deduct',
                'qty' => '5',
                'low_stock_threshold' => '5',
            ])
            ->assertRedirect(route('manager.inventory.index'))
            ->assertSessionHasErrors('qty');

        $inventoryA->refresh();
        $this->assertSame('4.00', $inventoryA->qty_on_hand);
        $this->assertSame(0, InventoryLog::query()->where('branch_id', $branchA->id)->count());

        // Cross-branch isolation (BelongsToBranch global scope returns 404)
        $this->actingAs($managerA)
            ->patch(route('manager.inventory.update', $inventoryB), [
                'mode' => 'restock',
                'qty' => '10',
                'low_stock_threshold' => '5',
            ])
            ->assertNotFound();

        // Cashier forbidden
        $this->actingAs($cashierA)
            ->patch(route('manager.inventory.update', $inventoryA), [
                'mode' => 'restock',
                'qty' => '10',
                'low_stock_threshold' => '5',
            ])
            ->assertForbidden();
    }
}
