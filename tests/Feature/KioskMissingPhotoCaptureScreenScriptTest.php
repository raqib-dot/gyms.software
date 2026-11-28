<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskMissingPhotoCaptureScreenScriptTest extends TestCase
{
    private function kioskSource(): string
    {
        $source = file_get_contents(resource_path('js/kiosk/index.tsx'));

        $this->assertIsString($source);

        return $source;
    }

    #[Test]
    public function check_in_kiosk_contains_missing_photo_capture_flow_hooks(): void
    {
        $source = $this->kioskSource();

        // A member without a profile photo is diverted into a capture step that
        // first proves who they are, so a stranger cannot attach their face to
        // someone else's account.
        $this->assertStringContainsString("'/check-in/member-profile-photo'", $source);
        $this->assertStringContainsString('email_chars', $source);
        $this->assertStringContainsString('phone_last4', $source);
        $this->assertStringContainsString('playPhotoRequired', $source);

        // The step must not strand a half-finished capture on screen.
        $this->assertStringContainsString('KioskIdleWarning', $source);
    }

    #[Test]
    public function successful_check_in_queues_audit_photo_without_blocking_success_screen(): void
    {
        $source = $this->kioskSource();

        $this->assertStringContainsString(
            'const queueCheckInAuditPhoto = (payload: KioskPayload, data: AnyRecord | null): void =>',
            $source
        );

        // Fire and forget: the audit photo must never hold up — or fail — a
        // check-in that already succeeded.
        $this->assertStringContainsString('void captureCheckInAuditPhoto(payload, checkInId).catch(', $source);
        $this->assertStringNotContainsString('await captureCheckInAuditPhoto(', $source);

        // Queued from every check-in path that produces a check-in id.
        $this->assertGreaterThanOrEqual(
            3,
            substr_count($source, 'queueCheckInAuditPhoto(payload, data);')
        );
    }
}
