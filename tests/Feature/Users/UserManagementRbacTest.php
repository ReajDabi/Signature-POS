<?php

declare(strict_types=1);

namespace Tests\Feature\Users;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_hq_admin_sees_all_users_and_can_create_and_reassign_branch_managers(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC', 'name' => 'Tagum City Center']);
        $branchB = Branch::factory()->create(['code' => 'APK', 'name' => 'Apokon']);

        $hq = User::factory()->hq()->create(['username' => 'hq.admin']);
        $otherManager = User::factory()->manager($branchB)->create(['username' => 'mgr.apk', 'email' => 'mgr.apk@signature.test']);

        $this->actingAs($hq)
            ->get(route('hq.users.index'))
            ->assertOk()
            ->assertSee('hq.admin')
            ->assertSee($otherManager->email);

        $this->actingAs($hq)
            ->post(route('hq.users.store'), [
                'username' => 'mgr.tcc',
                'name' => 'TCC Manager',
                'email' => 'mgr.tcc@signature.test',
                'role' => UserRole::BranchManager->value,
                'branch_id' => $branchA->id,
                'is_active' => '1',
                'password' => 'secret1234',
            ])
            ->assertRedirect(route('hq.users.index'));

        $created = User::where('username', 'mgr.tcc')->firstOrFail();
        $this->assertSame($branchA->id, $created->branch_id);
        $this->assertTrue($created->hasRole(UserRole::BranchManager->value));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.created',
            'subject_type' => 'User',
            'subject_id' => $created->id,
        ]);

        // Reassign manager to Branch B without changing password
        $originalHash = $created->password;

        $this->actingAs($hq)
            ->put(route('hq.users.update', $created), [
                'username' => 'mgr.tcc',
                'name' => 'TCC Manager Reassigned',
                'email' => 'mgr.tcc@signature.test',
                'role' => UserRole::BranchManager->value,
                'branch_id' => $branchB->id,
                'is_active' => '1',
                'password' => '',
            ])
            ->assertRedirect(route('hq.users.index'));

        $created->refresh();
        $this->assertSame($branchB->id, $created->branch_id);
        $this->assertSame('TCC Manager Reassigned', $created->name);
        $this->assertSame($originalHash, $created->password);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.updated',
            'subject_type' => 'User',
            'subject_id' => $created->id,
        ]);
    }

    public function test_branch_manager_only_sees_own_branch_and_can_only_manage_own_cashiers(): void
    {
        $branchA = Branch::factory()->create(['code' => 'TCC']);
        $branchB = Branch::factory()->create(['code' => 'APK']);

        $managerA = User::factory()->manager($branchA)->create(['email' => 'mgr.a@signature.test']);
        $cashierA = User::factory()->cashier($branchA)->create(['email' => 'cashier.a@signature.test']);
        $otherManager = User::factory()->manager($branchA)->create(['email' => 'mgr.a2@signature.test']);
        $cashierB = User::factory()->cashier($branchB)->create(['email' => 'cashier.b@signature.test']);

        // Index only exposes own branch staff
        $this->actingAs($managerA)
            ->get(route('manager.staff.index'))
            ->assertOk()
            ->assertSee($cashierA->email)
            ->assertDontSee($cashierB->email);

        // Creating staff ignores spoofed role or branch_id and creates a cashier in manager's own branch
        $this->actingAs($managerA)
            ->post(route('manager.staff.store'), [
                'username' => 'new.cashier',
                'name' => 'New Cashier',
                'email' => 'new.cashier@signature.test',
                'role' => UserRole::BranchManager->value,
                'branch_id' => $branchB->id,
                'is_active' => '1',
                'password' => 'secret1234',
            ])
            ->assertRedirect(route('manager.staff.index'));

        $newCashier = User::withoutGlobalScopes()->where('username', 'new.cashier')->firstOrFail();
        $this->assertSame($branchA->id, $newCashier->branch_id);
        $this->assertTrue($newCashier->hasRole(UserRole::BranchCashier->value));
        $this->assertFalse($newCashier->hasRole(UserRole::BranchManager->value));

        // Manager cannot edit another manager in their branch
        $this->actingAs($managerA)
            ->put(route('manager.staff.update', $otherManager), [
                'username' => $otherManager->username,
                'name' => 'Hacked Manager',
                'email' => $otherManager->email,
                'is_active' => '1',
            ])
            ->assertForbidden();

        // Manager cannot edit or see a cashier from another branch (BranchScope returns 404 on route binding)
        $this->actingAs($managerA)
            ->put(route('manager.staff.update', $cashierB), [
                'username' => $cashierB->username,
                'name' => 'Cross Branch Edit',
                'email' => $cashierB->email,
                'is_active' => '1',
            ])
            ->assertNotFound();
    }

    public function test_changing_password_or_deactivating_invalidates_other_sessions_and_writes_audit_logs(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create();
        $cashier = User::factory()->cashier($branch)->create(['remember_token' => 'initial-token']);

        DB::table('sessions')->insert([
            'id' => 'cashier-active-session',
            'user_id' => $cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        // Change password
        $this->actingAs($manager)
            ->put(route('manager.staff.update', $cashier), [
                'username' => $cashier->username,
                'name' => $cashier->name,
                'email' => $cashier->email,
                'is_active' => '1',
                'password' => 'newpass1234',
            ])
            ->assertRedirect(route('manager.staff.index'));

        $cashier->refresh();
        $this->assertTrue(Hash::check('newpass1234', $cashier->password));
        $this->assertNotSame('initial-token', $cashier->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'cashier-active-session']);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()
            ->where('action', 'user.password_changed')
            ->where('subject_id', $cashier->id)
            ->count());

        // Re-insert session and deactivate account
        DB::table('sessions')->insert([
            'id' => 'cashier-second-session',
            'user_id' => $cashier->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode('test'),
            'last_activity' => time(),
        ]);

        $this->actingAs($manager)
            ->put(route('manager.staff.update', $cashier), [
                'username' => $cashier->username,
                'name' => $cashier->name,
                'email' => $cashier->email,
                'is_active' => '0',
                'password' => '',
            ])
            ->assertRedirect(route('manager.staff.index'));

        $cashier->refresh();
        $this->assertFalse($cashier->is_active);
        $this->assertDatabaseMissing('sessions', ['id' => 'cashier-second-session']);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()
            ->where('action', 'user.deactivated')
            ->where('subject_id', $cashier->id)
            ->count());
    }

    public function test_username_and_email_must_be_unique(): void
    {
        $branch = Branch::factory()->create();
        $hq = User::factory()->hq()->create();
        $existing = User::factory()->cashier($branch)->create([
            'username' => 'taken.user',
            'email' => 'taken@signature.test',
        ]);

        $this->actingAs($hq)
            ->post(route('hq.users.store'), [
                'username' => $existing->username,
                'name' => 'Duplicate Username',
                'email' => 'unique@signature.test',
                'role' => UserRole::BranchCashier->value,
                'branch_id' => $branch->id,
                'is_active' => '1',
                'password' => 'secret1234',
            ])
            ->assertSessionHasErrors('username');

        $this->actingAs($hq)
            ->post(route('hq.users.store'), [
                'username' => 'unique.user',
                'name' => 'Duplicate Email',
                'email' => $existing->email,
                'role' => UserRole::BranchCashier->value,
                'branch_id' => $branch->id,
                'is_active' => '1',
                'password' => 'secret1234',
            ])
            ->assertSessionHasErrors('email');
    }
}
