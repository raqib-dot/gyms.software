<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RegistrationPageViewTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function registration_page_renders_the_professional_registration_shell(): void
    {
        config()->set('cluster.node_role', 'admin');

        $response = $this->get(route('register'));

        $response->assertOk();
        $response->assertSee('data-register-shell', false);
        $response->assertSee('data-registration-stepper', false);
        $response->assertSeeText('Start your 14-day trial');
        $response->assertSee('Send verification code');
        $response->assertSee('Continue to package selection');
    }
}
