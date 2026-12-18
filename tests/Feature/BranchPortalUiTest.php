<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BranchPortalUiTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['manager.dashboard', '/manager', 'Tagum City Center', 'Stock Watchlist'])]
    #[TestWith(['manager.transactions.index', '/manager/transactions', 'Branch Transactions', 'No matching transactions found.'])]
    #[TestWith(['manager.inventory.index', '/manager/inventory', 'Branch Inventory', 'No matching inventory items.'])]
    #[TestWith(['manager.imports.index', '/manager/imports', 'CSV Imports', 'No CSV imports yet.'])]
    #[TestWith(['manager.technicians.index', '/manager/technicians', 'Technicians & Commissions', 'No matching technicians.'])]
    #[TestWith(['manager.catalog.index', '/manager/catalog', 'Branch Discounts', 'No discounts or promos yet.'])]
    #[TestWith(['manager.staff.index', '/manager/staff', 'Branch Staff', 'manager.center@signature.test'])]
    #[TestWith(['manager.audit.index', '/manager/audit', 'Branch Audit Log', 'Read-Only Ledger'])]
    public function test_manager_portal_route_renders_expected_view_and_content(
        string $routeName,
        string $expectedPath,
        string $expectedHeading,
        string $expectedBodyText,
    ): void {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create(['email' => 'manager.center@signature.test']);

        $this->assertSame(url($expectedPath), route($routeName));

        $this->actingAs($manager)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('TX-TCC-041')
            ->assertDontSee('tcc-nov-restock.csv')
            ->assertDontSee('Holiday Glam 15% Off (HQ Promo)')
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
    }

    public function test_manager_dashboard_and_inventory_render_9px_low_stock_badges(): void
    {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $manager = User::factory()->manager($branch)->create();

        $product = Product::create(['name' => 'Rebond Cream', 'unit' => 'jar', 'is_active' => true]);
        BranchInventory::create([
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'qty_on_hand' => '2.00',
            'low_stock_threshold' => '2.00',
        ]);

        $this->actingAs($manager)
            ->get(route('manager.dashboard'))
            ->assertOk()
            ->assertSee('sig-low-stock-badge');

        $this->actingAs($manager)
            ->get(route('manager.inventory.index'))
            ->assertOk()
            ->assertSee('sig-low-stock-badge');
    }

    #[TestWith(['cashier.pos', '/cashier', 'Current Ticket', 'No matching services found.'])]
    #[TestWith(['cashier.transactions.index', '/cashier/transactions', 'Shift Transactions', 'No transactions recorded today.'])]
    public function test_cashier_portal_route_renders_expected_view_and_content(
        string $routeName,
        string $expectedPath,
        string $expectedHeading,
        string $expectedBodyText,
    ): void {
        $branch = Branch::factory()->create(['name' => 'Tagum City Center', 'code' => 'TCC']);
        $cashier = User::factory()->cashier($branch)->create();

        $this->assertSame(url($expectedPath), route($routeName));

        $this->actingAs($cashier)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('Tagum City Center · TCC')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('TX-TCC-041')
            ->assertDontSee('tcc-nov-restock.csv')
            ->assertDontSee('Holiday Glam 15% Off (HQ Promo)')
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
    }
}
