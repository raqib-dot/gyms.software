<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Mail\MemberCredentialsMail;
use App\Models\Gym;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberSignupCredentialsEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['mail.from.address' => 'no-reply@gyms.software']);
        config(['cluster.cloudflare.base_domain' => 'gyms.software']);
    }

    #[Test]
    public function staff_created_member_receives_credentials_email_with_their_pin(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($owner)->post(route('members.store'), [
            'first_name' => 'Newly',
            'last_name' => 'Created',
            'email' => 'newly.created@example.com',
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'transactional_consent' => '1',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('generated_pin');
        $generatedPin = (string) session('generated_pin');

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('email', 'newly.created@example.com')
            ->firstOrFail();

        $this->assertNotNull($member->email_verified_at);

        $sentTempPassword = null;
        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($member, $generatedPin, &$sentTempPassword) {
            $sentTempPassword = $mail->tempPassword;

            return $mail->member->id === $member->id
                && $mail->pinCode === $generatedPin
                && $mail->loginUrl === 'https://flexfitness.gyms.software/member/login'
                && $mail->hasTo('newly.created@example.com');
        });

        $member->refresh();
        $this->assertTrue((bool) $member->must_change_password);
        $this->assertTrue(Hash::check((string) $sentTempPassword, (string) $member->password));
        // The emailed PIN is the same one staff sees on the success screen.
        $this->assertSame($generatedPin, $member->revealed_pin);
    }

    #[Test]
    public function member_created_without_pin_gets_credentials_email_without_a_pin(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($owner)->post(route('members.store'), [
            'first_name' => 'No',
            'last_name' => 'Pin',
            'email' => 'no.pin@example.com',
            'date_of_birth' => now()->subYears(30)->toDateString(),
            'pin_enabled' => '0',
            'transactional_consent' => '1',
        ]);

        $response->assertRedirect();

        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) {
            return $mail->pinCode === null
                && $mail->hasTo('no.pin@example.com');
        });
    }

    #[Test]
    public function website_checkout_creation_sends_credentials_and_repeat_lookups_do_not(): void
    {
        $gym = Gym::factory()->create();
        $service = app(MembershipService::class);

        $member = $service->findOrCreatePublicWebsiteMember($gym, [
            'email' => 'web.signup@example.com',
            'first_name' => 'Web',
            'last_name' => 'Signup',
        ]);

        $this->assertTrue($member->wasRecentlyCreated);
        $member->refresh();
        $this->assertTrue((bool) $member->must_change_password);

        // Second checkout with the same email reuses the account silently.
        $again = $service->findOrCreatePublicWebsiteMember($gym, [
            'email' => 'web.signup@example.com',
            'first_name' => 'Web',
            'last_name' => 'Signup',
        ]);

        $this->assertSame($member->id, $again->id);

        Mail::assertSent(MemberCredentialsMail::class, 1);
        Mail::assertSent(MemberCredentialsMail::class, function (MemberCredentialsMail $mail) use ($member) {
            return $mail->member->id === $member->id
                && $mail->hasTo('web.signup@example.com')
                && is_string($mail->pinCode)
                && $mail->pinCode !== '';
        });
    }
}
