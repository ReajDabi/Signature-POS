<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DiscountKind;
use App\Enums\DiscountType;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Discount;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HqAndBranchDiscountCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_admin_can_create_update_and_toggle_global_and_branch_discounts_with_audit_trail(): void
    {
        $hq = User::factory()->hq()->create();
        $branch = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);

        // 1. Create global promo
        $this->actingAs($hq)
            ->post(route('hq.discounts.store'), [
                'label' => 'Year-End Glow 15%',
                'kind' => 'promo',
                'type' => 'percent',
                'value' => '15',
                'scope' => 'global',
                'starts_at' => '2026-12-01',
                'ends_at' => '2026-12-31',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.discounts.index'))
            ->assertSessionHas('status', 'Year-End Glow 15% published across all branches.');

        $discount = Discount::query()->where('label', 'Year-End Glow 15%')->firstOrFail();
        $this->assertNull($discount->branch_id);
        $this->assertSame(DiscountKind::Promo, $discount->kind);
        $this->assertSame(DiscountType::Percent, $discount->type);
        $this->assertSame('15.00', $discount->value);
        $this->assertTrue($discount->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'discount.created',
            'subject_type' => 'Discount',
            'subject_id' => $discount->id,
        ]);

        // 2. Update to branch-scoped flat discount
        $this->actingAs($hq)
            ->put(route('hq.discounts.update', $discount), [
                'label' => 'TCC VIP ₱200 Off',
                'kind' => 'discount',
                'type' => 'flat',
                'value' => '200.00',
                'scope' => 'branch',
                'branch_id' => $branch->id,
                'starts_at' => '',
                'ends_at' => '',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.discounts.index'))
            ->assertSessionHas('status', 'TCC VIP ₱200 Off updated.');

        $discount->refresh();
        $this->assertSame($branch->id, $discount->branch_id);
        $this->assertSame(DiscountKind::Discount, $discount->kind);
        $this->assertSame(DiscountType::Flat, $discount->type);
        $this->assertSame('200.00', $discount->value);

        // 3. Toggle active -> paused
        $this->actingAs($hq)
            ->patch(route('hq.discounts.toggle', $discount))
            ->assertRedirect(route('hq.discounts.index'))
            ->assertSessionHas('status', 'TCC VIP ₱200 Off paused.');

        $discount->refresh();
        $this->assertFalse($discount->is_active);

        $this->assertSame(
            2,
            AuditLog::query()
                ->where('action', 'discount.updated')
                ->where('subject_id', $discount->id)
                ->count()
        );
    }

    public function test_hq_discount_rejects_inverted_dates_and_over_100_percent(): void
    {
        $hq = User::factory()->hq()->create();

        $this->actingAs($hq)
            ->from(route('hq.discounts.index'))
            ->post(route('hq.discounts.store'), [
                'label' => 'Invalid Dates Promo',
                'kind' => 'promo',
                'type' => 'flat',
                'value' => '100.00',
                'scope' => 'global',
                'starts_at' => '2026-12-25',
                'ends_at' => '2026-12-10',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.discounts.index'))
            ->assertSessionHasErrors('ends_at');

        $this->actingAs($hq)
            ->from(route('hq.discounts.index'))
            ->post(route('hq.discounts.store'), [
                'label' => 'Over 100 Percent',
                'kind' => 'discount',
                'type' => 'percent',
                'value' => '105.00',
                'scope' => 'global',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.discounts.index'))
            ->assertSessionHasErrors('value');
    }

    public function test_branch_manager_can_manage_own_discounts_and_services_but_cannot_modify_global_or_other_branches(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $branchB = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);
        $managerA = User::factory()->manager($branchA)->create();

        $globalDiscount = Discount::create([
            'branch_id' => null,
            'label' => 'Senior Citizen 20%',
            'kind' => DiscountKind::Discount,
            'type' => DiscountType::Percent,
            'value' => '20.00',
            'is_active' => true,
        ]);

        $branchBDiscount = Discount::create([
            'branch_id' => $branchB->id,
            'label' => 'APK Exclusive ₱100',
            'kind' => DiscountKind::Promo,
            'type' => DiscountType::Flat,
            'value' => '100.00',
            'is_active' => true,
        ]);

        // Manager creates own branch discount (pinned to branchA even if branch_id is spoofed)
        $this->actingAs($managerA)
            ->post(route('manager.catalog.discounts.store'), [
                'branch_id' => $branchB->id,
                'label' => 'TCC Opening ₱150 Off',
                'kind' => 'promo',
                'type' => 'flat',
                'value' => '150',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.catalog.index'))
            ->assertSessionHas('status', 'TCC Opening ₱150 Off added.');

        $ownDiscount = Discount::withoutGlobalScopes()
            ->where('label', 'TCC Opening ₱150 Off')
            ->firstOrFail();
        $this->assertSame($branchA->id, $ownDiscount->branch_id);

        // Manager updates and toggles own branch discount
        $this->actingAs($managerA)
            ->put(route('manager.catalog.discounts.update', $ownDiscount), [
                'label' => 'TCC Opening ₱175 Off',
                'kind' => 'promo',
                'type' => 'flat',
                'value' => '175.00',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.catalog.index'));

        $this->actingAs($managerA)
            ->patch(route('manager.catalog.discounts.toggle', $ownDiscount))
            ->assertRedirect(route('manager.catalog.index'));

        $ownDiscount->refresh();
        $this->assertSame('TCC Opening ₱175 Off', $ownDiscount->label);
        $this->assertFalse($ownDiscount->is_active);

        // Manager creates & updates branch-specific service
        $this->actingAs($managerA)
            ->post(route('manager.catalog.services.store'), [
                'name' => 'TCC Express Blowout',
                'category' => 'Hair',
                'price' => '400.00',
                'duration_min' => '40',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.catalog.index'))
            ->assertSessionHas('status', 'TCC Express Blowout added to branch menu.');

        $ownService = Service::withoutGlobalScopes()
            ->where('name', 'TCC Express Blowout')
            ->firstOrFail();
        $this->assertSame($branchA->id, $ownService->branch_id);

        $this->actingAs($managerA)
            ->put(route('manager.catalog.services.update', $ownService), [
                'name' => 'TCC Express Blowout Plus',
                'category' => 'Hair',
                'price' => '450.00',
                'duration_min' => '45',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.catalog.index'));

        $ownService->refresh();
        $this->assertSame('TCC Express Blowout Plus', $ownService->name);
        $this->assertSame('450.00', $ownService->price);

        // Manager cannot edit or toggle HQ Global discount (403)
        $this->actingAs($managerA)
            ->patch(route('manager.catalog.discounts.toggle', $globalDiscount))
            ->assertForbidden();

        $this->actingAs($managerA)
            ->put(route('manager.catalog.discounts.update', $globalDiscount), [
                'label' => 'Hacked Global',
                'kind' => 'discount',
                'type' => 'percent',
                'value' => '50.00',
                'is_active' => '1',
            ])
            ->assertForbidden();

        // Manager cannot access another branch's discount (BranchOrGlobalScope returns 404)
        $this->actingAs($managerA)
            ->patch(route('manager.catalog.discounts.toggle', $branchBDiscount))
            ->assertNotFound();
    }
}
