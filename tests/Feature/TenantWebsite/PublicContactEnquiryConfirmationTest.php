<?php

namespace Tests\Feature\TenantWebsite;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SupportTicket;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Runs with the locale prefix redirect switched on, as in production, so a
 * redirect that bounces through it would lose the one-request flash message.
 */
class PublicContactEnquiryConfirmationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_visitor_sees_the_confirmation_after_sending_an_enquiry(): void
    {
        $gym = $this->createPublishedWebsiteGym();
        $host = 'https://' . $gym->subdomain . '.gyms.software';

        $response = $this->post($host . '/en/contact/enquiry', [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.prospect@example.test',
            'subject' => 'Interested in joining',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => true,
        ]);

        // Straight to the page the visitor was on, not the unprefixed /contact
        // that the locale redirect would bounce (and so drop the flash message).
        $response->assertRedirect($host . '/en/contact');
        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());

        $this->get($host . '/en/contact')
            ->assertOk()
            ->assertSeeText('Thanks. Your enquiry has been sent to the gym team.');
    }

    public function test_unprefixed_enquiry_post_also_lands_on_a_locale_prefixed_contact_page(): void
    {
        $gym = $this->createPublishedWebsiteGym();
        $host = 'https://' . $gym->subdomain . '.gyms.software';

        $response = $this->post($host . '/contact/enquiry', [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.prospect@example.test',
            'subject' => 'Interested in joining',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => true,
        ]);

        $location = (string) $response->headers->get('Location');
        $this->assertMatchesRegularExpression('#^' . preg_quote($host, '#') . '/[a-z]{2}(-[a-z]{2})?/contact$#', $location);

        $this->get($location)
            ->assertOk()
            ->assertSeeText('Thanks. Your enquiry has been sent to the gym team.');
    }

    /**
     * A saved ("Use edited page") contact page is static HTML, so it has to be
     * given the confirmation and any refusal, or the visitor sees the same
     * empty form after sending and sends it again.
     */
    public function test_saved_contact_page_shows_the_confirmation_and_the_errors(): void
    {
        $gym = $this->createPublishedWebsiteGym($this->savedContactPage());
        $host = 'https://' . $gym->subdomain . '.gyms.software';

        $this->get($host . '/en/contact')
            ->assertOk()
            ->assertSee('data-saved-contact-form', false)
            ->assertDontSee('data-saved-page-notice', false);

        $this->from($host . '/en/contact')
            ->post($host . '/en/contact/enquiry', [
                'full_name' => 'Jordan Prospect',
                'email' => 'not-an-email',
                'subject' => 'Interested in joining',
                'message' => 'Can you tell me which plan is best for beginner strength training?',
                'transactional_consent' => true,
            ])
            ->assertRedirect($host . '/en/contact');

        $this->get($host . '/en/contact')
            ->assertOk()
            ->assertSee('data-saved-page-notice="error"', false);

        $this->post($host . '/en/contact/enquiry', [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.saved@example.test',
            'subject' => 'Interested in joining',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => true,
        ])->assertRedirect($host . '/en/contact');

        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());

        $this->get($host . '/en/contact')
            ->assertOk()
            ->assertSee('data-saved-page-notice="success"', false)
            ->assertSeeText('Thanks. Your enquiry has been sent to the gym team.');
    }

    public function test_fixing_a_refused_enquiry_and_sending_again_at_once_goes_through(): void
    {
        $gym = $this->createPublishedWebsiteGym();
        $host = 'https://' . $gym->subdomain . '.gyms.software';
        $enquiry = [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.resend@example.test',
            'subject' => 'Interested in joining',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => true,
        ];

        $this->postJson($host . '/en/contact/enquiry', array_merge($enquiry, ['message' => '']))
            ->assertStatus(422);

        $this->post($host . '/en/contact/enquiry', $enquiry)
            ->assertRedirect($host . '/en/contact');

        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());

        // A second accepted enquiry in the same minute is still held back.
        $this->post($host . '/en/contact/enquiry', $enquiry)
            ->assertSessionHas('error', 'Too many messages. Please wait a few minutes and try again.');

        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());
    }

    public function test_saved_contact_form_posts_in_the_language_the_visitor_is_reading(): void
    {
        $gym = $this->createPublishedWebsiteGym($this->savedContactPage());
        $host = 'https://' . $gym->subdomain . '.gyms.software';

        $this->get($host . '/fr/contact')
            ->assertOk()
            ->assertSee('action="/fr/contact/enquiry"', false)
            ->assertDontSee('action="/en/contact/enquiry"', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function savedContactPage(): array
    {
        return [
            'contact' => [
                'enabled' => true,
                'html' => '<!DOCTYPE html><html><head><title>Contact</title></head><body>'
                    . '<h1>Talk to us</h1>'
                    . '<form method="POST" action="/en/contact/enquiry" data-saved-contact-form>'
                    . '<input type="hidden" name="_token" value="ownerSessionToken0123456789abcdefghijklmn">'
                    . '<input name="full_name"><input name="email"><button type="submit">Send</button>'
                    . '</form></body></html>',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $pageOverrides
     */
    private function createPublishedWebsiteGym(array $pageOverrides = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'website-contact-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Contact Package',
            'description' => 'Website-enabled package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()->with($package->id)->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        return Gym::factory()->create([
            'name' => 'Contact Gym',
            'subdomain' => 'contactconfirm',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                    'page_overrides' => $pageOverrides,
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
            'email' => 'team@contact-gym.test',
            'phone' => '+447700900001',
        ]);
    }
}
