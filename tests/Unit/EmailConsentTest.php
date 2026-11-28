<?php

namespace Tests\Unit;

use App\Support\EmailConsent;
use Tests\TestCase;

class EmailConsentTest extends TestCase
{
    public function test_it_merges_email_consent_without_removing_existing_preferences(): void
    {
        $preferences = EmailConsent::mergePreferences(
            existing: ['sms_opt_in' => true],
            transactional: true,
            marketing: false,
            source: 'website_checkout',
        );

        $this->assertTrue($preferences['sms_opt_in']);
        $this->assertTrue($preferences['transactional_opt_in']);
        $this->assertFalse($preferences['marketing_opt_in']);
        $this->assertSame('website_checkout', $preferences['email_consent_source']);
        $this->assertNotEmpty($preferences['email_consent_collected_at']);
    }

    public function test_it_leaves_unspecified_marketing_consent_unchanged(): void
    {
        $preferences = EmailConsent::mergePreferences(
            existing: ['marketing_opt_in' => true],
            transactional: true,
            marketing: null,
            source: 'admin_member_create',
        );

        $this->assertTrue($preferences['transactional_opt_in']);
        $this->assertTrue($preferences['marketing_opt_in']);
    }
}
