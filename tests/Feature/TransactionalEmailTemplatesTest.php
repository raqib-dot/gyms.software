<?php

namespace Tests\Feature;

use App\Mail\GymScheduledReportMail;
use App\Models\Gym;
use App\Models\SupportTicket;
use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionalEmailTemplatesTest extends TestCase
{
    #[DataProvider('transactionalTemplates')]
    public function test_transactional_template_renders_its_content_inside_the_shared_design(string $view, array $expected): void
    {
        config()->set('app.name', 'Gyms Software');
        config()->set('app.url', 'https://gyms.software');

        $html = view('emails.'.$view, $this->viewData())->render();

        $this->assertSame(1, substr_count($html, '<!DOCTYPE html>'));
        $this->assertStringContainsString('max-width:640px', $html);
        $this->assertStringContainsString('bgcolor="#10233f"', $html);
        $this->assertStringNotContainsString('linear-gradient', $html);

        foreach ($expected as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public static function transactionalTemplates(): array
    {
        return [
            'server ready' => ['gym-node-ready', ['Iron &amp; Oak is live', 'ChosenAtSignup123!', 'https://iron.example.test/member/login']],
            'owner OTP' => ['gym-owner-registration-otp', ['Confirm your email to continue', '123456', 'expires in 10 minutes']],
            'owner welcome' => ['gym-owner-welcome', ['Congratulations Sam.', '14-day trial', 'onboarding wizard']],
            'member PIN' => ['kiosk-member-pin', ['7391', '<svg data-test="qr"></svg>', 'saved or printed']],
            'confirmation' => ['kiosk-registration-email-confirmation', ['href="https://iron.example.test/confirm"', 'expires in 7 days']],
            'verification' => ['kiosk-registration-email-verification', ['href="https://iron.example.test/verify"', 'works for 10 minutes']],
            'kiosk OTP' => ['kiosk-registration-otp', ['123456', 'expires in 10 minutes']],
            'payment failure' => ['kiosk-registration-payment-failed', ['Bank connection declined', 'href="https://iron.example.test/retry"', 'member@example.test']],
            'credentials' => ['member-credentials', ['Temporary password:', 'Temporary123!', '7391', '<svg data-test="qr"></svg>', 'href="https://iron.example.test/gym/login"']],
            'manual message' => ['member-manual-message', ['First &lt;b&gt;line&lt;/b&gt;<br', 'Second &amp; last line']],
            'case created' => ['member-support-case-created', ['#42 — Account help', 'Open Member Support Inbox', 'Our &lt;b&gt;reply&lt;/b&gt;']],
            'case replied' => ['member-support-case-replied', ['Support update', 'Our &lt;b&gt;reply&lt;/b&gt;', 'href="https://iron.example.test/support/42"']],
            'case status' => ['member-support-case-status-changed', ['Your case is being reviewed.', 'Current status: In progress']],
            'external reply' => ['member-support-external-reply', ['You have a reply from Iron &amp; Oak', 'Our &lt;b&gt;reply&lt;/b&gt;', 'reply to this email']],
            'membership' => ['membership-activated', ['Your membership is now active', 'Growth package', '2026-10-15', 'href="https://gyms.software/billing"']],
            'staff invitation' => ['staff-invite', ['You\'re invited to join Iron &amp; Oak', 'Receptionist', 'href="https://iron.example.test/accept"']],
            'platform support' => ['support-ticket-replied', ['You have a new support reply', 'Priority: High', 'Our &lt;b&gt;reply&lt;/b&gt;']],
            'password reset' => ['auth.reset-password-link', ['your Iron &amp; Oak account', 'href="https://iron.example.test/reset"', '30 minutes']],
            'gym report' => ['reports.gym-scheduled-report', ['Weekly overview', '1 Sep 2026', '30 Sep 2026', 'Attendance for Iron &amp; Oak', 'href="https://iron.example.test/reports"']],
            'platform report' => ['reports.scheduled-report', ['Weekly overview', 'Active gyms', '1,250', '+12%', 'href="https://iron.example.test/reports"']],
            'hosting alert' => ['cluster.gym-hosting-alert', ['Gyms not billed on node London', 'host record differs', 'php artisan cluster:audit-gym-hosting']],
            'migration summary' => ['cluster.legacy-tenant-migration-summary', ['Legacy Tenant Migration Summary', 'Iron &amp; Oak', 'Migrated successfully']],
            'heartbeat alert' => ['cluster.node-heartbeat-alert', ['[ALERT] Cluster Node Heartbeat', 'London', 'considered unreachable']],
        ];
    }

    public function test_optional_credentials_and_retry_links_remain_conditional(): void
    {
        $data = $this->viewData();
        $data['pinCode'] = '';
        $data['signInQrSvg'] = '';
        $html = view('emails.member-credentials', $data)->render();

        $this->assertStringNotContainsString('Member PIN:', $html);
        $this->assertStringNotContainsString('data-test="qr"', $html);
        $this->assertStringNotContainsString('You can also use your PIN', $html);

        $data['retryUrl'] = '';
        $html = view('emails.kiosk-registration-payment-failed', $data)->render();
        $this->assertStringNotContainsString('Continue registration', $html);

        $data['password'] = null;
        $html = view('emails.gym-node-ready', $data)->render();
        $this->assertStringContainsString('the one you chose at signup', $html);
        $this->assertStringContainsString('https://iron.example.test/forgot-password?surface=gym', $html);
        $this->assertStringNotContainsString('ChosenAtSignup123!', $html);
    }

    public function test_admin_activation_and_recovery_keep_their_specific_content(): void
    {
        $data = $this->viewData();
        $data['recipientType'] = 'admin';
        $html = view('emails.membership-activated', $data)->render();

        $this->assertStringContainsString('Membership activation confirmed', $html);
        $this->assertStringContainsString('owner@example.test', $html);
        $this->assertStringContainsString('Activated at:', $html);
        $this->assertStringNotContainsString('You can now access your dashboard', $html);

        $data['alertType'] = 'recovery';
        $html = view('emails.cluster.node-heartbeat-alert', $data)->render();
        $this->assertStringContainsString('[RECOVERY] Cluster Node Heartbeat', $html);
        $this->assertStringContainsString('Reminder emails are now stopped.', $html);
        $this->assertStringNotContainsString('considered unreachable', $html);
    }

    public function test_gym_report_delivery_uses_its_gym_brand_and_preserves_the_csv(): void
    {
        $gym = (new Gym)->forceFill(['id' => 7, 'name' => 'Iron & Oak', 'slug' => 'iron']);
        $mail = new GymScheduledReportMail(
            scheduleName: 'Weekly overview', gymName: $gym->name, reportTitle: 'Attendance',
            cadence: 'Weekly', periodFrom: '2026-09-01', periodTo: '2026-09-30',
            reportUrl: 'https://iron.example.test/reports', csv: "Day,Visits\nMonday,40",
            csvFilename: 'attendance.csv', gym: $gym,
        );
        $mailer = new Mailer('report-presentation', app('view'), new ArrayTransport, new Dispatcher);
        $email = $mail->from('gym@example.test')->to('owner@example.test')->send($mailer)
            ->getSymfonySentMessage()->getOriginalMessage();

        $this->assertStringContainsString('Iron &amp; Oak</span>', $email->getHtmlBody());
        $this->assertStringNotContainsString('All-in-one gym management software.', $email->getHtmlBody());
        $this->assertCount(1, $email->getAttachments());
        $this->assertSame('attendance.csv', $email->getAttachments()[0]->getFilename());
        $this->assertSame("Day,Visits\nMonday,40", $email->getAttachments()[0]->getBody());
    }

    private function viewData(): array
    {
        $gym = (new Gym)->forceFill(['id' => 7, 'name' => 'Iron & Oak']);
        $ticket = (new SupportTicket)->forceFill([
            'id' => 42,
            'subject' => 'Account help',
            'category' => 'account',
            'status' => 'in_progress',
            'priority' => 'high',
        ])->setRelation('gym', $gym);

        return [
            'emailBrand' => [
                'name' => 'Iron & Oak',
                'homeUrl' => 'https://iron.example.test',
                'logoUrl' => null,
                'logoPath' => null,
                'logoOnWhite' => true,
                'platform' => false,
            ],
            'gym' => $gym,
            'gymName' => $gym->name,
            'owner' => (object) ['first_name' => 'Sam', 'name' => 'Sam Owner', 'email' => 'owner@example.test'],
            'member' => (object) ['first_name' => 'Alex', 'email' => 'member@example.test', 'member_number' => 'M-123'],
            'invitation' => (object) ['first_name' => 'Alex', 'email' => 'staff@example.test', 'role' => 'receptionist'],
            'ticket' => $ticket,
            'supportMessage' => (object) ['body' => 'Our <b>reply</b>'],
            'title' => 'Support update',
            'statusMessage' => 'Your case is being reviewed.',
            'subjectLine' => 'A message from the gym',
            'messageBody' => "First <b>line</b>\nSecond & last line",
            'platformName' => 'Gyms Software',
            'loginUrl' => 'https://iron.example.test/gym/login',
            'nodeCity' => 'London',
            'password' => 'ChosenAtSignup123!',
            'tempPassword' => 'Temporary123!',
            'otpCode' => '123456',
            'pinCode' => '7391',
            'signInQrSvg' => '<svg data-test="qr"></svg>',
            'expiresInMinutes' => 10,
            'expiresInDays' => 7,
            'expiryMinutes' => 30,
            'expiresAt' => now()->addMinutes(30),
            'confirmationUrl' => 'https://iron.example.test/confirm',
            'verificationUrl' => 'https://iron.example.test/verify',
            'retryUrl' => 'https://iron.example.test/retry',
            'ticketUrl' => 'https://iron.example.test/support/42',
            'resetUrl' => 'https://iron.example.test/reset',
            'acceptUrl' => 'https://iron.example.test/accept',
            'recipientEmail' => 'member@example.test',
            'reason' => 'Bank connection declined',
            'details' => [
                'package_name' => 'Growth package',
                'trial_days' => 14,
                'trial_ends_at' => '2026-10-15',
                'dashboard_url' => 'https://gyms.software/dashboard',
                'billing_url' => 'https://gyms.software/billing',
                'activated_at' => '2026-10-01 09:00',
            ],
            'scheduleName' => 'Weekly overview',
            'reportTitle' => 'Attendance',
            'cadence' => 'Weekly',
            'periodFrom' => '2026-09-01',
            'periodTo' => '2026-09-30',
            'reportUrl' => 'https://iron.example.test/reports',
            'kpis' => [['label' => 'Active gyms', 'value' => 1250, 'trendPct' => 12, 'direction' => 'up']],
            'rowCount' => 4,
            'filterSummary' => 'Active gyms',
            'node' => (object) [
                'name' => 'London', 'uuid' => 'node-1', 'url' => 'https://node.example.test',
                'region' => 'London', 'health_status' => 'unhealthy', 'last_heartbeat_at' => now()->subMinutes(5),
            ],
            'gyms' => [['name' => 'Iron & Oak', 'uuid' => 'gym-7', 'problem' => 'host record differs', 'since' => '2026-09-30']],
            'totalCandidates' => 1,
            'migratedCount' => 1,
            'failedCount' => 0,
            'rows' => [['gym_id' => 7, 'gym_name' => 'Iron & Oak', 'target_node' => 'London', 'status' => 'success', 'message' => 'Migrated successfully']],
            'alertType' => 'initial',
            'startedAt' => now()->subMinutes(10),
            'detectedAt' => now(),
        ];
    }
}
