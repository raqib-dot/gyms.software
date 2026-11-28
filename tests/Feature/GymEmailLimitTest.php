<?php

namespace Tests\Feature;

use App\Mail\KioskRegistrationOtpMail;
use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\GymMailSenderResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\OrdinaryGymNoticeMail;
use Tests\TestCase;

class GymEmailLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();
    }

    #[Test]
    public function otp_email_counts_against_the_single_monthly_email_usage_counter(): void
    {
        $gym = $this->createGymWithEmailLimit(10);

        Mail::to('member.otp@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $this->assertDatabaseHas('gym_email_usage_counters', [
            'gym_id' => $gym->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'total_sent' => 1,
        ]);

        $this->assertFalse(Schema::hasColumn('gym_email_usage_counters', 'transactional_sent'));
    }

    #[Test]
    public function transactional_email_is_blocked_by_the_single_monthly_email_limit(): void
    {
        $gym = $this->createGymWithEmailLimit(1);

        Mail::to('first.otp@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Monthly email send limit reached');

        Mail::to('second.member@example.com')->send(new OrdinaryGymNoticeMail($gym));
    }

    #[Test]
    public function sign_in_and_account_email_still_goes_out_once_the_allowance_is_used(): void
    {
        // A gym at its limit must still be able to reset a password and let a
        // new member finish joining. The sends still count as usage.
        $gym = $this->createGymWithEmailLimit(1);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member.reset@limitedgym.test',
            'email_verified_at' => now(),
        ]);

        Mail::to('first.member@example.com')->send(new OrdinaryGymNoticeMail($gym));

        Mail::to('joining.member@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));
        $member->notifyNow(new \App\Notifications\BrandedResetPasswordNotification('reset-token'), ['mail']);

        $sentTo = collect(app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages())
            ->map(fn ($sent): string => $sent->getOriginalMessage()->getTo()[0]->getAddress())
            ->all();

        $this->assertSame(['first.member@example.com', 'joining.member@example.com', 'member.reset@limitedgym.test'], $sentTo);
        $this->assertSame(3, (int) \App\Models\GymEmailUsageCounter::query()->where('gym_id', $gym->id)->value('total_sent'));

        // Everything else is still held back.
        $this->expectException(\App\Exceptions\EmailDeliveryBlockedException::class);
        Mail::to('second.member@example.com')->send(new OrdinaryGymNoticeMail($gym));
    }

    #[Test]
    public function staff_invites_past_the_allowance_are_capped_each_day(): void
    {
        // The owner can rewrite the invite in Reach and send it to any
        // address, so past the allowance only a few a day go out.
        $gym = $this->createGymWithEmailLimit(1);
        Mail::to('first.member@example.com')->send(new OrdinaryGymNoticeMail($gym));

        $invite = fn (int $n): \App\Mail\StaffInvitation => new \App\Mail\StaffInvitation(
            gym: $gym,
            invitation: new \App\Models\StaffInvitation(['gym_id' => $gym->id, 'email' => "coach{$n}@example.com", 'role' => 'staff']),
            acceptUrl: 'https://limitedgym.test/staff/invite/accept',
            loginUrl: 'https://limitedgym.test/gym/login',
            expiresAt: now()->addDays(7),
            subjectLineOverride: 'Join our team',
            htmlContentOverride: '<p>Any text the owner wrote.</p>',
        );

        $cap = \App\Services\GymEmailLimitService::CAPPED_ACCOUNT_SENDS_PER_DAY;
        for ($n = 1; $n <= $cap; $n++) {
            Mail::to("coach{$n}@example.com")->send($invite($n));
        }

        $this->assertCount($cap + 1, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());

        try {
            Mail::to('one.too.many@example.com')->send($invite($cap + 1));
            $this->fail('Staff invites past the daily cap must be held back.');
        } catch (\App\Exceptions\EmailDeliveryBlockedException $e) {
            $this->assertStringContainsString('Monthly email send limit reached', $e->getMessage());
        }

        // The next day there are a few more.
        $this->travel(1)->days();
        Mail::to('next.day@example.com')->send($invite($cap + 2));
        $this->assertCount($cap + 2, app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());
    }

    #[Test]
    public function total_email_limit_counts_reach_email_and_blocks_further_sends(): void
    {
        $gym = $this->createGymWithEmailLimit(1);

        Mail::to('lead@example.com')->send(
            (new ReachCampaignMail('Spring campaign', '<p>Hello</p>'))->with(['gym' => $gym])
        );

        $this->assertDatabaseHas('gym_email_usage_counters', [
            'gym_id' => $gym->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'total_sent' => 1,
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Monthly email send limit reached');

        Mail::to('member@example.com')->send(new OrdinaryGymNoticeMail($gym));
    }

    #[Test]
    public function a_blocked_send_is_marked_as_one_that_a_retry_would_not_fix(): void
    {
        $gym = $this->createGymWithEmailLimit(1);

        Mail::to('first.otp@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $this->expectException(\App\Exceptions\EmailDeliveryBlockedException::class);

        Mail::to('second.member@example.com')->send(new OrdinaryGymNoticeMail($gym));
    }

    #[Test]
    public function platform_mail_to_an_owner_neither_uses_nor_is_stopped_by_their_gyms_allowance(): void
    {
        // A billing notice, a support reply or a platform campaign is our
        // mail, not the gym's. An owner who has used their allowance must
        // still be told their payment failed.
        $gym = $this->createGymWithEmailLimit(1);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@limitedgym.test',
            'email_verified_at' => now(),
        ]);

        Mail::to('first.otp@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $ticket = (new \App\Models\SupportTicket)->forceFill([
            'id' => 52,
            'gym_id' => $gym->id,
            'subject' => 'Card reader offline',
            'notify_via_email' => true,
        ]);
        $owner->notifyNow(
            new \App\Notifications\SupportTicketStatusChangedNotification($ticket, \App\Models\SupportTicket::STATUS_CLOSED),
            ['mail'],
        );

        Mail::to($owner->email)->send(
            (new ReachCampaignMail('Platform news', '<p>New reports are live.</p>'))
                ->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true)
        );

        $sentTo = collect(app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages())
            ->map(fn ($sent): string => $sent->getOriginalMessage()->getTo()[0]->getAddress())
            ->all();

        $this->assertSame(['first.otp@example.com', 'owner@limitedgym.test', 'owner@limitedgym.test'], $sentTo);
        $this->assertDatabaseHas('gym_email_usage_counters', [
            'gym_id' => $gym->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'total_sent' => 1,
        ]);
    }

    private function createGymWithEmailLimit(?int $monthlyEmailLimit): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'email-limited-package',
            'name' => 'Email Limited',
            'description' => 'Email limited package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
            ],
            'limits' => [
                'monthly_email_limit' => $monthlyEmailLimit,
            ],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);
    }
}
