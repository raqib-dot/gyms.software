<?php

namespace Tests\Unit;

use App\Models\MembershipPlan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who a plan is for, and who it will let through.
 *
 * Gender reaches these helpers in three spellings: "Male"/"Female" from the
 * gym and member portal forms, lowercase from the platform admin, and null
 * from everyone who signed up at a kiosk, on the website or through an
 * import. Nothing is hidden or refused on the strength of a gender the gym
 * never recorded.
 */
class MembershipPlanAudienceTest extends TestCase
{
    #[Test]
    public function an_unrecognised_audience_reads_back_as_open_to_anyone(): void
    {
        $this->assertSame(MembershipPlan::AUDIENCE_ANYONE, MembershipPlan::normalizeAudience(null));
        $this->assertSame(MembershipPlan::AUDIENCE_ANYONE, MembershipPlan::normalizeAudience(''));
        $this->assertSame(MembershipPlan::AUDIENCE_ANYONE, MembershipPlan::normalizeAudience('everyone'));

        $this->assertSame(MembershipPlan::AUDIENCE_WOMEN, MembershipPlan::normalizeAudience('WOMEN'));
        $this->assertSame(MembershipPlan::AUDIENCE_WOMEN, MembershipPlan::normalizeAudience(' ladies '));
        $this->assertSame(MembershipPlan::AUDIENCE_MEN, MembershipPlan::normalizeAudience('Gents'));
    }

    #[Test]
    public function a_gender_is_read_in_every_spelling_the_app_writes(): void
    {
        foreach (['Female', 'female', 'FEMALE', ' woman '] as $spelling) {
            $this->assertSame(MembershipPlan::AUDIENCE_WOMEN, MembershipPlan::audienceForGender($spelling), $spelling);
        }

        foreach (['Male', 'male', 'MALE', ' man '] as $spelling) {
            $this->assertSame(MembershipPlan::AUDIENCE_MEN, MembershipPlan::audienceForGender($spelling), $spelling);
        }
    }

    #[Test]
    public function a_gender_the_gym_never_recorded_places_nobody(): void
    {
        $this->assertNull(MembershipPlan::audienceForGender(null));
        $this->assertNull(MembershipPlan::audienceForGender(''));
        // The platform admin lets support staff pick "other"; it is not one of
        // the two audiences a gym sells to, so it places nobody either.
        $this->assertNull(MembershipPlan::audienceForGender('other'));
    }

    #[Test]
    public function a_plan_open_to_anyone_takes_everybody(): void
    {
        $plan = MembershipPlan::factory()->make(['audience' => MembershipPlan::AUDIENCE_ANYONE]);

        $this->assertFalse($plan->isGendered());
        $this->assertSame('Anyone', $plan->audienceLabel());

        foreach (['Female', 'Male', 'other', null] as $gender) {
            $this->assertTrue($plan->matchesGender($gender), var_export($gender, true));
        }
    }

    #[Test]
    public function a_womens_plan_takes_women_and_turns_away_men(): void
    {
        $plan = MembershipPlan::factory()->women()->make();

        $this->assertTrue($plan->isGendered());
        $this->assertSame('Women only', $plan->audienceLabel());

        $this->assertTrue($plan->matchesGender('Female'));
        $this->assertTrue($plan->matchesGender('female'));
        $this->assertFalse($plan->matchesGender('Male'));
        $this->assertFalse($plan->matchesGender('male'));
    }

    #[Test]
    public function a_mens_plan_takes_men_and_turns_away_women(): void
    {
        $plan = MembershipPlan::factory()->men()->make();

        $this->assertSame('Men only', $plan->audienceLabel());

        $this->assertTrue($plan->matchesGender('Male'));
        $this->assertFalse($plan->matchesGender('Female'));
    }

    #[Test]
    public function a_gendered_plan_still_takes_a_member_with_no_gender_recorded(): void
    {
        // Most members who signed up before the gym split its prices have no
        // gender on their profile. Refusing them would leave them unable to
        // buy anything at all.
        foreach ([MembershipPlan::factory()->women()->make(), MembershipPlan::factory()->men()->make()] as $plan) {
            $this->assertTrue($plan->matchesGender(null));
            $this->assertTrue($plan->matchesGender(''));
            $this->assertTrue($plan->matchesGender('other'));
        }
    }
}
