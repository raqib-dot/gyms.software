<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\ReachEmailCampaign;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class ReachEmailPersonalization
{
    /**
     * Render personalization tokens inside HTML.
     *
     * Supported token syntaxes:
     * - {{token_name}}
     * - [[token_name]]
     */
    public static function renderHtml(string $html, array $tokens): string
    {
        $replacements = self::buildReplacementMap($tokens, escapeHtml: true);
        return strtr($html, $replacements);
    }

    /**
     * Render tokens inside plain text (e.g. email subject).
     */
    public static function renderText(string $text, array $tokens): string
    {
        $replacements = self::buildReplacementMap($tokens, escapeHtml: false);
        return strtr($text, $replacements);
    }

    /**
     * Render a subject line and guarantee a non-empty fallback.
     */
    public static function renderSubject(
        ?string $subject,
        array $tokens,
        ?string $fallback = null,
        string $default = 'Gym notification'
    ): string {
        $resolvedSubject = trim(self::renderText((string) ($subject ?? ''), $tokens));
        if ($resolvedSubject !== '') {
            return $resolvedSubject;
        }

        $resolvedFallback = trim(self::renderText((string) ($fallback ?? ''), $tokens));
        if ($resolvedFallback !== '') {
            return $resolvedFallback;
        }

        $default = trim($default);

        return $default !== '' ? $default : 'Gym notification';
    }

    public static function tokensForAutomation(Gym $gym, ?User $user, ?Membership $membership): array
    {
        $tokens = array_merge(
            self::tokensForGym($gym),
            self::tokensForUser($user),
            self::tokensForMembership($membership),
            [
                // The editor's "Unsubscribe" link type writes {{unsubscribe_url}}.
                // Left unfilled, the member got a dead link and no way to opt out.
                'unsubscribe_url' => self::gymUnsubscribeUrl($gym, $user),
            ]
        );

        return $tokens;
    }

    /**
     * Tokens for one member's copy of a gym campaign. The send job replaces
     * unsubscribe_url with the link it signs for the recipient's address.
     */
    public static function tokensForCampaign(Gym $gym, ?User $user, ReachEmailCampaign $campaign): array
    {
        return array_merge(
            self::tokensForGym($gym),
            self::tokensForUser($user),
            // The editor offers {{membership_end_date}} and the "Expiring soon"
            // and "Ended" starters use it, so a campaign fills it from the
            // member's own membership, as the owner's test email does.
            self::tokensForMembership(self::membershipForCampaign($user)),
            [
                'campaign_name' => (string) ($campaign->name ?: 'Campaign'),
                'unsubscribe_url' => '#',
            ]
        );
    }

    /**
     * Tokens for one gym owner's copy of a platform campaign.
     *
     * The admin editor offers owner and platform tags, and its preview and
     * test send fill them, so the real send must fill them too. Links go to
     * the owner's own gym site, where they sign in. The send job replaces
     * unsubscribe_url with the link it signs for the owner's address.
     */
    public static function tokensForPlatformCampaign(Gym $gym, ?User $owner, ReachEmailCampaign $campaign): array
    {
        $first = trim((string) ($owner?->first_name ?? ''));
        $full = trim($first.' '.trim((string) ($owner?->last_name ?? '')));
        $site = self::gymHostedUrl($gym);

        return array_merge(
            self::tokensForGym($gym),
            self::tokensForUser($owner),
            [
                'campaign_name' => (string) ($campaign->name ?: 'Campaign'),
                'owner_first_name' => $first !== '' ? $first : 'there',
                'owner_full_name' => $full,
                'platform_name' => self::platformName(),
                'billing_url' => $site.'/settings/billing',
                'signup_form_url' => $site.'/settings/gym',
                'action_url' => $site.'/dashboard',
                'login_url' => $site.'/gym/login',
                'unsubscribe_url' => '#',
            ]
        );
    }

    /**
     * The tags a platform campaign send fills in. Anything else in the email
     * (such as {{feature_name}}, which has no value per owner) would reach
     * every gym owner as raw text.
     *
     * @return list<string>
     */
    public static function platformCampaignTokenNames(): array
    {
        return array_keys(self::tokensForPlatformCampaign(new Gym, null, new ReachEmailCampaign));
    }

    /**
     * Tags in the given subject or HTML that a send filling only these token
     * names would leave as raw text, as written (e.g. "{{feature_name}}").
     *
     * @param  list<string>  $tokenNames
     * @return list<string>
     */
    public static function unfilledTags(array $tokenNames, string ...$contents): array
    {
        $known = array_flip($tokenNames);
        $unfilled = [];

        foreach ($contents as $content) {
            if (! preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}|\[\[([A-Za-z0-9_]+)\]\]/', $content, $matches, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($matches as $match) {
                $name = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
                $exact = $match[0] === '{{'.$name.'}}' || $match[0] === '[['.$name.']]';

                // renderHtml only swaps the exact {{name}} form, so a spaced
                // {{ name }} stays raw even when the name is known.
                if (! $exact || ! isset($known[$name])) {
                    $unfilled[$match[0]] = true;
                }
            }
        }

        return array_keys($unfilled);
    }

    private static function tokensForGym(Gym $gym): array
    {
        $accent = self::sanitizeHexColor((string) ($gym->primary_color ?: '')) ?: '#111827';

        $address = trim((string) ($gym->full_address ?? ''));
        if ($address === '') {
            $address = trim(implode(', ', array_filter([
                (string) ($gym->city ?? ''),
                (string) ($gym->postcode ?? ''),
                (string) ($gym->country ?? ''),
            ])));
        }

        $hostedUrl = self::gymHostedUrl($gym);

        // Most gyms leave the external website blank and use the site we host
        // for them. The platform address used to stand in, so "Renew now"
        // took members to our home page instead of their gym's.
        $website = trim((string) ($gym->website ?? ''));
        if ($website === '') {
            $website = $hostedUrl;
        }

        // Never the platform's own address: members were told to write to us
        // about their gym. Fall back to the gym's own mailbox, then to the
        // gym's website, so the starters' "contact us at {{gym_email}}" line
        // still points members at the gym instead of ending "contact us at .".
        $gymEmail = trim((string) ($gym->email ?? ''));
        if ($gymEmail === '') {
            $gymEmail = self::gymMailboxAddress($gym);
        }
        if ($gymEmail === '') {
            $gymEmail = $website;
        }

        $trialEndDate = '';
        $trialEndLine = '';
        if ($gym->trial_ends_at) {
            try {
                $trialEndDate = $gym->trial_ends_at->format('F j, Y');
            } catch (\Throwable) {
                $trialEndDate = (string) $gym->trial_ends_at;
            }
        }

        if (trim($trialEndDate) !== '') {
            $trialEndLine = 'Trial ends: ' . $trialEndDate;
        }

        // Email-safe logo handling:
        // - Prefer the public logo URL so unauthenticated email clients can fetch the gym's real logo.
        // - Fall back to the bundled platform logo when the gym has no uploaded logo.
        $logoUrl = trim((string) ($gym->public_logo_url ?? ''));
        if ($logoUrl === '') {
            $logoUrl = rtrim((string) config('app.url'), '/') . '/images/logo-black.png';
        }

        return [
            'gym_name' => (string) ($gym->name ?: 'Gym'),
            'gym_email' => $gymEmail,
            'gym_phone' => (string) ($gym->phone ?: ''),
            'gym_website' => $website,
            'gym_address' => $address,
            'gym_logo_url' => $logoUrl,
            'accent_color' => $accent,
            'trial_end_date' => $trialEndDate,
            'trial_end_line' => $trialEndLine,
            'year' => (string) now()->year,
            // The editor's merge-tag menu, preview and test send offer these
            // for every gym email, so every real send fills them too. strtr
            // leaves an unknown tag in place, and members saw the raw text.
            'platform_name' => self::platformName(),
            'action_url' => $hostedUrl,
            'login_url' => $hostedUrl.'/member/login',
            // Only the staff invitation has real values for these (it sets
            // them itself). Anywhere else they are blank, not raw tags.
            'invited_first_name' => '',
            'invited_full_name' => '',
            'invited_email' => '',
            'invited_role' => '',
            'invited_by_email' => '',
            'invite_accept_url' => '',
            'invite_expires_at' => '',
            'temp_password' => '',
        ];
    }

    /**
     * The gym's own site (custom domain or subdomain), where members sign in
     * and renew. The platform address only when the gym has no host yet.
     */
    private static function gymHostedUrl(Gym $gym): string
    {
        try {
            $hosted = $gym->tenantBaseUrl();
        } catch (\Throwable) {
            $hosted = null;
        }

        $hosted = rtrim(trim((string) $hosted), '/');

        return $hosted !== '' ? $hosted : rtrim((string) config('app.url'), '/');
    }

    /**
     * The mailbox the gym's own email goes out from, when it has one set up.
     * Same order as GymMailSenderResolver.
     */
    private static function gymMailboxAddress(Gym $gym): string
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];

        foreach ([
            'mailcow.provisioning.status' => 'mailcow.provisioning.reply_mailbox',
            'mail.managed_sender.status' => 'mail.managed_sender.address',
        ] as $statusKey => $addressKey) {
            $address = strtolower(trim((string) data_get($settings, $addressKey, '')));

            if ((string) data_get($settings, $statusKey) === 'provisioned'
                && filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return $address;
            }
        }

        return '';
    }

    private static function platformName(): string
    {
        return (string) config('app.name', 'Gyms Software');
    }

    /**
     * A signed link that unsubscribes this member's address, or "#" when
     * there is no member (a preview or a test send, where a real link would
     * unsubscribe the owner's own test address).
     */
    private static function gymUnsubscribeUrl(Gym $gym, ?User $user): string
    {
        $email = strtolower(trim((string) ($user?->email ?? '')));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '#';
        }

        try {
            return URL::temporarySignedRoute('email.unsubscribe', now()->addYear(), array_filter([
                'email' => $email,
                'scope' => 'gym',
                'gym' => $gym->uuid,
            ], static fn ($value): bool => $value !== null && $value !== ''));
        } catch (\Throwable) {
            return '#';
        }
    }

    /**
     * The membership a campaign's {{membership_end_date}} talks about: the
     * member's active one, else their latest.
     */
    private static function membershipForCampaign(?User $user): ?Membership
    {
        if (! $user instanceof User || ! $user->exists) {
            return null;
        }

        try {
            return $user->activeMembership()->first() ?? $user->latestMembership()->first();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function tokensForUser(?User $user): array
    {
        if (!$user) {
            return [
                'member_first_name' => 'there',
                'member_full_name' => '',
            ];
        }

        $first = trim((string) ($user->first_name ?? ''));
        $last = trim((string) ($user->last_name ?? ''));
        $full = trim($first . ' ' . $last);

        return [
            'member_first_name' => $first !== '' ? $first : 'there',
            'member_full_name' => $full,
        ];
    }

    private static function tokensForMembership(?Membership $membership): array
    {
        if (!$membership) {
            return [
                'membership_end_date' => '',
            ];
        }

        $end = $membership->end_date ?? null;
        $endStr = '';
        if ($end) {
            try {
                $endStr = $end->format('F j, Y');
            } catch (\Throwable) {
                $endStr = (string) $end;
            }
        }

        return [
            'membership_end_date' => $endStr,
        ];
    }

    private static function buildReplacementMap(array $tokens, bool $escapeHtml): array
    {
        $map = [];

        foreach ($tokens as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            $value = is_scalar($value) || $value === null ? (string) ($value ?? '') : '';

            if ($escapeHtml) {
                $value = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            }

            $map['{{' . $key . '}}'] = $value;
            $map['[[' . $key . ']]'] = $value;
        }

        return $map;
    }

    private static function sanitizeHexColor(string $value): ?string
    {
        $v = trim($value);
        if ($v === '') {
            return null;
        }

        // Support values like: #RRGGBB or #RGB
        if (preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $v)) {
            return strtolower($v);
        }

        return null;
    }
}
