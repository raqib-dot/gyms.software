<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * users.member_number is unique across the whole node, not per gym, so the
 * auto-generated sequence must step over numbers any gym on the node holds.
 */
class MemberNumberGeneratorCrossGymTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_second_gym_with_the_same_prefix_skips_numbers_another_gym_holds(): void
    {
        $gymA = $this->autoNumberedGym('');
        $gymB = $this->autoNumberedGym('');

        $a1 = User::factory()->create(['gym_id' => $gymA->id, 'role' => 'member']);
        $a2 = User::factory()->create(['gym_id' => $gymA->id, 'role' => 'member']);
        $this->assertSame(['1', '2'], [$a1->member_number, $a2->member_number]);

        // Before the fix this INSERT hit users_member_number_unique and threw.
        $b1 = User::factory()->create(['gym_id' => $gymB->id, 'role' => 'member']);

        $this->assertSame('3', $b1->member_number);
        $this->assertSame(4, (int) data_get($gymB->fresh()->settings, 'general.member_ids.next_number'));
    }

    #[Test]
    public function a_number_held_by_a_deleted_member_is_not_handed_out_again(): void
    {
        $gym = $this->autoNumberedGym('M');

        $first = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $this->assertSame('M1', $first->member_number);
        $first->delete();

        // The owner resets the counter after deleting test members. The deleted
        // row still holds M1 in the unique index.
        $this->setCounter($gym, 1);

        $next = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $this->assertSame('M2', $next->member_number);
    }

    #[Test]
    public function a_number_that_differs_only_in_case_counts_as_taken(): void
    {
        $gymA = $this->autoNumberedGym('M');
        $gymB = $this->autoNumberedGym('m');

        $a1 = User::factory()->create(['gym_id' => $gymA->id, 'role' => 'member']);
        $this->assertSame('M1', $a1->member_number);

        // The unique index ignores case, so 'm1' clashes with gym A's 'M1'.
        // Handing it out would fail the INSERT.
        $b1 = User::factory()->create(['gym_id' => $gymB->id, 'role' => 'member']);

        $this->assertSame('m2', $b1->member_number);
    }

    #[Test]
    public function a_long_run_of_taken_numbers_still_moves_the_counter_on(): void
    {
        $gymA = Gym::factory()->create();
        $gymB = $this->autoNumberedGym('');

        // Gym A uses plain numbers 1..600 (imported, say), more than the old
        // one-by-one probe limit.
        $now = now();
        foreach (array_chunk(range(1, 600), 200) as $chunk) {
            User::query()->insert(array_map(fn (int $n) => [
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'gym_id' => $gymA->id,
                'role' => 'member',
                'first_name' => 'Imported',
                'last_name' => (string) $n,
                'name' => 'Imported '.$n,
                'email' => "imported{$n}@example.test",
                'password' => 'x',
                'member_number' => (string) $n,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        $b1 = User::factory()->create(['gym_id' => $gymB->id, 'role' => 'member']);

        $this->assertSame('601', $b1->member_number);
    }

    private function autoNumberedGym(string $prefix): Gym
    {
        $gym = Gym::factory()->create();
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'general.member_ids', [
            'auto_generate' => true,
            'prefix' => $prefix,
            'next_number' => 1,
        ]);
        $gym->settings = $settings;
        $gym->save();

        return $gym->fresh();
    }

    private function setCounter(Gym $gym, int $next): void
    {
        $gym = $gym->fresh();
        $settings = $gym->settings;
        data_set($settings, 'general.member_ids.next_number', $next);
        $gym->settings = $settings;
        $gym->save();
    }
}
