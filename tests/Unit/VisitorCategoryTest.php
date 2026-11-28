<?php

namespace Tests\Unit;

use App\Support\Kiosk\VisitorCategory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The four site-visitor tiles, and the reading of visits taken before the
 * kiosk recorded which one was tapped.
 */
class VisitorCategoryTest extends TestCase
{
    #[Test]
    public function every_tile_has_a_label(): void
    {
        $this->assertSame(['emergency', 'delivery', 'contractor', 'authorised'], VisitorCategory::keys());

        $this->assertSame('Emergency services', VisitorCategory::label('emergency'));
        $this->assertSame('Delivery personnel', VisitorCategory::label('delivery'));
        $this->assertSame('Contractor', VisitorCategory::label('contractor'));
        $this->assertSame('Authorised visit', VisitorCategory::label('authorised'));
    }

    #[Test]
    public function anything_that_is_not_one_of_the_four_is_not_a_category(): void
    {
        foreach (['vip', '', '  ', 'Emergency services', null, 7, []] as $value) {
            $this->assertNull(VisitorCategory::normalise($value));
            $this->assertNull(VisitorCategory::label($value));
        }

        // Stored keys are lowercase, but a caller shouting one still resolves.
        $this->assertSame('delivery', VisitorCategory::normalise(' DELIVERY '));
    }

    /**
     * The backfill's whole job: place visits recorded before the column
     * existed, using the reason each tile wrote at the time.
     */
    #[Test]
    public function a_visit_is_placed_from_the_reason_its_tile_wrote(): void
    {
        $this->assertSame('delivery', VisitorCategory::fromReason('Delivery'));
        $this->assertSame('contractor', VisitorCategory::fromReason('Contractor / tradesperson'));
        $this->assertSame('authorised', VisitorCategory::fromReason('Authorised visit'));

        // The emergency tile appends the service it belongs to.
        $this->assertSame('emergency', VisitorCategory::fromReason('Emergency services'));
        $this->assertSame('emergency', VisitorCategory::fromReason('Emergency services: Police'));
        $this->assertSame('emergency', VisitorCategory::fromReason('Emergency services: Fire & Rescue'));
    }

    #[Test]
    public function a_member_guests_reason_is_left_uncategorised(): void
    {
        // The other kiosk form's reasons, which are nobody's site-visitor tile.
        foreach (['Visiting with a member', 'Day pass', 'Class visit', 'Free trial', 'Other', ''] as $reason) {
            $this->assertNull(VisitorCategory::fromReason($reason), $reason);
        }

        $this->assertNull(VisitorCategory::fromReason(null));
        // A guess is worse than no badge: near-misses are left alone.
        $this->assertNull(VisitorCategory::fromReason('Delivery of a birthday cake'));
    }
}
