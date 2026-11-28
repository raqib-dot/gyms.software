<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A before/after date rule used to answer 500 when JSON carried a number too
 * big to be a timestamp, or an array in the field the rule compares against.
 * Carbon throws a TypeError for those, which the validator does not catch.
 */
class DateRuleUnreadableValueTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}>
     */
    public static function unreadableValues(): array
    {
        $dob = ['date_of_birth' => ['nullable', 'date', 'before:today']];
        $pair = [
            'start_time' => ['required', 'date', 'after:now'],
            'recurring_until' => ['nullable', 'date', 'after:start_time'],
        ];
        $later = now()->addYear()->toDateString();

        return [
            'largest integer' => [['date_of_birth' => PHP_INT_MAX], $dob, 'date_of_birth'],
            'smallest integer' => [['date_of_birth' => PHP_INT_MIN], $dob, 'date_of_birth'],
            'float out of range' => [['date_of_birth' => 1e25], $dob, 'date_of_birth'],
            'array in the compared field' => [['start_time' => ['x'], 'recurring_until' => $later], $pair, 'start_time'],
            'big number in the compared field' => [['start_time' => PHP_INT_MAX, 'recurring_until' => $later], $pair, 'recurring_until'],
            'big number with a date format' => [
                ['start_date' => PHP_INT_MAX],
                ['start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']],
                'start_date',
            ],
        ];
    }

    #[Test]
    #[DataProvider('unreadableValues')]
    public function a_date_rule_refuses_a_value_it_cannot_read(array $data, array $rules, string $field): void
    {
        $validator = Validator::make($data, $rules);

        $this->assertTrue($validator->fails());
        $this->assertTrue($validator->errors()->has($field));
    }

    #[Test]
    public function readable_dates_are_compared_as_before(): void
    {
        $rules = [
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'start_time' => ['required', 'date', 'after:now'],
            'recurring_until' => ['nullable', 'date', 'after:start_time'],
        ];
        $start = now()->addWeek()->toDateTimeString();

        $this->assertTrue(Validator::make([
            'date_of_birth' => '1990-05-01',
            'start_time' => $start,
            'recurring_until' => now()->addMonth()->toDateString(),
        ], $rules)->passes());

        $errors = Validator::make([
            'date_of_birth' => now()->addDay()->toDateString(),
            'start_time' => $start,
            'recurring_until' => now()->addDay()->toDateString(),
        ], $rules)->errors();

        $this->assertSame(['date_of_birth', 'recurring_until'], $errors->keys());
    }

    #[Test]
    public function saving_a_member_with_a_number_too_big_for_a_date_is_refused_not_a_server_error(): void
    {
        [$owner, $member] = $this->ownerAndMember();

        $this->actingAs($owner)->putJson(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'date_of_birth' => PHP_INT_MAX,
        ])->assertStatus(422)->assertJsonValidationErrors('date_of_birth');
    }

    #[Test]
    public function adding_a_member_with_a_list_as_the_start_date_is_refused_not_a_server_error(): void
    {
        Mail::fake();
        [$owner] = $this->ownerAndMember();

        $this->actingAs($owner)->postJson(route('members.store'), [
            'first_name' => 'Newly',
            'last_name' => 'Created',
            'email' => 'newly.created@example.com',
            'date_of_birth' => '1990-05-01',
            'membership_start_date' => ['2026-01-01'],
            'billing_start_date' => now()->addMonth()->toDateString(),
            'transactional_consent' => '1',
        ])->assertStatus(422)->assertJsonValidationErrors('membership_start_date');

        $this->assertDatabaseMissing('users', ['email' => 'newly.created@example.com']);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function ownerAndMember(): array
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'date_of_birth' => now()->subYears(30)->toDateString(),
        ]);

        return [$owner, $member];
    }
}
