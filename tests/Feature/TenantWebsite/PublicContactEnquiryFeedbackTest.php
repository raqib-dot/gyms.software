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
 * What a visitor sees after sending the gym website contact form: why it
 * was refused, what they typed, and the confirmation in their own language.
 * Without these the enquiry is lost with no message on screen.
 */
class PublicContactEnquiryFeedbackTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://feedbackgym.gyms.software';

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

    public function test_boutique_contact_page_says_why_an_enquiry_was_refused_and_keeps_what_was_typed(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->get(self::HOST.'/en/contact')->assertOk();

        $this->from(self::HOST.'/en/contact')
            ->post(self::HOST.'/en/contact/enquiry', array_merge($this->enquiry(), ['message' => '']))
            ->assertRedirect(self::HOST.'/en/contact');

        $this->get(self::HOST.'/en/contact')
            ->assertOk()
            ->assertSee('data-contact-enquiry-errors', false)
            ->assertSeeText('The message field is required.')
            ->assertSee('value="Jordan Prospect"', false);

        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_boutique_contact_page_says_when_the_visitor_has_to_wait(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->post(self::HOST.'/en/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/en/contact');
        $this->get(self::HOST.'/en/contact')->assertOk();

        $this->post(self::HOST.'/en/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/en/contact');

        $this->get(self::HOST.'/en/contact')
            ->assertOk()
            ->assertSee('data-contact-enquiry-errors', false)
            ->assertSeeText('Too many messages. Please wait a few minutes and try again.');

        $this->assertSame(1, SupportTicket::query()->count());
    }

    public function test_enquiry_with_text_that_is_not_utf8_is_refused_rather_than_failing(): void
    {
        $gym = $this->createPublishedWebsiteGym('boutique');

        // A client that posts Latin-1 bytes used to get as far as the insert,
        // where MySQL refused them and the visitor saw a server error.
        $response = $this->from(self::HOST.'/en/contact')
            ->post(self::HOST.'/en/contact/enquiry', array_merge($this->enquiry(), [
                'full_name' => "Ren\xE9 Latin",
                'message' => "Caf\xE9 question \xFF",
            ]));

        $response->assertRedirect(self::HOST.'/en/contact')
            ->assertSessionHasErrors(['full_name', 'message']);

        $this->assertSame(0, SupportTicket::query()->where('gym_id', $gym->id)->count());

        // The field is refused with a plain message, the refilled form does
        // not put the broken bytes back on the page, and the visitor can send
        // the corrected enquiry at once.
        $page = $this->get(self::HOST.'/en/contact')
            ->assertOk()
            ->assertSeeText('Some of the text you typed could not be read. Please type it again.');
        $this->assertTrue(mb_check_encoding((string) $page->getContent(), 'UTF-8'));

        $this->post(self::HOST.'/en/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/en/contact');
        $this->assertSame(1, SupportTicket::query()->where('gym_id', $gym->id)->count());
    }

    public function test_boutique_contact_page_opens_after_fields_were_posted_as_lists(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->assertContactPageSurvivesListFields();
    }

    public function test_strength_contact_page_opens_after_fields_were_posted_as_lists(): void
    {
        $this->createPublishedWebsiteGym('strength');

        $this->assertContactPageSurvivesListFields();
    }

    public function test_shared_enquiry_form_renders_when_old_input_holds_lists(): void
    {
        $session = $this->app['session.store'];
        $session->put('_old_input', [
            'full_name' => ['x'],
            'email' => ['x'],
            'phone' => ['x'],
            'subject' => ['x'],
            'message' => ['x'],
        ]);
        $request = \Illuminate\Http\Request::create(self::HOST.'/en/contact');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $html = view('tenant.templates.partials.contact-enquiry-form', [
            'errors' => new \Illuminate\Support\ViewErrorBag,
        ])->render();

        $this->assertStringContainsString('name="full_name" type="text" value=""', $html);
        $this->assertStringContainsString('name="subject" type="text" value=""', $html);
    }

    public function test_unprefixed_enquiry_goes_back_to_the_language_the_visitor_was_reading(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->get(self::HOST.'/de/contact')->assertOk();

        $this->post(self::HOST.'/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/de/contact');

        $this->get(self::HOST.'/de/contact')
            ->assertOk()
            ->assertSeeText('Danke. Ihre Anfrage wurde an das Team des Studios gesendet.');
    }

    public function test_held_back_unprefixed_enquiry_also_goes_back_to_the_visitors_language(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->get(self::HOST.'/de/contact')->assertOk();
        $this->post(self::HOST.'/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/de/contact');
        $this->get(self::HOST.'/de/contact')->assertOk();

        $this->post(self::HOST.'/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/de/contact')
            ->assertSessionHas('error', 'Zu viele Nachrichten. Bitte warten Sie einige Minuten und versuchen Sie es erneut.');

        $this->assertSame(1, SupportTicket::query()->count());
    }

    public function test_confirmation_is_in_the_language_of_the_page(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->post(self::HOST.'/fr/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/fr/contact');

        $this->get(self::HOST.'/fr/contact')
            ->assertOk()
            ->assertSeeText('Merci. Votre demande a été envoyée à l’équipe de la salle.');
    }

    public function test_a_page_on_another_site_cannot_choose_the_language_of_the_redirect(): void
    {
        $this->createPublishedWebsiteGym('boutique');

        $this->withHeader('Referer', 'https://elsewhere.example/de/contact')
            ->post(self::HOST.'/contact/enquiry', $this->enquiry())
            ->assertRedirect(self::HOST.'/en/contact');
    }

    public function test_saved_contact_page_keeps_what_the_visitor_typed_after_a_refusal(): void
    {
        $this->createPublishedWebsiteGym('strength', [
            'contact' => [
                'enabled' => true,
                'html' => '<!DOCTYPE html><html><head><title>Contact</title></head><body>'
                    .'<form method="POST" action="/en/contact/enquiry" data-saved-contact-form>'
                    .'<input type="hidden" name="_token" value="ownerSessionToken0123456789abcdefghijklmn">'
                    .'<input type="hidden" name="subject" value="Website contact enquiry">'
                    .'<input name="full_name" value="">'
                    .'<input type="email" name="email">'
                    .'<textarea name="message"></textarea>'
                    .'<input type="checkbox" name="transactional_consent" value="1">'
                    .'<button type="submit">Send</button>'
                    .'</form>'
                    .'<form method="GET" action="/en/search"><input name="email" value=""></form>'
                    .'</body></html>',
            ],
        ]);

        $this->from(self::HOST.'/en/contact')
            ->post(self::HOST.'/en/contact/enquiry', array_merge($this->enquiry(), [
                'full_name' => 'Jordan $1 Prospect',
                'email' => 'not-an-email',
                'message' => 'Do you have <b>squat</b> racks & "platforms"?',
            ]))
            ->assertRedirect(self::HOST.'/en/contact');

        $html = $this->get(self::HOST.'/en/contact')
            ->assertOk()
            ->assertSee('data-saved-page-notice="error"', false)
            ->getContent();

        $this->assertStringContainsString('name="full_name" value="Jordan $1 Prospect"', $html);
        $this->assertStringContainsString('name="email" value="not-an-email"', $html);
        $this->assertStringContainsString(
            '<textarea name="message">Do you have &lt;b&gt;squat&lt;/b&gt; racks &amp; &quot;platforms&quot;?</textarea>',
            $html
        );
        $this->assertMatchesRegularExpression('/<input[^>]*name="transactional_consent"[^>]*checked/', $html);
        // Only the enquiry form is refilled, and hidden fields keep their value.
        $this->assertStringContainsString('<form method="GET" action="/en/search"><input name="email" value="">', $html);
        $this->assertStringContainsString('name="subject" value="Website contact enquiry"', $html);
    }

    /**
     * A crafted post can send any text field as a list. It is refused, the
     * list is flashed back, and the contact page still has to open.
     */
    private function assertContactPageSurvivesListFields(): void
    {
        $this->get(self::HOST.'/en/contact')->assertOk();

        $this->from(self::HOST.'/en/contact')
            ->post(self::HOST.'/en/contact/enquiry', array_merge($this->enquiry(), [
                'full_name' => ['x'],
                'email' => ['x'],
                'phone' => ['x'],
                'subject' => ['x'],
                'message' => ['x'],
            ]))
            ->assertRedirect(self::HOST.'/en/contact')
            ->assertSessionHasErrors(['full_name', 'email', 'subject', 'message']);

        $this->get(self::HOST.'/en/contact')
            ->assertOk()
            ->assertSee('name="subject" value="Website contact enquiry"', false);

        $this->assertSame(0, SupportTicket::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function enquiry(): array
    {
        return [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.feedback@example.test',
            'subject' => 'Website contact enquiry',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => '1',
        ];
    }

    /**
     * @param  array<string, mixed>  $pageOverrides
     */
    private function createPublishedWebsiteGym(string $templateKey, array $pageOverrides = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'website-feedback-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Feedback Package',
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
            'name' => 'Feedback Gym',
            'subdomain' => 'feedbackgym',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => $templateKey,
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
            'email' => 'team@feedback-gym.test',
            'phone' => '+447700900002',
        ]);
    }
}
