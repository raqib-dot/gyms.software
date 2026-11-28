<?php

namespace Tests\Feature;

use App\Mail\KioskRegistrationOtpMail;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminMailHistoryTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function software_admin_can_view_mail_history_and_otp_email_is_logged(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();

        Mail::to('member.otp@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '123456',
            expiresInMinutes: 10,
        ));

        $this->assertDatabaseHas('email_logs', [
            'recipient_email' => 'member.otp@example.com',
            'email_type' => EmailLog::TYPE_OTP,
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'source_class' => KioskRegistrationOtpMail::class,
            'status' => EmailLog::STATUS_SENT,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.mail-history.index'));
        $response->assertOk();
        $response->assertSee('Email History');
        $response->assertSee('admin-mail-history-root');
        $response->assertSee('member.otp@example.com');
    }

    #[Test]
    public function data_endpoint_returns_filtered_payload_with_stats_and_rows(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create(['name' => 'Payload Gym']);

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'recipient_email' => 'sent@example.com',
            'recipient_name' => 'Sent Member',
            'sender_email' => 'no-reply@gyms.software',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'source_class' => 'App\\Mail\\ExampleMail',
            'subject' => 'Your membership receipt',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subMinutes(5),
        ]);

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'recipient_email' => 'failed@example.com',
            'email_type' => EmailLog::TYPE_OTP,
            'source_type' => EmailLog::SOURCE_MAILABLE,
            'subject' => 'Your login OTP code',
            'status' => EmailLog::STATUS_FAILED,
            'error_message' => 'SMTP connection refused',
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.mail-history.data'));

        $response->assertOk();
        $response->assertJsonPath('stats.total', 2);
        $response->assertJsonPath('stats.sent', 1);
        $response->assertJsonPath('stats.failed', 1);
        $response->assertJsonPath('stats.otp', 1);
        $response->assertJsonPath('stats.transactional', 1);
        $response->assertJsonPath('pagination.total', 2);
        $response->assertJsonPath('sort.key', 'when');
        $response->assertJsonPath('sort.dir', 'desc');

        // Failed filter narrows both rows and stats.
        $filtered = $this->actingAs($admin)->getJson(route('admin.mail-history.data', ['status' => EmailLog::STATUS_FAILED]));

        $filtered->assertOk();
        $filtered->assertJsonPath('stats.total', 1);
        $filtered->assertJsonPath('logs.0.recipientEmail', 'failed@example.com');
        $filtered->assertJsonPath('logs.0.statusLabel', 'Failed');
        $filtered->assertJsonPath('logs.0.errorMessage', 'SMTP connection refused');
        $filtered->assertJsonPath('filters.status', EmailLog::STATUS_FAILED);

        // Sorting by recipient ascending puts failed@ first.
        $sorted = $this->actingAs($admin)->getJson(route('admin.mail-history.data', ['sort' => 'recipient', 'dir' => 'asc']));

        $sorted->assertOk();
        $sorted->assertJsonPath('logs.0.recipientEmail', 'failed@example.com');
        $sorted->assertJsonPath('logs.1.recipientEmail', 'sent@example.com');
        $sorted->assertJsonPath('sort.key', 'recipient');
        $sorted->assertJsonPath('sort.dir', 'asc');
    }

    #[Test]
    public function export_streams_filtered_rows_as_csv(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        EmailLog::query()->create([
            'recipient_email' => 'csv-sent@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'CSV sent email',
            'status' => EmailLog::STATUS_SENT,
        ]);
        EmailLog::query()->create([
            'recipient_email' => 'csv-failed@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'CSV failed email',
            'status' => EmailLog::STATUS_FAILED,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.mail-history.export', ['status' => EmailLog::STATUS_FAILED]));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('csv-failed@example.com', $csv);
        $this->assertStringNotContainsString('csv-sent@example.com', $csv);
    }

    #[Test]
    public function non_software_admin_cannot_access_mail_history_data_or_export(): void
    {
        $owner = User::factory()->gymOwner()->create();

        $this->actingAs($owner)->getJson(route('admin.mail-history.data'))->assertForbidden();
        $this->actingAs($owner)->get(route('admin.mail-history.export'))->assertForbidden();
    }

    #[Test]
    public function opening_mail_history_prunes_logs_older_than_thirty_days(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();

        $old = EmailLog::query()->create([
            'recipient_email' => 'old@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Old email',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subDays(45),
        ]);
        $old->forceFill([
            'created_at' => now()->subDays(45),
            'updated_at' => now()->subDays(45),
        ])->saveQuietly();

        $recent = EmailLog::query()->create([
            'recipient_email' => 'recent@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Recent email',
            'status' => EmailLog::STATUS_SENT,
            'sent_at' => now()->subDays(5),
        ]);
        $recent->forceFill([
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ])->saveQuietly();

        $this->actingAs($admin)
            ->get(route('admin.mail-history.index'))
            ->assertOk();

        $this->assertDatabaseMissing('email_logs', ['id' => $old->id]);
        $this->assertDatabaseHas('email_logs', ['id' => $recent->id]);
    }

    #[Test]
    public function software_admin_can_resend_a_logged_email_to_its_recipient(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        app(MailManager::class)->forgetMailers();

        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();

        Mail::to('resend.me@example.com')->send(new KioskRegistrationOtpMail(
            gym: $gym,
            otpCode: '654321',
            expiresInMinutes: 10,
        ));

        $original = EmailLog::query()->where('recipient_email', 'resend.me@example.com')->sole();
        $this->assertNotNull($original->email_log_content_id);
        $this->assertStringContainsString('654321', (string) $original->content->rawMime());

        $response = $this->actingAs($admin)
            ->postJson(route('admin.mail-history.resend', ['log' => $original->id]));

        $response->assertOk()->assertJson(['success' => true]);

        $transport = app(MailManager::class)->mailer('array')->getSymfonyTransport();
        $messages = $transport->messages();
        $this->assertCount(2, $messages);

        $resent = $messages[1];
        $this->assertSame(['resend.me@example.com'], array_map(
            static fn ($address) => $address->getAddress(),
            $resent->getEnvelope()->getRecipients(),
        ));
        $this->assertStringContainsString('654321', $resent->toString());
        $this->assertNotSame(
            $this->headerValue($messages[0]->toString(), 'Message-ID'),
            $this->headerValue($resent->toString(), 'Message-ID'),
        );

        $this->assertDatabaseHas('email_logs', [
            'resent_from_id' => $original->id,
            'recipient_email' => 'resend.me@example.com',
            'status' => EmailLog::STATUS_SENT,
            'email_log_content_id' => $original->email_log_content_id,
        ]);
    }

    #[Test]
    public function resend_is_refused_when_the_full_message_was_not_stored(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create();
        $log = EmailLog::query()->create([
            'recipient_email' => 'old@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Sent before resend existed',
            'status' => EmailLog::STATUS_SENT,
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.mail-history.resend', ['log' => $log->id]))
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertSame(1, EmailLog::query()->count());
    }

    #[Test]
    public function non_admins_cannot_resend_email(): void
    {
        config()->set('cluster.node_role', 'admin');

        $user = User::factory()->create();
        $log = EmailLog::query()->create([
            'recipient_email' => 'someone@example.com',
            'email_type' => EmailLog::TYPE_TRANSACTIONAL,
            'subject' => 'Hello',
            'status' => EmailLog::STATUS_SENT,
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.mail-history.resend', ['log' => $log->id]))
            ->assertForbidden();
    }

    private function headerValue(string $rawMime, string $header): ?string
    {
        return preg_match('/^'.preg_quote($header, '/').':\s*(.+)$/mi', $rawMime, $matches) ? trim($matches[1]) : null;
    }
}
