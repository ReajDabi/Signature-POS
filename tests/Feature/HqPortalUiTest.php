<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class HqPortalUiTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['hq.dashboard', '/hq', 'Network Snapshot', 'Daily Revenue'])]
    #[TestWith(['hq.branches.index', '/hq/branches', 'Salon Branches', 'No matching branches found.'])]
    #[TestWith(['hq.services.index', '/hq/services', 'Global Services & BOM', 'No matching services found.'])]
    #[TestWith(['hq.products.index', '/hq/products', 'Global Products', 'No matching products found.'])]
    #[TestWith(['hq.discounts.index', '/hq/discounts', 'Global Discounts & Promos', 'No matching discounts or promos found.'])]
    #[TestWith(['hq.users.index', '/hq/users', 'Team & Roles', 'hq@signature.test'])]
    #[TestWith(['hq.audit.index', '/hq/audit', 'Audit Log', 'Read-Only Ledger'])]
    #[TestWith(['hq.reports.index', '/hq/reports', 'Sales & Commissions', 'Commission Ledger'])]
    public function test_hq_portal_route_renders_expected_view_and_content(
        string $routeName,
        string $expectedPath,
        string $expectedHeading,
        string $expectedBodyText,
    ): void {
        $hq = User::factory()->hq()->create(['email' => 'hq@signature.test']);

        $this->assertSame(url($expectedPath), route($routeName));

        $this->actingAs($hq)
            ->get(route($routeName))
            ->assertOk()
            ->assertSee('HQ Global Scope')
            ->assertSee($expectedHeading)
            ->assertSee($expectedBodyText)
            ->assertDontSee('&amp;amp;', false)
            ->assertDontSee('Soon');
    }

    public function test_hq_dashboard_and_products_render_9px_low_stock_badges(): void
    {
        $hq = User::factory()->hq()->create();

        $this->actingAs($hq)
            ->get(route('hq.dashboard'))
            ->assertOk()
            ->assertSee('sig-low-stock-badge')
            ->assertSee('Low-Stock Watchlist');

        $this->actingAs($hq)
            ->get(route('hq.products.index'))
            ->assertOk()
            ->assertSee('sig-low-stock-badge');
    }
}
