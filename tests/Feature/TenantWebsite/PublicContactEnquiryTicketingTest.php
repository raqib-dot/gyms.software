<?php

namespace Tests\Feature\TenantWebsite;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Mail\MemberSupportExternalReplyMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class PublicContactEnquiryTicketingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_public_contact_page_shows_enquiry_form_and_contact_details(): void
    {
        [$gym] = $this->createPublishedWebsiteGymScenario([
            'email' => 'hello@contact-gym.test',
            'phone' => '+447700900101',
        ]);

        $response = $this->get('https://' . $gym->subdomain . '.gyms.software/contact');

        $response->assertOk();
        $response->assertSee('Send us a message');
        $response->assertSee('action="/en/contact/enquiry"', false);
        $response->assertSee('name="full_name"', false);
        $response->assertSee('name="email"', false);
        $response->assertSee('name="subject"', false);
        $response->assertSee('name="message"', false);
        $response->assertSee('hello@contact-gym.test');
        $response->assertSee('mailto:hello@contact-gym.test');
    }

    public function test_submitting_public_contact_enquiry_creates_member_support_ticket_for_gym(): void
    {
        [$gym] = $this->createPublishedWebsiteGymScenario();

        $response = $this->post('https://' . $gym->subdomain . '.gyms.software/en/contact/enquiry', [
            'full_name' => 'Jordan Prospect',
            'email' => 'jordan.prospect@example.test',
            'phone' => '+447700900202',
            'subject' => 'Interested in joining',
            'message' => 'Can you tell me which plan is best for beginner strength training?',
            'transactional_consent' => true,
        ]);

        $response->assertRedirect('https://' . $gym->subdomain . '.gyms.software/en/contact');
        $response->assertSessionHas('success');

        $ticket = SupportTicket::query()->where('gym_id', $gym->id)->firstOrFail();

        $this->assertSame(SupportTicket::SCOPE_MEMBER_SUPPORT, (string) $ticket->scope);
        $this->assertSame('Jordan Prospect', (string) $ticket->requester_name);
        $this->assertSame('jordan.prospect@example.test', (string) $ticket->requester_email);
        $this->assertSame('+447700900202', (string) $ticket->requester_phone);
        $this->assertNull($ticket->created_by);
        $this->assertNull($ticket->requester_user_id);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => null,
            'is_staff_reply' => 0,
            'body' => "Can you tell me which plan is best for beginner strength training?\n\n---\nEmail consent: essential accepted; marketing not accepted.",
        ]);
    }

    public function test_gym_reply_to_public_enquiry_sends_email_to_external_requester(): void
    {
        Mail::fake();

        [$gym] = $this->createPublishedWebsiteGymScenario();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'created_by' => null,
            'requester_user_id' => null,
            'requester_name' => 'Jordan Prospect',
            'requester_email' => 'jordan.prospect@example.test',
            'requester_phone' => '+447700900202',
            'subject' => 'Interested in joining',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'general',
            'impact_level' => 'single_user',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => true,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => null,
            'body' => 'Can you tell me which plan is best for beginner strength training?',
            'is_staff_reply' => false,
            'attachments' => [],
        ]);

        $response = $this->actingAs($owner)->post(
            'https://' . $gym->subdomain . '.gyms.software/gym/support/members/' . $ticket->id . '/reply',
            [
                'message' => 'Absolutely. Our Starter Strength plan is ideal and includes onboarding sessions.',
            ]
        );

        $response->assertRedirect();
        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'is_staff_reply' => 1,
            'body' => 'Absolutely. Our Starter Strength plan is ideal and includes onboarding sessions.',
        ]);

        Mail::assertSent(MemberSupportExternalReplyMail::class, function (MemberSupportExternalReplyMail $mail): bool {
            return $mail->hasTo('jordan.prospect@example.test');
        });
    }

    public function test_gym_reply_to_public_enquiry_emails_the_attached_files(): void
    {
        Mail::fake();
        Storage::fake('public');

        [$gym] = $this->createPublishedWebsiteGymScenario();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $ticket = $this->createPublicEnquiryTicket($gym);

        $this->actingAs($owner)->post(
            'https://' . $gym->subdomain . '.gyms.software/gym/support/members/' . $ticket->id . '/reply',
            [
                'message' => 'Timetable attached.',
                'attachments' => [UploadedFile::fake()->create('timetable.pdf', 20, 'application/pdf')],
            ]
        )->assertRedirect();

        $reply = SupportTicketMessage::query()
            ->where('support_ticket_id', $ticket->id)
            ->where('is_staff_reply', true)
            ->firstOrFail();
        $path = (string) data_get($reply->attachments, '0.path');
        Storage::disk('public')->assertExists($path);

        Mail::assertSent(MemberSupportExternalReplyMail::class, function (MemberSupportExternalReplyMail $mail) use ($path): bool {
            $mail->assertHasAttachmentFromStorageDisk('public', $path, 'timetable.pdf');
            $mail->assertDontSeeInHtml('too big to attach');

            return $mail->hasTo('jordan.prospect@example.test');
        });
    }

    public function test_external_reply_email_links_files_that_are_too_big_to_attach(): void
    {
        Storage::fake('public');

        [$gym] = $this->createPublishedWebsiteGymScenario();
        $ticket = $this->createPublicEnquiryTicket($gym);

        $folder = 'support-tickets/' . $ticket->id . '/messages/1/';
        $sixMegabytes = str_repeat('a', 6 * 1024 * 1024);
        Storage::disk('public')->put($folder . 'first.pdf', $sixMegabytes);
        Storage::disk('public')->put($folder . 'second.pdf', $sixMegabytes);

        $reply = $ticket->messages()->create([
            'user_id' => null,
            'body' => 'Both brochures attached.',
            'is_staff_reply' => true,
            'attachments' => [
                [
                    'disk' => 'public',
                    'path' => $folder . 'first.pdf',
                    'url' => 'https://gyms.software/storage/' . $folder . 'first.pdf',
                    'original_name' => 'Brochure one.pdf',
                ],
                [
                    'disk' => 'public',
                    'path' => $folder . 'second.pdf',
                    'url' => 'https://gyms.software/storage/' . $folder . 'second.pdf',
                    'original_name' => 'Brochure two.pdf',
                ],
                [
                    'disk' => 'public',
                    'path' => $folder . 'deleted.pdf',
                    'url' => 'https://gyms.software/storage/' . $folder . 'deleted.pdf',
                    'original_name' => 'Deleted.pdf',
                ],
            ],
        ]);

        $mail = new MemberSupportExternalReplyMail($ticket->load('gym'), $reply);

        $mail->assertHasAttachmentFromStorageDisk('public', $folder . 'first.pdf', 'Brochure one.pdf');
        $this->assertFalse($mail->hasAttachmentFromStorageDisk('public', $folder . 'second.pdf', 'Brochure two.pdf'));
        $this->assertFalse($mail->hasAttachmentFromStorageDisk('public', $folder . 'deleted.pdf', 'Deleted.pdf'));

        $mail->assertSeeInHtml('too big to attach');
        $mail->assertSeeInHtml('href="https://gyms.software/storage/' . $folder . 'second.pdf"', false);
        $mail->assertSeeInHtml('Brochure two.pdf');
        $mail->assertDontSeeInHtml('Deleted.pdf');
    }

    private function createPublicEnquiryTicket(Gym $gym): SupportTicket
    {
        $ticket = SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'scope' => SupportTicket::SCOPE_MEMBER_SUPPORT,
            'created_by' => null,
            'requester_user_id' => null,
            'requester_name' => 'Jordan Prospect',
            'requester_email' => 'jordan.prospect@example.test',
            'subject' => 'Class timetable',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'category' => 'general',
            'impact_level' => 'single_user',
            'status' => SupportTicket::STATUS_OPEN,
            'notify_via_email' => true,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => null,
            'body' => 'Could you send me the class timetable?',
            'is_staff_reply' => false,
            'attachments' => [],
        ]);

        return $ticket;
    }

    /**
     * @param  array<string, mixed>  $gymOverrides
     * @return array{0: Gym, 1: GymPackage}
     */
    private function createPublishedWebsiteGymScenario(array $gymOverrides = []): array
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
            'features' => [
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog
            ->shouldReceive('findPackageById')
            ->zeroOrMoreTimes()
            ->with($package->id)
            ->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        $gym = Gym::factory()->create(array_replace([
            'name' => 'Contact Gym',
            'subdomain' => 'contactgym',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
            'email' => 'team@contact-gym.test',
            'phone' => '+447700900001',
        ], $gymOverrides));

        return [$gym, $package];
    }
}
