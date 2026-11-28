<?php

namespace Tests\Unit;

use App\Support\ReachMailWorkspacePayload;
use PHPUnit\Framework\TestCase;

class ReachMailWorkspacePayloadTest extends TestCase
{
    public function test_mail_payload_preserves_existing_routes_and_compose_settings(): void
    {
        $payload = ReachMailWorkspacePayload::make([
            'mode' => 'compose',
            'scope' => 'admin',
            'csrfToken' => 'csrf-token',
            'conversationPayload' => [
                'routes' => [
                    'index' => '/admin/reach/conversations',
                    'show' => '/admin/reach/conversations/__CONVERSATION__',
                ],
                'conversations' => [
                    ['id' => 'conversation-uuid', 'subject' => 'Kiosk PIN'],
                ],
            ],
            'compose' => [
                'routes' => [
                    'send' => '/admin/reach/send-email',
                    'search' => '/admin/reach/send-email/users/search',
                    'templates' => '/admin/reach/templates',
                ],
                'templates' => [
                    [
                        'uuid' => 'welcome-template',
                        'name' => 'Welcome',
                        'subject' => 'Hello',
                        'html' => '<p>Hi Team</p>',
                    ],
                ],
                'old' => [
                    'subject' => 'Draft subject',
                    'body' => 'Draft body',
                    'recipientIds' => [7],
                ],
                'settings' => [
                    'fromEmail' => 'hello@gyms.software',
                    'replyToEmail' => 'reply@gyms.software',
                ],
            ],
        ]);

        $this->assertSame('compose', $payload['mode']);
        $this->assertSame('admin', $payload['scope']);
        $this->assertSame('csrf-token', $payload['csrfToken']);
        $this->assertSame('/admin/reach/conversations', $payload['routes']['conversations']);
        $this->assertSame('/admin/reach/send-email', $payload['routes']['compose']);
        $this->assertSame('/admin/reach/send-email', $payload['compose']['routes']['send']);
        $this->assertSame('/admin/reach/send-email/users/search', $payload['compose']['routes']['search']);
        $this->assertSame('/admin/reach/templates', $payload['compose']['routes']['templates']);
        $this->assertSame('Welcome', $payload['compose']['templates'][0]['name']);
        $this->assertSame('welcome-template', $payload['compose']['templates'][0]['id']);
        $this->assertSame('Hi Team', $payload['compose']['templates'][0]['body']);
        $this->assertSame('Draft subject', $payload['compose']['old']['subject']);
        $this->assertSame('Draft body', $payload['compose']['old']['body']);
        $this->assertSame([7], $payload['compose']['old']['recipientIds']);
        $this->assertSame('hello@gyms.software', $payload['compose']['settings']['fromEmail']);
        $this->assertSame('reply@gyms.software', $payload['compose']['settings']['replyToEmail']);
        $this->assertSame('conversation-uuid', $payload['conversation']['conversations'][0]['id']);
    }

    public function test_gym_owner_workspace_defaults_to_owner_reach_api_routes(): void
    {
        $payload = ReachMailWorkspacePayload::make([
            'mode' => 'inbox',
            'scope' => 'gym',
            'conversationPayload' => [
                'scope' => 'gym',
                'folder' => 'inbox',
            ],
        ]);

        $this->assertSame('/api/reach/conversations', $payload['api']['conversations']);
        $this->assertSame('/api/reach/conversation-folders', $payload['api']['folders']);
        $this->assertSame('/api/reach/conversations/send', $payload['api']['send']);
        $this->assertSame('/api/reach/conversations/drafts', $payload['api']['drafts']);
    }
}
