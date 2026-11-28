<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TenantWebsiteMembershipCardLayeringTest extends TestCase
{
    #[Test]
    public function membership_cards_keep_overlay_content_above_neighboring_cards(): void
    {
        $html = view('components.tenant.website.membership-card', [
            'plan' => [
                'billing' => 'Monthly',
                'name' => 'Unlimited Membership',
                'price' => 'GBP 59',
                'description' => 'Unlimited gym access and coaching support.',
                'checkout_path' => '/memberships/unlimited',
            ],
            'featured' => false,
            'badge' => null,
        ])->render();

        $this->assertStringContainsString('overflow-visible', $html);
        $this->assertStringContainsString('z-0', $html);
        $this->assertStringContainsString('hover:z-20', $html);
        $this->assertStringContainsString('focus-within:z-20', $html);
    }
}
