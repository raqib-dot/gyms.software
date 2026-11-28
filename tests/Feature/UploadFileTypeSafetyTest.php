<?php

namespace Tests\Feature;

use App\Http\Controllers\Concerns\StoresSupportTicketAttachments;
use App\Http\Requests\Gym\ReplyMemberSupportCaseRequest as GymReplyMemberSupportCaseRequest;
use App\Http\Requests\MemberPortal\ReplyMemberSupportCaseRequest as MemberReplyMemberSupportCaseRequest;
use App\Http\Requests\MemberPortal\StoreMemberSupportCaseRequest;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Uploads land on the public disk and are served from the app origin, so a
 * file stored as .html or .svg would run script for whoever opens it.
 */
class UploadFileTypeSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BYTES = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function test_owner_cannot_attach_an_html_file_to_a_new_support_ticket(): void
    {
        Storage::fake('public');
        Notification::fake();

        $owner = $this->createOwner();

        $this->actingAs($owner)
            ->post(route('support-tickets.store'), [
                'subject' => 'Report is blank',
                'priority' => 'high',
                'message' => 'See attached.',
                'attachments' => [$this->htmlFile('report.html')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertSame(0, SupportTicket::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_owner_cannot_attach_an_svg_file_to_a_support_ticket_reply(): void
    {
        Storage::fake('public');
        Notification::fake();

        $owner = $this->createOwner();
        $ticket = $this->createTicket($owner);

        $this->actingAs($owner)
            ->post(route('support-tickets.reply', $ticket), [
                'message' => 'Logo attached.',
                'attachments' => [$this->svgFile('logo.svg')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_html_disguised_with_a_txt_name_is_rejected(): void
    {
        Storage::fake('public');
        Notification::fake();

        $owner = $this->createOwner();
        $ticket = $this->createTicket($owner);

        $this->actingAs($owner)
            ->post(route('support-tickets.reply', $ticket), [
                'message' => 'Notes attached.',
                'attachments' => [$this->htmlFile('notes.txt')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_owner_can_still_attach_images_pdfs_and_text_files(): void
    {
        Storage::fake('public');
        Notification::fake();

        $owner = $this->createOwner();
        $ticket = $this->createTicket($owner);

        $this->actingAs($owner)
            ->post(route('support-tickets.reply', $ticket), [
                'message' => 'Screenshots attached.',
                'attachments' => [
                    $this->upload('screen.png', base64_decode(self::PNG_BYTES, true)),
                    $this->upload('invoice.pdf', $this->pdfBytes()),
                    $this->upload('steps.txt', "Open the report page.\nNothing loads.\n"),
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $message = $ticket->messages()->latest('id')->firstOrFail();
        $paths = array_column((array) $message->attachments, 'path');

        $this->assertCount(3, $paths);
        $this->assertStringEndsWith('.png', $paths[0]);
        $this->assertStringEndsWith('.pdf', $paths[1]);
        $this->assertStringEndsWith('.txt', $paths[2]);

        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_software_admin_cannot_attach_an_html_file_to_a_reply(): void
    {
        Storage::fake('public');
        Notification::fake();

        $owner = $this->createOwner();
        $ticket = $this->createTicket($owner);
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.support-tickets.reply', $ticket), [
                'message' => 'Fix details attached.',
                'attachments' => [$this->htmlFile('fix.html')],
            ])
            ->assertSessionHasErrors('attachments.0');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function memberSupportRequests(): array
    {
        return [
            'member portal new case' => [StoreMemberSupportCaseRequest::class],
            'member portal reply' => [MemberReplyMemberSupportCaseRequest::class],
            'gym staff reply' => [GymReplyMemberSupportCaseRequest::class],
        ];
    }

    #[DataProvider('memberSupportRequests')]
    public function test_member_support_requests_reject_script_capable_attachments(string $requestClass): void
    {
        $rule = ['attachments.*' => (new $requestClass)->rules()['attachments.*']];

        foreach ([$this->htmlFile('page.html'), $this->svgFile('icon.svg'), $this->htmlFile('page.htm')] as $file) {
            $this->assertTrue(
                Validator::make(['attachments' => [$file]], $rule)->fails(),
                $requestClass . ' accepted ' . $file->getClientOriginalName()
            );
        }

        $png = $this->upload('photo.png', base64_decode(self::PNG_BYTES, true));
        $this->assertTrue(Validator::make(['attachments' => [$png]], $rule)->passes());
    }

    public function test_attachment_storage_never_keeps_an_html_or_svg_extension(): void
    {
        Storage::fake('public');

        $owner = $this->createOwner();
        $ticket = $this->createTicket($owner);

        $storer = new class
        {
            use StoresSupportTicketAttachments;

            public function store(array $files, SupportTicket $ticket): array
            {
                return $this->storeUploadedAttachments($files, $ticket, 1);
            }
        };

        $stored = $storer->store([
            $this->htmlFile('page.html'),
            $this->svgFile('icon.svg'),
            $this->upload('photo.html', base64_decode(self::PNG_BYTES, true)),
        ], $ticket);

        // Only the real PNG is kept, and it is saved as .png despite its name.
        $this->assertCount(1, $stored);
        $this->assertStringEndsWith('.png', $stored[0]['path']);

        foreach ($stored as $attachment) {
            $this->assertMatchesRegularExpression('/\.(jpe?g|png|gif|webp|pdf|txt|csv|docx?|xlsx?)$/', $attachment['path']);
        }

        foreach (Storage::disk('public')->allFiles() as $path) {
            $this->assertDoesNotMatchRegularExpression('/\.(html?|svg|xml|js)$/i', $path);
        }
    }

    public function test_website_hero_image_is_not_saved_with_the_uploaded_html_extension(): void
    {
        Storage::fake('public');

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
        ]);

        $owner = $this->createWebsiteOwner();

        // A real PNG with markup appended still passes the image rules.
        $polyglot = $this->upload(
            'x.html',
            base64_decode(self::PNG_BYTES, true) . '<script>alert(document.domain)</script>'
        );

        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'draft',
                'template_key' => 'boutique',
                'images' => [
                    'home' => ['hero' => $polyglot],
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('settings.website'));

        $path = (string) data_get($owner->fresh()->gym->fresh()->settings, 'website.images.home.hero.path');

        $this->assertSame("website/{$owner->gym_id}/home-hero.png", $path);
        Storage::disk('public')->assertExists($path);
        Storage::disk('public')->assertMissing("website/{$owner->gym_id}/home-hero.html");
    }

    private function createOwner(): User
    {
        $gym = Gym::factory()->create();

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
    }

    private function createTicket(User $owner): SupportTicket
    {
        $ticket = SupportTicket::create([
            'gym_id' => $owner->gym_id,
            'created_by' => $owner->id,
            'subject' => 'Kiosk setup',
            'priority' => 'normal',
            'status' => 'open',
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Kiosk setup page fails on save.',
            'is_admin_reply' => false,
        ]);

        return $ticket;
    }

    private function createWebsiteOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-website-upload',
            'name' => 'Website Upload Package',
            'description' => 'Website package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
    }

    private function htmlFile(string $name): UploadedFile
    {
        return $this->upload(
            $name,
            "<!DOCTYPE html>\n<html><head><title>x</title></head><body><script>alert(document.cookie)</script></body></html>\n"
        );
    }

    private function svgFile(string $name): UploadedFile
    {
        return $this->upload(
            $name,
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>' . "\n"
        );
    }

    /**
     * A real upload rather than UploadedFile::fake(): fake files report the
     * MIME type of their name, so they cannot show that an upload's type is
     * read from its contents.
     */
    private function upload(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $contents);
        $this->beforeApplicationDestroyed(static fn () => @unlink($path));

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdfBytes(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
            . "2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\n"
            . "trailer << /Root 1 0 R >>\n%%EOF\n";
    }
}
