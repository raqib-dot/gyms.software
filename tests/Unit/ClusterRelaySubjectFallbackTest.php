<?php

namespace Tests\Unit;

use App\Http\Controllers\Internal\ClusterMailRelayController;
use App\Mail\Transport\ClusterRelayTransport;
use App\Services\EmailNotificationSettingsService;
use App\Services\EmailRecipientComplianceService;
use App\Services\InlineEmailImageService;
use App\Services\MailHistoryService;
use App\Services\MailcowProvisioningService;
use App\Services\ServerConnector;
use Illuminate\Mail\MailManager;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ClusterRelaySubjectFallbackTest extends TestCase
{
    #[Test]
    public function transport_uses_from_name_when_the_original_message_subject_is_blank(): void
    {
        $transport = new ClusterRelayTransport($this->createMock(ServerConnector::class));
        $method = new ReflectionMethod(ClusterRelayTransport::class, 'resolveStructuredSubject');
        $method->setAccessible(true);

        $email = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->html('<p>Hello</p>');

        /** @var string $subject */
        $subject = $method->invoke($transport, $email);

        $this->assertSame('Update from i4i Gym', $subject);
    }

    #[Test]
    public function controller_builds_a_fallback_subject_from_structured_from_name(): void
    {
        $controller = new ClusterMailRelayController(
            $this->createMock(MailManager::class),
            $this->createMock(MailHistoryService::class),
            $this->createMock(InlineEmailImageService::class),
            $this->createMock(EmailRecipientComplianceService::class),
            $this->createMock(MailcowProvisioningService::class),
            $this->createMock(EmailNotificationSettingsService::class),
        );

        $method = new ReflectionMethod(ClusterMailRelayController::class, 'buildStructuredEmail');
        $method->setAccessible(true);

        /** @var Email $email */
        $email = $method->invoke($controller, [
            'envelope' => [
                'sender' => 'noreply@example.com',
                'recipients' => ['owner@example.com'],
            ],
            'message' => [
                'subject' => '',
                'from' => [
                    [
                        'email' => 'noreply@example.com',
                        'name' => 'i4i Gym',
                    ],
                ],
                'html_body' => '<p>Hello</p>',
            ],
        ]);

        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Update from i4i Gym', $email->getSubject());
    }

    #[Test]
    public function controller_falls_back_to_the_envelope_sender_when_structured_from_name_is_missing(): void
    {
        $controller = new ClusterMailRelayController(
            $this->createMock(MailManager::class),
            $this->createMock(MailHistoryService::class),
            $this->createMock(InlineEmailImageService::class),
            $this->createMock(EmailRecipientComplianceService::class),
            $this->createMock(MailcowProvisioningService::class),
            $this->createMock(EmailNotificationSettingsService::class),
        );

        $method = new ReflectionMethod(ClusterMailRelayController::class, 'buildStructuredEmail');
        $method->setAccessible(true);

        /** @var Email $email */
        $email = $method->invoke($controller, [
            'envelope' => [
                'sender' => 'noreply@gyms.software',
                'recipients' => ['owner@example.com'],
            ],
            'message' => [
                'subject' => '',
                'html_body' => '<p>Hello</p>',
            ],
        ]);

        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Update from noreply', $email->getSubject());
    }

    #[Test]
    public function transport_uses_the_stamped_relay_subject_header_before_falling_back_to_from_name(): void
    {
        $transport = new ClusterRelayTransport($this->createMock(ServerConnector::class));
        $method = new ReflectionMethod(ClusterRelayTransport::class, 'resolveStructuredSubject');
        $method->setAccessible(true);

        $email = (new Email())
            ->from(new Address('noreply@example.com', 'i4i Gym'))
            ->html('<p>Hello</p>');

        $email->getHeaders()->addTextHeader('X-Gym-Software-Relay-Subject', 'Re: hi are you a real gym');

        /** @var string $subject */
        $subject = $method->invoke($transport, $email);

        $this->assertSame('Re: hi are you a real gym', $subject);
    }
}
