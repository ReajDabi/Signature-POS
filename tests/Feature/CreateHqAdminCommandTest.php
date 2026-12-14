<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateHqAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_hq_admin_command_provisions_unscoped_hq_super_admin(): void
    {
        $this->artisan('app:create-hq-admin', [
            '--username' => 'hq.owner',
            '--name' => 'Salon Owner',
            '--email' => 'owner@signature-salon.ph',
            '--password' => 'StrongPass123!',
        ])->assertSuccessful();

        $user = User::query()->where('username', 'hq.owner')->firstOrFail();
        $this->assertNull($user->branch_id);
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole(UserRole::HqAdmin->value));

        $this->artisan('app:create-hq-admin', [
            '--username' => 'hq.owner',
            '--name' => 'Duplicate',
            '--email' => 'other@signature-salon.ph',
            '--password' => 'StrongPass123!',
        ])->assertFailed();
    }
}
