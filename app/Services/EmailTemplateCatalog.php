<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * Catalog of the email templates that ship with the application, for the
 * Email tab of System Settings. Templates are Blade files owned by a
 * mailable or notification class — the catalog reports what really exists
 * on disk (including real last-modified times) and never invents entries.
 */
class EmailTemplateCatalog
{
    /**
     * @var array<string, array{name: string, type: string, class: class-string, view: string, description: string}>
     */
    public const TEMPLATES = [
        'gym_owner_welcome' => [
            'name' => 'Gym Owner Welcome',
            'type' => 'system',
            'class' => \App\Mail\GymOwnerWelcomeMail::class,
            'view' => 'emails.gym-owner-welcome',
            'description' => 'Sent to a gym owner when their gym account is created.',
        ],
        'gym_node_ready' => [
            'name' => 'Gym Server Ready',
            'type' => 'system',
            'class' => \App\Mail\GymNodeReadyMail::class,
            'view' => 'emails.gym-node-ready',
            'description' => 'Sent to a gym owner once their own server is live: login link, username and the password chosen at signup.',
        ],
        'password_reset' => [
            'name' => 'Password Reset',
            'type' => 'system',
            'class' => \App\Notifications\BrandedResetPasswordNotification::class,
            'view' => 'emails.auth.reset-password-link',
            'description' => 'Sent when a user asks for a password reset link.',
        ],
        'member_credentials' => [
            'name' => 'Member Credentials',
            'type' => 'system',
            'class' => \App\Mail\MemberCredentialsMail::class,
            'view' => 'emails.member-credentials',
            'description' => 'Sends a new member their sign-in details.',
        ],
        'staff_invite' => [
            'name' => 'Staff Invitation',
            'type' => 'system',
            'class' => \App\Mail\StaffInvitation::class,
            'view' => 'emails.staff-invite',
            'description' => 'Invites a staff member to join a gym.',
        ],
        'membership_activated' => [
            'name' => 'Membership Activated',
            'type' => 'transactional',
            'class' => \App\Mail\MembershipActivatedMail::class,
            'view' => 'emails.membership-activated',
            'description' => 'Confirms a membership purchase to the member.',
        ],
        'kiosk_registration_otp' => [
            'name' => 'Kiosk Verification Code',
            'type' => 'transactional',
            'class' => \App\Mail\KioskRegistrationOtpMail::class,
            'view' => 'emails.kiosk-registration-otp',
            'description' => 'One-time code for kiosk sign-ups.',
        ],
        'kiosk_registration_email_verification' => [
            'name' => 'Kiosk Email Verification',
            'type' => 'transactional',
            'class' => \App\Mail\KioskRegistrationEmailVerificationMail::class,
            'view' => 'emails.kiosk-registration-email-verification',
            'description' => 'Link a member taps to prove their email while signing up at a kiosk.',
        ],
        'kiosk_member_pin' => [
            'name' => 'Kiosk Member PIN',
            'type' => 'transactional',
            'class' => \App\Mail\KioskMemberPinMail::class,
            'view' => 'emails.kiosk-member-pin',
            'description' => 'Sends a member their kiosk PIN.',
        ],
        'member_manual_message' => [
            'name' => 'Manual Member Message',
            'type' => 'custom',
            'class' => \App\Mail\MemberManualEmailMail::class,
            'view' => 'emails.member-manual-message',
            'description' => 'Free-form message written by gym staff to a member.',
        ],
        'reach_marketing' => [
            'name' => 'Reach Marketing Email',
            'type' => 'marketing',
            'class' => \App\Mail\ReachCampaignMail::class,
            'view' => 'emails.reach.raw',
            'description' => 'Wrapper for Reach campaign and automation emails designed in the Reach editor.',
        ],
        'enquiry_acknowledgement' => [
            'name' => 'Enquiry Acknowledgement',
            'type' => 'transactional',
            'class' => \App\Mail\EnquiryAcknowledgementMail::class,
            'view' => 'emails.enquiry-acknowledgement',
            'description' => 'Confirms to a website visitor that their contact form message arrived.',
        ],
        'enquiry_reply' => [
            'name' => 'Enquiry Reply',
            'type' => 'transactional',
            'class' => \App\Mail\EnquiryReplyMail::class,
            'view' => 'emails.enquiry-reply',
            'description' => 'Sends an admin answer back to whoever used the contact form.',
        ],
        'cluster_heartbeat_alert' => [
            'name' => 'Node Heartbeat Alert',
            'type' => 'system',
            'class' => \App\Mail\ClusterNodeHeartbeatAlertMail::class,
            'view' => 'emails.cluster.node-heartbeat-alert',
            'description' => 'Warns administrators when a server node stops responding.',
        ],
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $templates = [];
        foreach (self::TEMPLATES as $key => $meta) {
            $path = $this->viewPath($meta['view']);
            $exists = $path !== null;

            $templates[] = [
                'key' => $key,
                'name' => $meta['name'],
                'type' => $meta['type'],
                'status' => $exists ? 'active' : 'missing',
                'updatedAt' => $exists ? date(DATE_ATOM, File::lastModified($path)) : null,
            ];
        }

        return $templates;
    }

    /**
     * Full detail of one template, including its Blade source (read-only).
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $key): ?array
    {
        $meta = self::TEMPLATES[$key] ?? null;
        if ($meta === null) {
            return null;
        }

        $path = $this->viewPath($meta['view']);
        $source = null;
        if ($path !== null) {
            try {
                $source = File::get($path);
            } catch (\Throwable) {
                $source = null;
            }
        }

        return [
            'key' => $key,
            'name' => $meta['name'],
            'type' => $meta['type'],
            'description' => $meta['description'],
            'class' => $meta['class'],
            'view' => $meta['view'],
            'file' => $path !== null ? str_replace('\\', '/', substr($path, strlen(base_path()) + 1)) : null,
            'updatedAt' => $path !== null ? date(DATE_ATOM, File::lastModified($path)) : null,
            'source' => $source,
        ];
    }

    private function viewPath(string $view): ?string
    {
        $relative = str_replace('.', DIRECTORY_SEPARATOR, $view).'.blade.php';
        $path = resource_path('views'.DIRECTORY_SEPARATOR.$relative);

        return File::exists($path) ? $path : null;
    }
}
