<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every PIN typed at a kiosk goes through User::findByPin(). It used to load
 * every active user of the gym in full, people with no PIN included, and a
 * wrong PIN always paid for the whole list. It now reads three columns of the
 * people who hold a PIN and loads only the one who matched.
 */
class FindByPinReadsOnlyPinHoldersTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_wrong_pin_reads_only_the_pin_columns_of_people_who_hold_one(): void
    {
        $gym = Gym::factory()->create();
        $this->memberWithPin($gym, '24680');
        $this->memberWithPin($gym, '13579');
        $this->staffWithoutPin($gym, 3);

        $loaded = 0;
        User::retrieved(function () use (&$loaded) {
            $loaded++;
        });

        $queries = $this->userQueriesDuring(function () use ($gym) {
            $this->assertNull(User::findByPin((int) $gym->id, '99999'));
        });

        $this->assertSame(2, $loaded, 'People with no PIN were loaded too.');
        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('select *', $queries[0]);
        $this->assertStringContainsString('`pin_code` is not null', $queries[0]);
    }

    #[Test]
    public function the_member_who_matched_comes_back_in_full(): void
    {
        $gym = Gym::factory()->create();
        $this->memberWithPin($gym, '13579');
        $member = $this->memberWithPin($gym, '24680');
        $this->staffWithoutPin($gym, 2);

        $queries = $this->userQueriesDuring(function () use ($gym, $member, &$found) {
            $found = User::findByPin((int) $gym->id, '24680');
        });

        $this->assertSame((int) $member->id, (int) $found?->id);
        $this->assertSame($member->email, $found->email);
        $this->assertSame($member->member_number, $found->member_number);
        $this->assertSame('member', $found->role);
        $this->assertCount(2, $queries, 'One narrow search, then one full load of the match.');
    }

    #[Test]
    public function an_inactive_member_or_one_at_another_gym_is_still_not_found(): void
    {
        $gym = Gym::factory()->create();
        $other = Gym::factory()->create();

        $this->memberWithPin($other, '24680');
        $this->memberWithPin($gym, '13579', ['is_active' => false]);

        $this->assertNull(User::findByPin((int) $gym->id, '24680'));
        $this->assertNull(User::findByPin((int) $gym->id, '13579'));
    }

    #[Test]
    public function a_pin_still_stored_as_plain_digits_is_found_and_re_stored_encrypted(): void
    {
        $gym = Gym::factory()->create();
        $member = $this->memberWithPin($gym, '11223');
        DB::table('users')->where('id', $member->id)->update(['pin_code' => '24680']);

        $found = User::findByPin((int) $gym->id, '24680');

        $this->assertSame((int) $member->id, (int) $found?->id);

        $stored = (string) DB::table('users')->where('id', $member->id)->value('pin_code');
        $this->assertNotSame('24680', $stored);
        $this->assertSame('24680', User::decodePinFromStorage($stored));
        $this->assertSame($stored, $found->pin_code);
        $this->assertSame($member->email, DB::table('users')->where('id', $member->id)->value('email'));
    }

    private function memberWithPin(Gym $gym, string $pin, array $attributes = []): User
    {
        return User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage($pin),
        ], $attributes));
    }

    private function staffWithoutPin(Gym $gym, int $count): void
    {
        User::factory()->frontDesk()->count($count)->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => null,
        ]);
    }

    /**
     * @return list<string>
     */
    private function userQueriesDuring(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => str_contains($sql, 'from `users`'))
            ->values()
            ->all();
    }
}
