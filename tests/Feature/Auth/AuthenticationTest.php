<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_timezone_is_asia_manila(): void
    {
        $this->assertSame('Asia/Manila', config('app.timezone'));
    }

    public function test_hq_admin_logs_in_and_redirects_to_hq_dashboard(): void
    {
        $hq = User::factory()->hq()->create([
            'email' => 'hq@signature.test',
        ]);

        $response = $this->post(route('login.store'), [
            'email' => 'HQ@SIGNATURE.TEST',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('hq.dashboard'));
        $this->assertAuthenticatedAs($hq);
    }

    public function test_branch_manager_logs_in_and_redirects_to_manager_dashboard(): void
    {
        $branch = Branch::factory()->create();
        $manager = User::factory()->manager($branch)->create([
            'email' => 'manager@signature.test',
        ]);

        $response = $this->post(route('login.store'), [
            'email' => 'manager@signature.test',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('manager.dashboard'));
        $this->assertAuthenticatedAs($manager);
    }

    public function test_branch_cashier_logs_in_and_redirects_to_cashier_pos(): void
    {
        $branch = Branch::factory()->create();
        $cashier = User::factory()->cashier($branch)->create([
            'email' => 'cashier@signature.test',
        ]);

        $response = $this->post(route('login.store'), [
            'email' => 'cashier@signature.test',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('cashier.pos'));
        $this->assertAuthenticatedAs($cashier);
    }

    public function test_invalid_credentials_fail_authentication(): void
    {
        User::factory()->hq()->create([
            'email' => 'hq@signature.test',
        ]);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => 'hq@signature.test',
            'password' => 'wrong-password',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        User::factory()->hq()->inactive()->create([
            'email' => 'inactive@signature.test',
        ]);

        $response = $this->from(route('login'))->post(route('login.store'), [
            'email' => 'inactive@signature.test',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_branch_user_with_inactive_branch_cannot_log_in_or_access_portal(): void
    {
        $branch = Branch::factory()->create(['is_active' => false]);
        $manager = User::factory()->manager($branch)->create([
            'email' => 'inactive-branch@signature.test',
        ]);

        $this->from(route('login'))
            ->post(route('login.store'), [
                'email' => 'inactive-branch@signature.test',
                'password' => 'password',
            ])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->actingAs($manager)
            ->get(route('manager.dashboard'))
            ->assertForbidden();
    }

    public function test_login_is_rate_limited_after_five_attempts(): void
    {
        User::factory()->hq()->create([
            'email' => 'throttle@signature.test',
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), [
                'email' => 'throttle@signature.test',
                'password' => 'wrong-password',
            ])->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), [
            'email' => 'throttle@signature.test',
            'password' => 'wrong-password',
        ])->assertTooManyRequests();
    }

    public function test_authenticated_user_visiting_login_redirects_to_role_home(): void
    {
        $branch = Branch::factory()->create();
        $cashier = User::factory()->cashier($branch)->create();

        $this->actingAs($cashier)
            ->get(route('login'))
            ->assertRedirect(route('cashier.pos'));
    }

    public function test_logout_invalidates_session_and_redirects_to_login(): void
    {
        $hq = User::factory()->hq()->create();

        $response = $this->actingAs($hq)->post(route('logout'));

        $response->assertRedirect(route('login'));
        $this->assertGuest();
    }

    #[TestWith(['hq.dashboard'])]
    #[TestWith(['manager.dashboard'])]
    #[TestWith(['cashier.pos'])]
    public function test_unauthenticated_users_are_redirected_to_login_from_portals(string $routeName): void
    {
        $this->get(route($routeName))->assertRedirect(route('login'));
    }

    public function test_portals_reject_users_with_other_roles(): void
    {
        $branch = Branch::factory()->create();
        $hq = User::factory()->hq()->create();
        $manager = User::factory()->manager($branch)->create();
        $cashier = User::factory()->cashier($branch)->create();

        $this->actingAs($cashier)->get(route('manager.dashboard'))->assertForbidden();
        $this->actingAs($cashier)->get(route('hq.dashboard'))->assertForbidden();

        $this->actingAs($manager)->get(route('hq.dashboard'))->assertForbidden();
        $this->actingAs($manager)->get(route('cashier.pos'))->assertForbidden();

        $this->actingAs($hq)->get(route('manager.dashboard'))->assertForbidden();
        $this->actingAs($hq)->get(route('cashier.pos'))->assertForbidden();
    }

    public function test_login_rejects_email_over_100_chars(): void
    {

        $response = $this->post('/login', [
            'email' => str_repeat('a', 95).'@test.com',
            'password' => 'password',
        ]);
        $response->assertSessionHasErrors('email');
    }
}
