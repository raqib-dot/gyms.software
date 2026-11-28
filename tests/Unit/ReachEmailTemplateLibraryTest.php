<?php

namespace Tests\Unit;

use App\Services\ReachEmailTemplateLibrary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ReachEmailTemplateLibraryTest extends TestCase
{
    #[Test]
    public function original_invitation_detection_accepts_both_line_endings_but_rejects_custom_content(): void
    {
        foreach (['gym-invitation-original.html', 'gym-invitation-blue-logo.html', 'gym-invitation-light-logo.html', 'gym-invitation-premium.html', 'gym-invitation-vip.html'] as $fixture) {
            $original = file_get_contents(__DIR__.'/../Fixtures/email/'.$fixture);
            $unix = str_replace("\r\n", "\n", $original);

            $this->assertTrue(ReachEmailTemplateLibrary::isOriginalGymInvitationHtml($unix));
            $this->assertTrue(ReachEmailTemplateLibrary::isOriginalGymInvitationHtml(str_replace("\n", "\r\n", $unix)));
            $this->assertFalse(ReachEmailTemplateLibrary::isOriginalGymInvitationHtml(str_replace('Create your account', 'Join us', $original)));
        }
        $this->assertFalse(ReachEmailTemplateLibrary::isOriginalGymInvitationHtml(ReachEmailTemplateLibrary::gymInvitationTemplate()['html']));
    }

    #[Test]
    public function fallback_subject_for_template_prefers_the_default_definition_subject(): void
    {
        $subject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate(
            gymId: 123,
            name: 'Membership - Ended',
        );

        $this->assertSame('Your membership ended on {{membership_end_date}}', $subject);
    }

    #[Test]
    public function fallback_subject_for_template_returns_the_template_name_for_unknown_templates(): void
    {
        $subject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate(
            gymId: 123,
            name: 'Custom follow-up',
        );

        $this->assertSame('Custom follow-up', $subject);
    }

    #[Test]
    public function fallback_subject_for_platform_owner_templates_uses_the_default_definition_subject(): void
    {
        $subject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate(
            gymId: null,
            name: 'Automation - Signup form link',
        );

        $this->assertSame('Action required: complete your {{gym_name}} setup', $subject);
    }
}
