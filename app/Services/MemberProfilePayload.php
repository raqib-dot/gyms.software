<?php

namespace App\Services;

use App\Models\User;
use App\Support\EmailConsent;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React member profile page (/member/profile).
 * The blade view embeds the payload and the React app renders the portal
 * shell plus the profile overview, editable detail forms, security panel,
 * recent activity and communication preferences.
 */
class MemberProfilePayload
{
    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->profile($member);

        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $hasActiveMembership = (bool) data_get($base, 'flags.has_active_membership', false);

        return array_merge($this->shell->build($member, $base, 'profile', 'member.profile'), [
            'meta' => [
                'title' => $gymName . ' ' . __('member_portal.profile.title'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'eyebrow' => __('member_portal.dashboard.eyebrow_member_area'),
                'title' => __('member_portal.profile.title'),
                'copy' => __('member_portal.profile.hero_copy'),
            ],
            'overview' => $this->overview($member, $base, $hasActiveMembership),
            'details' => $this->details($member),
            'membership' => $this->membershipSummary($member, $base, $hasActiveMembership),
            'contact' => $this->contact($member),
            'security' => $this->security($member, $base),
            'activity' => $this->activity($member),
            'preferences' => $this->preferences($member),
            'help' => [
                'title' => __('member_portal.profile.help_title'),
                'copy' => __('member_portal.profile.help_copy'),
                'rows' => array_values(array_filter([
                    [
                        'key' => 'support',
                        'label' => __('member_portal.profile.contact_support'),
                        'href' => $this->shell->routePath('member.support.create') ?? $this->shell->routePath('member.support.index'),
                    ],
                    [
                        'key' => 'cases',
                        'label' => __('member_portal.profile.view_cases'),
                        'href' => $this->shell->routePath('member.support.index'),
                    ],
                ], fn (array $row) => $row['href'] !== null)),
            ],
            't' => array_merge($this->shell->strings(), $this->strings()),
        ]);
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function overview(User $member, array $base, bool $hasActiveMembership): array
    {
        $memberNumber = trim((string) $member->member_number);

        return [
            'title' => __('member_portal.profile.overview_title'),
            'name' => (string) $member->name,
            'photo_url' => $member->avatar_url ?: $this->ownPhotoUrl($member),
            'status' => [
                'label' => $hasActiveMembership
                    ? __('member_portal.profile.active_member')
                    : __('member_portal.dashboard.status_inactive'),
                'ok' => $hasActiveMembership,
            ],
            'rows' => array_values(array_filter([
                ['key' => 'member_id', 'icon' => 'card', 'label' => __('member_portal.card.member_id'), 'value' => $memberNumber],
                ['key' => 'email', 'icon' => 'mail', 'label' => __('member_portal.profile.email_address'), 'value' => (string) $member->email],
                ['key' => 'phone', 'icon' => 'phone', 'label' => __('member_portal.profile.phone_number'), 'value' => trim((string) $member->phone)],
                ['key' => 'gym', 'icon' => 'home', 'label' => __('member_portal.profile.home_gym'), 'value' => (string) data_get($base, 'gym.name', '')],
            ], fn (array $row) => $row['value'] !== '')),
            'photo' => [
                'endpoint' => $this->shell->routePath('member.profile.photo.update'),
                'button' => __('member_portal.profile.change_photo'),
                'hint' => __('member_portal.profile.photo_hint'),
                // Same limit as MemberProfileController::updatePhoto, so the
                // page can say a photo is too big before uploading it.
                'max_kb' => 2048,
                'too_large' => __('member_portal.profile.photo_too_large'),
            ],
            'card_href' => $this->shell->routePath('member.card'),
            'card_label' => __('member_portal.profile.view_membership_card'),
        ];
    }

    /**
     * The photo taken at the kiosk or added by staff, through the member
     * portal's own route. User::photo_url is the staff route, which sends
     * members away, so the profile showed a broken picture.
     */
    private function ownPhotoUrl(User $member): ?string
    {
        // photo_url is only set when the file is in this gym's member photo
        // folder and on disk, the same checks the route makes.
        if ($member->photo_url === null) {
            return null;
        }

        // A new photo from staff gets a new address, so the page never shows the old one.
        return $this->shell->routePath('member.profile.photo', ['v' => substr(sha1((string) $member->photo_path), 0, 12)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function details(User $member): array
    {
        return [
            'title' => __('member_portal.profile.details_title'),
            'endpoint' => $this->shell->routePath('member.profile.details.update'),
            'fields' => [
                'first_name' => (string) $member->first_name,
                'last_name' => (string) $member->last_name,
                'date_of_birth' => $member->date_of_birth?->format('Y-m-d'),
                // The select only has Male and Female. See User::formGender().
                'gender' => User::formGender($member->gender),
                'address_line_1' => (string) $member->address_line_1,
                'address_line_2' => (string) $member->address_line_2,
                'city' => (string) $member->city,
                'county' => (string) $member->county,
                'postcode' => (string) $member->postcode,
                'country' => (string) $member->country,
            ],
            'gender_options' => [
                ['value' => '', 'label' => __('member_portal.profile.not_provided')],
                ['value' => 'Male', 'label' => __('member_portal.profile.gender_male')],
                ['value' => 'Female', 'label' => __('member_portal.profile.gender_female')],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function membershipSummary(User $member, array $base, bool $hasActiveMembership): array
    {
        $planName = trim((string) data_get($base, 'membership.plan_name', ''));
        $price = trim((string) data_get($base, 'membership.plan_formatted_price', ''));
        $billing = trim((string) data_get($base, 'membership.plan_billing_description', ''));
        $nextBillingDate = $this->toCarbon(data_get($base, 'membership.next_billing_date'));
        $endDate = $this->toCarbon(data_get($base, 'membership.end_date'));

        $rows = [];

        if ($hasActiveMembership && $nextBillingDate !== null) {
            $rows[] = [
                'key' => 'next_billing',
                'icon' => 'calendar',
                'label' => __('member_portal.card.details_next_billing'),
                'value' => $nextBillingDate->translatedFormat('j M Y'),
            ];
        } elseif ($endDate !== null) {
            $rows[] = [
                'key' => 'end_date',
                'icon' => 'calendar',
                'label' => __('member_portal.card.valid_through'),
                'value' => $endDate->translatedFormat('j M Y'),
            ];
        }

        $rows[] = [
            'key' => 'status',
            'icon' => 'badgeCheck',
            'label' => __('member_portal.card.status'),
            'value' => $hasActiveMembership
                ? __('member_portal.dashboard.status_active')
                : __('member_portal.dashboard.status_inactive'),
            'pill' => true,
            'ok' => $hasActiveMembership,
        ];

        return [
            'title' => __('member_portal.profile.membership_title'),
            'plan_name' => $planName !== '' ? $planName : __('member_portal.card.details_no_plan'),
            'price_line' => implode(' · ', array_filter([$price, $this->billingLabel($billing)])),
            'has_plan' => $planName !== '',
            'active' => $hasActiveMembership,
            'rows' => $rows,
            'card_href' => $this->shell->routePath('member.card'),
            'card_label' => __('member_portal.profile.view_membership_card'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contact(User $member): array
    {
        return [
            'title' => __('member_portal.profile.contact_title'),
            'endpoint' => $this->shell->routePath('member.profile.contact.update'),
            'email' => (string) $member->email,
            'email_label' => __('member_portal.profile.email_address'),
            'email_note' => __('member_portal.profile.email_note'),
            'fields' => [
                'phone' => (string) $member->phone,
                'emergency_contact_name' => (string) $member->emergency_contact_name,
                'emergency_contact_relationship' => (string) $member->emergency_contact_relationship,
                'emergency_contact_phone' => (string) $member->emergency_contact_phone,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private function security(User $member, array $base): array
    {
        $lastLogin = $member->last_login_at;

        return [
            'title' => __('member_portal.profile.security_title'),
            'password' => [
                'endpoint' => $this->shell->routePath('member.profile.password.update'),
                'label' => __('member_portal.profile.password'),
                'button' => __('member_portal.profile.change_password'),
                // Set right after signing in with a temporary password; the
                // page opens the change modal and explains why.
                'required' => (bool) ($member->must_change_password ?? false),
                'notice' => __('member_portal.password.update_required_copy'),
            ],
            'pin' => array_merge((array) data_get($base, 'pin', []), [
                'label' => __('member_portal.dashboard.club_pin'),
                'help' => __('member_portal.profile.pin_help'),
            ]),
            'two_factor' => [
                'label' => __('member_portal.profile.two_factor'),
                'enabled' => (bool) $member->has_two_factor,
                'status_label' => $member->has_two_factor
                    ? __('member_portal.profile.two_factor_enabled')
                    : __('member_portal.profile.two_factor_not_enabled'),
            ],
            'last_login' => [
                'label' => __('member_portal.profile.last_login'),
                'value' => $lastLogin !== null
                    ? $this->dayLabel($lastLogin) . ', ' . $lastLogin->format('g:i A')
                    : __('member_portal.profile.not_provided'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function activity(User $member): array
    {
        $visits = $member->checkIns()
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(fn ($checkIn) => [
                'key' => 'visit-' . $checkIn->id,
                'icon' => 'check',
                'title' => __('member_portal.profile.activity_checked_in'),
                'ok' => true,
                'at' => $checkIn->checked_in_at,
            ]);

        $payments = $member->payments()
            ->whereNotNull('processed_at')
            ->orderByDesc('processed_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get()
            ->map(function ($payment) {
                $ok = in_array(strtolower((string) $payment->status), ['succeeded', 'completed', 'paid'], true);
                $amount = strtoupper((string) $payment->currency) . ' ' . number_format((float) $payment->amount, 2);

                return [
                    'key' => 'payment-' . $payment->id,
                    'icon' => 'invoice',
                    'title' => $ok
                        ? __('member_portal.profile.activity_payment_success', ['amount' => $amount])
                        : __('member_portal.profile.activity_payment', ['amount' => $amount]),
                    'ok' => $ok,
                    'at' => $payment->processed_at,
                ];
            });

        $items = $visits->concat($payments)
            ->filter(fn (array $item) => $item['at'] instanceof Carbon)
            ->sortByDesc(fn (array $item) => $item['at']->timestamp)
            ->take(4)
            ->map(fn (array $item) => [
                'key' => $item['key'],
                'icon' => $item['icon'],
                'title' => $item['title'],
                'ok' => $item['ok'],
                'when' => $this->dayLabel($item['at']) . ', ' . $item['at']->format('g:i A'),
            ])
            ->values()
            ->all();

        return [
            'title' => __('member_portal.profile.activity_title'),
            'items' => $items,
            'empty' => __('member_portal.dashboard.no_recent_visits'),
            'view_all_href' => $this->shell->routePath('member.visits'),
            'view_all_label' => __('member_portal.profile.view_full_activity'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function preferences(User $member): array
    {
        $prefs = is_array($member->notification_preferences) ? $member->notification_preferences : [];
        $smsOn = $member->sms_consent_given_at !== null && $member->sms_opted_out_at === null;

        return [
            'title' => __('member_portal.profile.preferences_title'),
            'endpoint' => $this->shell->routePath('member.profile.preferences.update'),
            'toggles' => [
                [
                    'key' => 'email_notifications',
                    'title' => __('member_portal.profile.pref_email_title'),
                    'copy' => __('member_portal.profile.pref_email_copy'),
                    // Shows what is actually sent. transactional_opt_in is often
                    // false from a sign-up box nobody ticked, while those
                    // members still get every email.
                    'on' => !EmailConsent::memberTurnedOffOptionalEmails($member),
                ],
                [
                    'key' => 'sms_alerts',
                    'title' => __('member_portal.profile.pref_sms_title'),
                    'copy' => __('member_portal.profile.pref_sms_copy'),
                    'on' => $smsOn,
                ],
                [
                    'key' => 'marketing_updates',
                    'title' => __('member_portal.profile.pref_marketing_title'),
                    'copy' => __('member_portal.profile.pref_marketing_copy'),
                    'on' => (bool) ($prefs['marketing_opt_in'] ?? false),
                ],
            ],
            'language' => $this->languagePreference($member),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function languagePreference(User $member): ?array
    {
        $supported = collect(config('localization.supported_locales', ['en']))
            ->filter(fn (mixed $locale): bool => is_string($locale) && trim($locale) !== '')
            ->map(fn (string $locale): string => str_replace('-', '_', trim($locale)))
            ->values();

        if ($supported->count() < 2) {
            return null;
        }

        $labels = (array) config('localization.locale_labels', []);
        $current = is_string($member->preferred_language) && trim($member->preferred_language) !== ''
            ? str_replace('-', '_', trim($member->preferred_language))
            : app()->getLocale();

        return [
            'label' => __('member_portal.profile.preferred_language'),
            'current' => $supported->contains($current) ? $current : app()->getLocale(),
            'options' => $supported
                ->map(fn (string $locale) => [
                    'value' => $locale,
                    'label' => is_string($labels[$locale] ?? null) && trim((string) $labels[$locale]) !== ''
                        ? (string) $labels[$locale]
                        : strtoupper($locale),
                ])
                ->all(),
        ];
    }

    private function billingLabel(string $billingDescription): ?string
    {
        $normalized = strtolower(trim($billingDescription));
        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'month', 'monthly' => __('member_portal.card.type_monthly'),
            'week', 'weekly' => __('member_portal.card.type_weekly'),
            'year', 'yearly', 'annual' => __('member_portal.card.type_annual'),
            'day', 'daily' => __('member_portal.card.type_daily'),
            'one-off' => __('member_portal.card.type_one_off'),
            default => ucfirst($normalized),
        };
    }

    private function toCarbon(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized);
        } catch (\Throwable) {
            return null;
        }
    }

    private function dayLabel(Carbon $date): string
    {
        if ($date->isToday()) {
            return __('member_portal.card.today');
        }

        if ($date->isYesterday()) {
            return __('member_portal.card.yesterday');
        }

        return $date->translatedFormat('j M Y');
    }

    /**
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'save_changes' => __('member_portal.profile.save_changes'),
            'saving' => __('member_portal.profile.saving'),
            'edit' => __('member_portal.profile.edit'),
            'cancel' => __('member_portal.profile.cancel'),
            'update_contact' => __('member_portal.profile.update_contact'),
            'first_name' => __('member_portal.profile.first_name'),
            'last_name' => __('member_portal.profile.last_name'),
            'date_of_birth' => __('member_portal.profile.date_of_birth'),
            'gender' => __('member_portal.profile.gender'),
            'address_line_1' => __('member_portal.profile.address_line_1'),
            'address_line_2' => __('member_portal.profile.address_line_2'),
            'city' => __('member_portal.profile.city'),
            'county' => __('member_portal.profile.county'),
            'postcode' => __('member_portal.profile.postcode'),
            'country' => __('member_portal.profile.country'),
            'phone_number' => __('member_portal.profile.phone_number'),
            'emergency_contact' => __('member_portal.profile.emergency_contact'),
            'emergency_phone' => __('member_portal.profile.emergency_phone'),
            'relationship' => __('member_portal.profile.relationship'),
            'not_provided' => __('member_portal.profile.not_provided'),
            'show_pin' => __('member_portal.dashboard.show_pin'),
            'hide_pin' => __('member_portal.dashboard.hide_pin'),
            'pin_not_set' => __('member_portal.dashboard.no_pin_set'),
            'pin_set_cannot_reveal' => __('member_portal.dashboard.pin_set_cannot_reveal'),
            'new_password' => __('member_portal.password.new_password'),
            'confirm_new_password' => __('member_portal.password.confirm_new_password'),
            'update_password' => __('member_portal.password.update_password'),
            'uploading' => __('member_portal.profile.uploading'),
            'something_went_wrong' => __('member_portal.profile.something_went_wrong'),
        ];
    }
}
