<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The staff member forms post one "address" box. The users table has no
 * such column, so what staff typed was dropped and the box on the edit page
 * was always empty.
 */
class MemberFormAddressSavedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
    }

    #[Test]
    public function the_address_typed_when_adding_a_member_is_saved(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)->post(route('members.store'), [
            'first_name' => 'Newly',
            'last_name' => 'Created',
            'email' => 'newly.created@example.com',
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'address' => '12 Mill Lane, Leeds LS1 2AB',
            'transactional_consent' => '1',
        ])->assertSessionHasNoErrors();

        $member = User::query()->where('email', 'newly.created@example.com')->firstOrFail();

        $this->assertSame('12 Mill Lane, Leeds LS1 2AB', $member->address_line_1);
        $this->assertSame('12 Mill Lane, Leeds LS1 2AB', $this->shownAddress($owner, $member));
    }

    #[Test]
    public function the_edit_page_shows_the_address_and_saves_a_change_to_it(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'address_line_1' => '4 Station Road',
            'city' => 'Leeds',
            'postcode' => 'LS1 2AB',
        ]);

        $this->assertSame('4 Station Road', $this->shownAddress($owner, $member));

        $this->save($owner, $member, ['address' => '9 Park Row'])->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('9 Park Row', $member->address_line_1);
        $this->assertSame('Leeds', $member->city);
        $this->assertSame('LS1 2AB', $member->postcode);

        $this->save($owner, $member, ['address' => ''])->assertSessionHasNoErrors();
        $this->assertNull($member->refresh()->address_line_1);
    }

    #[Test]
    public function a_save_that_sends_no_address_leaves_the_stored_one_alone(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'address_line_1' => '4 Station Road',
        ]);

        $this->save($owner, $member, [])->assertSessionHasNoErrors();

        $this->assertSame('4 Station Road', $member->refresh()->address_line_1);
    }

    #[Test]
    public function an_address_too_long_for_the_column_is_refused(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);

        $this->save($owner, $member, ['address' => str_repeat('a', 256)])
            ->assertSessionHasErrors('address');
    }

    private function shownAddress(User $owner, User $member): string
    {
        $response = $this->actingAs($owner)->get(route('members.edit', $member));
        $response->assertOk();

        return $response->viewData('memberEditPayload')['form']['address'];
    }

    private function save(User $owner, User $member, array $extra)
    {
        return $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'date_of_birth' => $member->date_of_birth?->format('Y-m-d'),
            'transactional_consent' => '1',
        ] + $extra);
    }
}
