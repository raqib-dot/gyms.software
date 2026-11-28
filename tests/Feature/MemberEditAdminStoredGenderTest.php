<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The platform admin user editor stores gender as lowercase "male", "female"
 * or "other". The gym's member edit page only knows "Male" and "Female", and
 * used to post the stored value back and have every save refused.
 */
class MemberEditAdminStoredGenderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function staff_can_save_a_member_whose_gender_was_stored_in_lowercase(): void
    {
        [$owner, $member] = $this->ownerAndMember('male');

        $shown = $this->shownGender($owner, $member);
        $this->assertSame('Male', $shown);

        $this->saveWithPhone($owner, $member, $shown, '07700900123')->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('07700900123', $member->phone);
        $this->assertSame('Male', $member->gender);
    }

    #[Test]
    public function saving_another_field_keeps_a_gender_the_form_has_no_option_for(): void
    {
        [$owner, $member] = $this->ownerAndMember('other');

        $shown = $this->shownGender($owner, $member);
        $this->assertSame('', $shown);

        $this->saveWithPhone($owner, $member, $shown, '07700900123')->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('07700900123', $member->phone);
        $this->assertSame('other', $member->gender);
    }

    #[Test]
    public function staff_can_still_clear_or_change_a_recorded_gender(): void
    {
        [$owner, $member] = $this->ownerAndMember('female');

        $this->saveWithPhone($owner, $member, '', '07700900123')->assertSessionHasNoErrors();
        $this->assertNull($member->refresh()->gender);

        $member->forceFill(['gender' => 'other'])->save();
        $this->saveWithPhone($owner, $member, 'Female', '07700900123')->assertSessionHasNoErrors();
        $this->assertSame('Female', $member->refresh()->gender);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function ownerAndMember(string $gender): array
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'gender' => $gender,
        ]);

        return [$owner, $member];
    }

    private function shownGender(User $owner, User $member): string
    {
        $response = $this->actingAs($owner)->get(route('members.edit', $member));
        $response->assertOk();

        return $response->viewData('memberEditPayload')['form']['gender'];
    }

    private function saveWithPhone(User $owner, User $member, string $gender, string $phone)
    {
        return $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'date_of_birth' => $member->date_of_birth?->format('Y-m-d'),
            'gender' => $gender,
            'phone' => $phone,
            'transactional_consent' => '1',
        ]);
    }
}
