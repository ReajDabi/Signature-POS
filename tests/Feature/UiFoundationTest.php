<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class UiFoundationTest extends TestCase
{
    public function test_home_and_login_render_successfully(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Signature')
            ->assertSee('Welcome Back')
            ->assertSee('Sign In to Signature POS')
            ->assertDontSee('Demo Portals');

        $this->get('/login')
            ->assertOk()
            ->assertSee('Welcome Back');
    }

    public function test_ui_foundation_preview_routes_are_removed(): void
    {
        $this->get('/ui-foundation/hq')->assertNotFound();
        $this->get('/ui-foundation/manager')->assertNotFound();
        $this->get('/ui-foundation/cashier')->assertNotFound();
    }
}
