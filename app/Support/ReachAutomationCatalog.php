<?php

namespace App\Support;

use App\Models\EmailLog;

/**
 * The automations a gym can switch on, and what each one is called.
 *
 * The Automations page and the Email Templates page both need this list — one
 * to draw the switches, the other to say which automation a template is wired
 * to — so the keys and titles live in one place.
 */
final class ReachAutomationCatalog
{
    /**
     * @return array<string, array{title: string, description: string, trigger: string}>
     */
    public static function gymDefinitions(): array
    {
        return [
            'welcome_new_member' => [
                'title' => 'Welcome new member',
                'description' => 'Send when a new member is created / activated.',
                'trigger' => 'New member signup',
            ],
            'membership_renewal' => [
                'title' => 'Membership renewal notification',
                'description' => 'Send when a membership renews successfully (payment succeeded).',
                'trigger' => 'Payment succeeded',
            ],
            'membership_expiring' => [
                'title' => 'Membership expiring soon',
                'description' => 'Send when a membership is close to its end date.',
                'trigger' => 'Membership expiring',
            ],
            'membership_ended' => [
                'title' => 'Membership ended',
                'description' => 'Send when a membership ends or is cancelled/expired.',
                'trigger' => 'Membership ended',
            ],
            EmailLog::TYPE_STAFF_INVITE => [
                'title' => 'Staff invitation',
                'trigger' => 'Staff invite',
                'description' => 'Send when you invite a staff member from Settings → Staff.',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function gymTitles(): array
    {
        return array_map(
            static fn (array $definition) => (string) $definition['title'],
            self::gymDefinitions()
        );
    }
}
