<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Exceptions\ImmutableRecordException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use App\Services\AuditFormatter;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_formatter_produces_human_readable_labels_and_field_level_diffs(): void
    {
        $branch = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $hq = User::factory()->hq()->create(['name' => 'HQ Admin']);
        $target = User::factory()->cashier($branch)->create(['name' => 'Ana Reyes']);

        $this->actingAs($hq);

        $log = app(AuditLogger::class)->record(
            'user.updated',
            $target,
            [
                'username' => 'ana.reyes',
                'name' => 'Ana Reyes',
                'branch_id' => $branch->id,
                'is_active' => true,
            ],
            [
                'username' => 'ana.reyes',
                'name' => 'Ana M. Reyes',
                'branch_id' => $branch->id,
                'is_active' => false,
            ],
        );

        $formatted = app(AuditFormatter::class)->format($log->fresh(['user', 'branch']));

        $this->assertSame('User Account Updated', $formatted['action_label']);
        $this->assertSame('User #'.$target->id, $formatted['subject']);

        // Unchanged fields (username, branch_id) are omitted; changed fields have human labels and values
        $this->assertCount(2, $formatted['diffs']);
        $this->assertSame([
            'field' => 'Name',
            'before' => 'Ana Reyes',
            'after' => 'Ana M. Reyes',
        ], $formatted['diffs'][0]);
        $this->assertSame([
            'field' => 'Account Status',
            'before' => 'Active',
            'after' => 'Inactive',
        ], $formatted['diffs'][1]);
    }

    public function test_hq_audit_view_displays_human_labels_and_does_not_leak_raw_slugs(): void
    {
        $branch = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $hq = User::factory()->hq()->create(['name' => 'HQ Admin']);

        AuditLog::create([
            'branch_id' => $branch->id,
            'user_id' => $hq->id,
            'action' => 'transaction.voided',
            'subject_type' => 'Transaction',
            'subject_id' => 42,
            'old_value' => ['status' => 'completed', 'total' => '1500.00'],
            'new_value' => ['status' => 'voided', 'reason' => 'Duplicate entry'],
            'ip_address' => '127.0.0.1',
        ]);

        AuditLog::create([
            'branch_id' => null,
            'user_id' => $hq->id,
            'action' => 'user.deactivated',
            'subject_type' => 'User',
            'subject_id' => 9,
            'old_value' => ['is_active' => true],
            'new_value' => ['is_active' => false],
            'ip_address' => '127.0.0.1',
        ]);

        $this->actingAs($hq)
            ->get(route('hq.audit.index'))
            ->assertOk()
            ->assertSee('Transaction Voided')
            ->assertSee('User Account Deactivated')
            ->assertSee('₱ 1,500.00')
            ->assertSee('Duplicate entry')
            ->assertDontSee('>transaction.voided<', false)
            ->assertDontSee('>user.deactivated<', false);
    }

    public function test_branch_manager_only_sees_own_branch_audit_logs_and_hq_actor_name_resolves(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $branchB = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);

        $hq = User::factory()->hq()->create(['name' => 'HQ Super Admin']);
        $managerA = User::factory()->manager($branchA)->create(['name' => 'Manager A']);
        $managerB = User::factory()->manager($branchB)->create(['name' => 'Manager B']);

        // Event inside Branch A triggered by HQ Admin
        AuditLog::create([
            'branch_id' => $branchA->id,
            'user_id' => $hq->id,
            'action' => 'inventory.restocked',
            'subject_type' => 'BranchInventory',
            'subject_id' => 5,
            'old_value' => ['qty_on_hand' => '2.00'],
            'new_value' => ['qty_on_hand' => '20.00'],
            'ip_address' => '10.0.0.1',
        ]);

        // Event inside Branch B
        AuditLog::create([
            'branch_id' => $branchB->id,
            'user_id' => $managerB->id,
            'action' => 'commission.marked_paid',
            'subject_type' => 'Commission',
            'subject_id' => 88,
            'old_value' => ['is_paid' => false, 'amount' => '950.00'],
            'new_value' => ['is_paid' => true, 'amount' => '950.00'],
            'ip_address' => '10.0.0.2',
        ]);

        // Global HQ event (branch_id = null)
        AuditLog::create([
            'branch_id' => null,
            'user_id' => $hq->id,
            'action' => 'service.bom_synced',
            'subject_type' => 'Service',
            'subject_id' => 3,
            'old_value' => null,
            'new_value' => ['qty_consumed' => '1.00'],
            'ip_address' => '10.0.0.1',
        ]);

        $this->actingAs($managerA)
            ->get(route('manager.audit.index'))
            ->assertOk()
            ->assertSee('Inventory Restocked')
            ->assertSee('HQ Super Admin')
            ->assertDontSee('Commission Marked Paid')
            ->assertDontSee('Manager B')
            ->assertDontSee('Service Recipe Updated')
            ->assertDontSee('>inventory.restocked<', false);

    }

    public function test_audit_log_records_are_strictly_immutable(): void
    {
        $log = AuditLog::create([
            'branch_id' => null,
            'user_id' => null,
            'action' => 'branch.created',
            'subject_type' => 'Branch',
            'subject_id' => 1,
            'old_value' => null,
            'new_value' => ['name' => 'Tagum City Center'],
            'ip_address' => '127.0.0.1',
        ]);

        $this->expectException(ImmutableRecordException::class);
        $log->update(['action' => 'branch.updated']);
    }

    public function test_login_email_max_char_100(): void
    {
        $response = $this->post('/login', [
            'email' => str_repeat('a', 60).'@'.str_repeat('b', 40).'.com',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors(['email' => 'the email must not be greater than 100 characters.']);

    }
}
