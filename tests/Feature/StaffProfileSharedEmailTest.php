<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Emails are not unique across the platform: a removed staff account keeps
 * its row, and a coach can also be a member at another gym. The staff
 * profile save used to check the email against every row, so these people
 * could never save their name or phone.
 */
class StaffProfileSharedEmailTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_re_invited_coach_can_save_their_profile_while_their_removed_account_remains(): void
    {
        $gym = Gym::factory()->create();
        $removed = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'email' => 'sam.coach@example.com',
        ]);
        $removed->delete();

        $coach = $this->staff($gym, 'sam.coach@example.com');

        $this->actingAs($coach)
            ->from(route('profile.index'))
            ->put(route('profile.update'), $this->form($coach, ['first_name' => 'Samuel']))
            ->assertRedirect(route('profile.index'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('Samuel', $coach->fresh()->first_name);
    }

    #[Test]
    public function a_coach_who_is_also_a_member_at_another_gym_can_save_their_profile(): void
    {
        $otherGym = Gym::factory()->create();
        User::factory()->member()->create([
            'gym_id' => $otherGym->id,
            'email' => 'sam.coach@example.com',
        ]);

        $gym = Gym::factory()->create();
        $coach = $this->staff($gym, 'sam.coach@example.com');

        $this->actingAs($coach)
            ->from(route('profile.index'))
            ->put(route('profile.update'), $this->form($coach, ['phone' => '07700 900123']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('07700 900123', $coach->fresh()->phone);
    }

    #[Test]
    public function an_email_sent_as_a_list_is_refused_as_not_an_email(): void
    {
        $gym = Gym::factory()->create();
        $coach = $this->staff($gym, 'sam.coach@example.com');

        $this->actingAs($coach)
            ->from(route('profile.index'))
            ->put(route('profile.update'), $this->form($coach, ['email' => ['a@b.c']]))
            ->assertRedirect(route('profile.index'))
            ->assertSessionHasErrors('email');

        $this->assertSame('sam.coach@example.com', $coach->fresh()->email);
    }

    #[Test]
    public function an_email_another_live_account_in_the_same_gym_uses_is_still_refused(): void
    {
        $gym = Gym::factory()->create();
        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'taken@example.com',
        ]);
        $coach = $this->staff($gym, 'sam.coach@example.com');

        $this->actingAs($coach)
            ->from(route('profile.index'))
            ->put(route('profile.update'), $this->form($coach, ['email' => 'taken@example.com']))
            ->assertRedirect(route('profile.index'))
            ->assertSessionHasErrors('email');

        $this->assertSame('sam.coach@example.com', $coach->fresh()->email);
    }

    private function staff(Gym $gym, string $email): User
    {
        return User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'email' => $email,
            'approved_at' => now(),
            'is_active' => true,
            'must_change_password' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(User $user, array $overrides = []): array
    {
        return array_merge([
            'first_name' => $user->first_name ?: 'Sam',
            'last_name' => $user->last_name ?: 'Coach',
            'email' => $user->email,
            'transactional_consent' => '1',
        ], $overrides);
    }
}
