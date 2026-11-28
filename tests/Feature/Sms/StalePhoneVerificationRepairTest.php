<?php

namespace Tests\Feature\Sms;

use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\SmsMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StalePhoneVerificationRepairTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_09_27_180000_clear_phone_verification_left_on_changed_numbers.php';

    public function test_marks_left_on_numbers_nobody_checked_are_cleared(): void
    {
        $verifiedAt = Carbon::parse('2026-09-01 10:00:00');
        $gym = Gym::factory()->create(['country' => 'GB']);
        $addon = GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'credit_balance_pence' => 0,
        ]);

        // Changed in the portal after the check, typed with spaces or as a
        // local number: no code was ever sent to either.
        $spaced = $this->member($gym, '+44 7700 900999', $verifiedAt);
        $local = $this->member($gym, '07700 900998', $verifiedAt);

        // The code went to this number: kept.
        $checked = $this->member($gym, '+447700900123', $verifiedAt);
        $this->code($addon, $checked, '+447700900123', $verifiedAt->copy()->subMinutes(2));

        // Same number typed again with spaces after the check: kept.
        $retyped = $this->member($gym, '+44 7700 900124', $verifiedAt);
        $this->code($addon, $retyped, '+447700900124', $verifiedAt->copy()->subMinutes(2));

        // Changed to another exact number after the check: cleared.
        $swapped = $this->member($gym, '+447700900555', $verifiedAt);
        $this->code($addon, $swapped, '+447700900125', $verifiedAt->copy()->subMinutes(2));

        // A code for the new number was sent later but never entered: the
        // mark still belongs to the old number, so it is cleared.
        $pending = $this->member($gym, '+447700900777', $verifiedAt);
        $this->code($addon, $pending, '+447700900126', $verifiedAt->copy()->subMinutes(2));
        $this->code($addon, $pending, '+447700900777', $verifiedAt->copy()->addDay());

        // No code on this database (a gym on its own database) and an exact
        // number: nothing shows it changed, so it is kept.
        $noRecord = $this->member($gym, '+447700900888', $verifiedAt);

        // Never verified: left alone.
        $unverified = $this->member($gym, '+44 7700 900111', null);

        $this->runMigration();

        $this->assertNull($spaced->fresh()->phone_verified_at);
        $this->assertNull($local->fresh()->phone_verified_at);
        $this->assertNotNull($checked->fresh()->phone_verified_at);
        $this->assertNotNull($retyped->fresh()->phone_verified_at);
        $this->assertNull($swapped->fresh()->phone_verified_at);
        $this->assertNull($pending->fresh()->phone_verified_at);
        $this->assertNotNull($noRecord->fresh()->phone_verified_at);
        $this->assertNull($unverified->fresh()->phone_verified_at);

        // The members still verified keep the date they were checked on.
        $this->assertSame($verifiedAt->toDateTimeString(), $checked->fresh()->phone_verified_at->toDateTimeString());

        // Running it again changes nothing.
        $this->runMigration();
        $this->assertNotNull($checked->fresh()->phone_verified_at);
        $this->assertNotNull($retyped->fresh()->phone_verified_at);
        $this->assertNotNull($noRecord->fresh()->phone_verified_at);
    }

    public function test_the_tenant_database_has_no_copy_because_it_has_no_users(): void
    {
        $this->assertFileDoesNotExist(base_path('database/migrations/tenant/'.self::MIGRATION));
    }

    private function member(Gym $gym, string $phone, ?Carbon $verifiedAt): User
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'phone' => $phone,
            'sms_consent_given_at' => now(),
        ]);

        // Straight to the row, as the old portal save left it.
        User::query()->whereKey($member->id)->toBase()->update(['phone_verified_at' => $verifiedAt]);

        return $member;
    }

    private function code(GymSmsAddon $addon, User $member, string $to, Carbon $sentAt): void
    {
        $message = SmsMessage::query()->create([
            'gym_sms_addon_id' => $addon->id,
            'member_user_id' => $member->id,
            'direction' => 'outbound',
            'body' => 'Your gym verification code is 123456. It expires in 10 minutes.',
            'from_number' => '+442080000000',
            'to_number' => $to,
            'twilio_message_sid' => 'SM'.$member->id.$sentAt->timestamp,
            'twilio_status' => 'delivered',
            'country_iso' => 'GB',
            'rate_pence_per_segment' => 5,
            'segments' => 1,
            'amount_deducted_pence' => 5,
        ]);

        $message->forceFill(['created_at' => $sentAt, 'updated_at' => $sentAt])->save();
    }

    private function runMigration(): void
    {
        $migration = require base_path('database/migrations/'.self::MIGRATION);
        $migration->up();
    }
}
