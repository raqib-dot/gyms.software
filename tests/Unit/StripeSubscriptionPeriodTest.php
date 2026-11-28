<?php

namespace Tests\Unit;

use App\Support\Payments\StripeSubscriptionPeriod;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class StripeSubscriptionPeriodTest extends TestCase
{
    public function test_it_reads_the_period_from_the_subscription_items(): void
    {
        $subscription = StripeSubscription::constructFrom([
            'id' => 'sub_items_only',
            'items' => [
                'object' => 'list',
                'data' => [
                    ['id' => 'si_base', 'current_period_start' => 1754000000, 'current_period_end' => 1756678400],
                ],
            ],
        ]);

        $this->assertSame(1756678400, StripeSubscriptionPeriod::currentPeriodEnd($subscription));
        $this->assertSame(1754000000, StripeSubscriptionPeriod::currentPeriodStart($subscription));
    }

    public function test_it_still_reads_a_top_level_period_when_one_is_present(): void
    {
        $subscription = (object) [
            'id' => 'sub_legacy',
            'current_period_end' => 1756678400,
        ];

        $this->assertSame(1756678400, StripeSubscriptionPeriod::currentPeriodEnd($subscription));
    }

    public function test_it_takes_the_latest_period_end_across_items(): void
    {
        $subscription = StripeSubscription::constructFrom([
            'id' => 'sub_with_addons',
            'items' => [
                'object' => 'list',
                'data' => [
                    ['id' => 'si_addon', 'current_period_end' => 1756678400],
                    ['id' => 'si_base', 'current_period_end' => 1759356800],
                ],
            ],
        ]);

        $this->assertSame(1759356800, StripeSubscriptionPeriod::currentPeriodEnd($subscription));
    }

    public function test_it_returns_null_when_no_period_is_available(): void
    {
        $this->assertNull(StripeSubscriptionPeriod::currentPeriodEnd(null));
        $this->assertNull(StripeSubscriptionPeriod::currentPeriodEnd('sub_unexpanded'));
        $this->assertNull(StripeSubscriptionPeriod::currentPeriodEnd((object) ['id' => 'sub_bare']));
        $this->assertNull(StripeSubscriptionPeriod::currentPeriodEndsAt(null));
    }

    public function test_it_anchors_the_carbon_instance_to_the_active_timezone(): void
    {
        $subscription = StripeSubscription::constructFrom([
            'id' => 'sub_tz',
            'items' => [
                'object' => 'list',
                'data' => [['id' => 'si_base', 'current_period_end' => 1756678400]],
            ],
        ]);

        $endsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);

        $this->assertNotNull($endsAt);
        $this->assertSame(1756678400, $endsAt->getTimestamp());
        $this->assertSame(date_default_timezone_get(), $endsAt->timezone->getName());
    }
}
