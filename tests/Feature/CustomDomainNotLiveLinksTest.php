<?php

namespace Tests\Feature;

use App\Mail\MemberCredentialsMail;
use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Services\MemberCredentialsEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An admin saves a gym's custom domain before the owner has added the DNS
 * records. Until the domain has served the gym over HTTPS, links we send out
 * have to stay on the platform subdomain, which is the address that works.
 */
class CustomDomainNotLiveLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('mail.from.address', 'no-reply@gyms.software');
    }

    #[Test]
    public function the_welcome_email_links_to_the_subdomain_until_the_custom_domain_is_live(): void
    {
        Mail::fake();

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'www.example-gym.com',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'new.member@example.com',
        ]);

        $this->assertTrue(app(MemberCredentialsEmailService::class)->sendWelcome($member, '12345'));

        Mail::assertSent(MemberCredentialsMail::class, fn (MemberCredentialsMail $mail): bool => $mail->loginUrl === 'https://flexfitness.gyms.software/member/login');
    }

    #[Test]
    public function the_welcome_email_links_to_the_custom_domain_once_it_is_live(): void
    {
        Mail::fake();

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'www.example-gym.com',
            'custom_domain_live_host' => 'www.example-gym.com',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'new.member@example.com',
        ]);

        $this->assertTrue(app(MemberCredentialsEmailService::class)->sendWelcome($member, '12345'));

        Mail::assertSent(MemberCredentialsMail::class, fn (MemberCredentialsMail $mail): bool => $mail->loginUrl === 'https://www.example-gym.com/member/login');
    }

    #[Test]
    public function the_gym_base_url_is_the_subdomain_until_the_custom_domain_is_live(): void
    {
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        $gym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'www.example-gym.com',
        ]);

        $this->assertSame('', $gym->fresh()->liveCustomDomain());
        $this->assertSame('https://flexfitness.gyms.software', $gym->fresh()->tenantBaseUrl());

        Gym::query()->whereKey($gym->id)->update(['custom_domain_live_host' => 'www.example-gym.com']);

        $this->assertSame('www.example-gym.com', $gym->fresh()->liveCustomDomain());
        $this->assertSame('https://www.example-gym.com', $gym->fresh()->tenantBaseUrl());

        // A changed domain has to go live again.
        $gym->fresh()->update(['custom_domain' => 'join.example-gym.com']);

        $this->assertSame('', $gym->fresh()->liveCustomDomain());
        $this->assertSame('https://flexfitness.gyms.software', $gym->fresh()->tenantBaseUrl());
    }

    #[Test]
    public function a_gym_with_no_subdomain_still_gets_its_custom_domain_as_base_url(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => null,
            'custom_domain' => 'www.example-gym.com',
        ]);

        $this->assertSame('https://www.example-gym.com', $gym->fresh()->tenantBaseUrl());
    }
}
