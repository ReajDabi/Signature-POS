<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Commission;
use App\Models\Service;
use App\Models\Technician;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HqBranchesAndManagerTechniciansTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_admin_can_create_update_and_toggle_branches_with_audit_trail(): void
    {
        $hq = User::factory()->hq()->create();
        $branch = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $manager = User::factory()->manager($branch)->create();

        // 1. Create branch
        $this->actingAs($hq)
            ->post(route('hq.branches.store'), [
                'name' => 'Magugpo South',
                'code' => 'mgs',
                'address' => 'Purok 4, Magugpo South',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.branches.index'))
            ->assertSessionHas('status', 'Magugpo South added.');

        $created = Branch::query()->where('code', 'MGS')->firstOrFail();
        $this->assertSame('Magugpo South', $created->name);
        $this->assertSame('Purok 4, Magugpo South', $created->address);
        $this->assertTrue($created->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'branch.created',
            'subject_type' => 'Branch',
            'subject_id' => $created->id,
        ]);

        // 2. Update branch
        $this->actingAs($hq)
            ->put(route('hq.branches.update', $created), [
                'name' => 'Magugpo South Flagship',
                'code' => 'mgf',
                'address' => 'National Highway, Magugpo South',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.branches.index'))
            ->assertSessionHas('status', 'Magugpo South Flagship updated.');

        $created->refresh();
        $this->assertSame('Magugpo South Flagship', $created->name);
        $this->assertSame('MGF', $created->code);

        // 3. Toggle active -> deactivated
        $this->actingAs($hq)
            ->patch(route('hq.branches.toggle', $created))
            ->assertRedirect(route('hq.branches.index'))
            ->assertSessionHas('status', 'Magugpo South Flagship (MGF) deactivated.');

        $created->refresh();
        $this->assertFalse($created->is_active);

        $this->assertSame(
            2,
            AuditLog::query()
                ->where('action', 'branch.updated')
                ->where('subject_id', $created->id)
                ->count()
        );

        // 4. Duplicate branch code rejected case-insensitively
        $this->actingAs($hq)
            ->from(route('hq.branches.index'))
            ->post(route('hq.branches.store'), [
                'name' => 'Another Branch',
                'code' => 'mgf',
                'address' => '',
                'is_active' => '1',
            ])
            ->assertRedirect(route('hq.branches.index'))
            ->assertSessionHasErrors('code');

        // 5. Non-HQ role forbidden
        $this->actingAs($manager)
            ->post(route('hq.branches.store'), [
                'name' => 'Unauthorized Branch',
                'code' => 'UNB',
                'address' => '',
                'is_active' => '1',
            ])
            ->assertForbidden();
    }

    public function test_branch_manager_can_manage_technicians_and_settle_commissions_with_tenant_isolation(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $branchB = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);
        $managerA = User::factory()->manager($branchA)->create();
        $cashierA = User::factory()->cashier($branchA)->create();
        $cashierB = User::factory()->cashier($branchB)->create();

        // 1. Create technician pinned to branchA
        $this->actingAs($managerA)
            ->post(route('manager.technicians.store'), [
                'branch_id' => $branchB->id,
                'name' => 'Maria Santos',
                'commission_rate' => '15',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.technicians.index'))
            ->assertSessionHas('status', 'Maria Santos added to branch team.');

        $techA = Technician::withoutGlobalScopes()
            ->where('name', 'Maria Santos')
            ->firstOrFail();
        $this->assertSame($branchA->id, $techA->branch_id);
        $this->assertSame('15.00', $techA->commission_rate);
        $this->assertTrue($techA->is_active);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'technician.created',
            'branch_id' => $branchA->id,
            'subject_type' => 'Technician',
            'subject_id' => $techA->id,
        ]);

        // 2. Update technician rate and toggle status
        $this->actingAs($managerA)
            ->put(route('manager.technicians.update', $techA), [
                'name' => 'Maria Santos-Reyes',
                'commission_rate' => '18.50',
                'is_active' => '1',
            ])
            ->assertRedirect(route('manager.technicians.index'))
            ->assertSessionHas('status', 'Maria Santos-Reyes updated.');

        $this->actingAs($managerA)
            ->patch(route('manager.technicians.toggle', $techA))
            ->assertRedirect(route('manager.technicians.index'))
            ->assertSessionHas('status', 'Maria Santos-Reyes deactivated.');

        $techA->refresh();
        $this->assertSame('Maria Santos-Reyes', $techA->name);
        $this->assertSame('18.50', $techA->commission_rate);
        $this->assertFalse($techA->is_active);

        // 3. Single and bulk commission payouts with cross-branch protection
        $service = Service::factory()->create([
            'branch_id' => null,
            'name' => 'Rebond',
            'price' => '2500.00',
        ]);

        $txA = Transaction::create([
            'branch_id' => $branchA->id,
            'cashier_id' => $cashierA->id,
            'reference' => 'TX-TCC-101',
            'subtotal' => '5000.00',
            'discount' => '0.00',
            'total' => '5000.00',
            'payment_method' => 'cash',
            'status' => 'completed',
        ]);

        $itemA1 = TransactionItem::create([
            'transaction_id' => $txA->id,
            'branch_id' => $branchA->id,
            'service_id' => $service->id,
            'technician_id' => $techA->id,
            'qty' => 1,
            'unit_price' => '2500.00',
            'line_total' => '2500.00',
        ]);

        $itemA2 = TransactionItem::create([
            'transaction_id' => $txA->id,
            'branch_id' => $branchA->id,
            'service_id' => $service->id,
            'technician_id' => $techA->id,
            'qty' => 1,
            'unit_price' => '2500.00',
            'line_total' => '2500.00',
        ]);

        $commA1 = Commission::create([
            'branch_id' => $branchA->id,
            'transaction_item_id' => $itemA1->id,
            'technician_id' => $techA->id,
            'rate' => '15.00',
            'amount' => '375.00',
            'is_paid' => false,
        ]);

        $commA2 = Commission::create([
            'branch_id' => $branchA->id,
            'transaction_item_id' => $itemA2->id,
            'technician_id' => $techA->id,
            'rate' => '15.00',
            'amount' => '375.00',
            'is_paid' => false,
        ]);

        app()->forgetInstance(TenantContext::class);
        // Create branch B technician & commission
        $techB = Technician::withoutGlobalScopes()->create([
            'branch_id' => $branchB->id,
            'name' => 'Belen Cruz',
            'commission_rate' => '12.00',
            'is_active' => true,
        ]);

        $txB = Transaction::withoutGlobalScopes()->create([
            'branch_id' => $branchB->id,
            'cashier_id' => $cashierB->id,
            'reference' => 'TX-APK-101',
            'subtotal' => '2500.00',
            'discount' => '0.00',
            'total' => '2500.00',
            'payment_method' => 'cash',
            'status' => 'completed',
        ]);

        $itemB1 = TransactionItem::withoutGlobalScopes()->create([
            'transaction_id' => $txB->id,
            'branch_id' => $branchB->id,
            'service_id' => $service->id,
            'technician_id' => $techB->id,
            'qty' => 1,
            'unit_price' => '2500.00',
            'line_total' => '2500.00',
        ]);

        $commB1 = Commission::withoutGlobalScopes()->create([
            'branch_id' => $branchB->id,
            'transaction_item_id' => $itemB1->id,
            'technician_id' => $techB->id,
            'rate' => '12.00',
            'amount' => '300.00',
            'is_paid' => false,
        ]);

        // Single payout
        $this->actingAs($managerA)
            ->patch(route('manager.commissions.pay', $commA1))
            ->assertRedirect(route('manager.technicians.index'))
            ->assertSessionHas('status', 'Marked ₱ 375.00 paid to Maria Santos-Reyes.');

        $commA1->refresh();
        $this->assertTrue($commA1->is_paid);
        $this->assertNotNull($commA1->paid_at);

        // Bulk payout ignores cross-branch commission ID
        $this->actingAs($managerA)
            ->post(route('manager.commissions.pay_bulk'), [
                'commission_ids' => [$commA2->id, $commB1->id],
            ])
            ->assertRedirect(route('manager.technicians.index'))
            ->assertSessionHas('status', 'Marked 1 commission entries as paid.');

        $commA2->refresh();
        $commB1->refresh();
        $this->assertTrue($commA2->is_paid);
        $this->assertFalse($commB1->is_paid);

        $this->assertSame(
            2,
            AuditLog::query()
                ->where('action', 'commission.marked_paid')
                ->where('branch_id', $branchA->id)
                ->count()
        );

        // Cross-branch technician toggle returns 404 due to BelongsToBranch scope
        $this->actingAs($managerA)
            ->patch(route('manager.technicians.toggle', $techB))
            ->assertNotFound();
    }
}
