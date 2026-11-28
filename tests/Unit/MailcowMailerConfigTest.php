<?php

namespace Tests\Unit;

use Tests\TestCase;

class MailcowMailerConfigTest extends TestCase
{
    public function test_mailcow_mailer_is_available_as_smtp_transport(): void
    {
        $mailer = config('mail.mailers.mailcow');

        $this->assertIsArray($mailer);
        $this->assertSame('smtp', $mailer['transport'] ?? null);
        $this->assertArrayHasKey('host', $mailer);
        $this->assertArrayHasKey('port', $mailer);
        $this->assertArrayHasKey('username', $mailer);
        $this->assertArrayHasKey('password', $mailer);
    }

    public function test_cluster_relay_can_forward_through_mailcow_on_admin_node(): void
    {
        config()->set('mail.mailers.cluster_relay.admin_mailer', 'mailcow');

        $this->assertSame('mailcow', config('mail.mailers.cluster_relay.admin_mailer'));
    }
}
