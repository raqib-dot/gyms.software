<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Cache\TaggableStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Stripe\Customer as StripeCustomer;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;

/**
 * Everything the settings overview page (/settings) renders.
 *
 * The page is read-only apart from two actions — a health re-check and a cache
 * refresh — so the payload is built fresh on each load and the same builders
 * answer the JSON endpoints behind those buttons.
 */
class SettingsOverviewPayload
{
    /** Reporting/dashboard cache keys that carry no date range in the key. */
    private const REFRESHABLE_KEY_TEMPLATES = [
        'dashboard_stats_%d',
        'owner_pulse_%d',
        'membership_breakdown_%d',
        'current_occupancy_%d',
        'member_stats_%d',
        'checkin_stats_%d',
        'class_stats_%d',
        'analytics:overview:%d',
        'analytics:projection:%d',
    ];

    private const ACTIVITY_ROWS = 8;

    /** Never name these in the activity feed, changed or not. */
    private const HIDDEN_AUDIT_FIELDS = [
        'created_at',
        'updated_at',
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'pin_code',
        'biometric_template',
        'token_hash',
        'stripe_setup_intent_id',
        'stripe_payment_method_id',
    ];

    private const EMAIL_WINDOW_DAYS = 7;

    public function __construct(
        private readonly SystemHealthService $health,
        private readonly StripeBillingConfigService $stripeBillingConfig,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym): array
    {
        $isOwner = $viewer->isGymOwner() || $viewer->canManageGym();
        $hasPlan = $gym->hasCurrentPlan();

        return [
            'gym' => $this->gymInformation($gym),
            'tabs' => $this->tabs($isOwner, $hasPlan),
            'shortcuts' => $this->shortcuts($isOwner, $hasPlan),
            'health' => $this->health($gym),
            'quickActions' => $this->quickActions($gym, $isOwner, $hasPlan),
            'subscription' => $this->subscription($gym),
            'activity' => $this->activity($gym),
            'routes' => [
                'healthCheck' => route('settings.health-check'),
                'refreshCache' => route('settings.cache.refresh'),
                'activity' => route('settings.activity'),
                'gym' => route('settings.gym'),
                'billing' => route('settings.billing'),
            ],
        ];
    }

    // ── Gym information ─────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function gymInformation(Gym $gym): array
    {
        $package = $gym->effectiveGymPackage();
        $timezone = $this->timezone($gym);
        $now = Carbon::now($timezone);
        $memberLimit = $gym->packageLimit('max_members');

        return [
            'name' => (string) $gym->name,
            'logoUrl' => $gym->logo_url,
            // Swapped in when the page is in dark mode.
            'lightLogoUrl' => $gym->logo_light_path ? $gym->light_logo_url : null,
            'initials' => $this->initials((string) $gym->name),
            'status' => $this->gymStatus($gym),
            'package' => $package instanceof GymPackage
                ? $this->packageLabel($package)
                : null,
            'memberSince' => $gym->created_at?->timezone($timezone)->isoFormat('D MMM YYYY'),
            'membersLabel' => $this->membersLabel($gym, $memberLimit),
            'email' => (string) ($gym->email ?? ''),
            'phone' => (string) ($gym->phone ?? ''),
            'website' => (string) ($gym->website ?? ''),
            'address' => $gym->full_address,
            'chips' => [
                [
                    'key' => 'timezone',
                    'label' => 'Timezone',
                    'value' => $timezone,
                ],
                [
                    'key' => 'currency',
                    'label' => 'Currency',
                    'value' => $this->currencyLabel($gym),
                ],
                [
                    'key' => 'language',
                    'label' => 'Language',
                    'value' => $this->localeLabel((string) ($gym->locale ?: config('app.locale', 'en'))),
                ],
                [
                    'key' => 'local_time',
                    'label' => 'Local time',
                    'value' => $now->isoFormat('D MMM YYYY, HH:mm'),
                ],
            ],
            'editUrl' => route('settings.gym'),
        ];
    }

    /**
     * @return array{label: string, tone: string}
     */
    private function gymStatus(Gym $gym): array
    {
        if (! $gym->is_active) {
            return ['label' => 'Suspended', 'tone' => 'red'];
        }

        return match ((string) $gym->subscription_status) {
            'active' => ['label' => 'Active', 'tone' => 'green'],
            'trial', 'active_trial' => ['label' => 'Trial', 'tone' => 'blue'],
            'past_due' => ['label' => 'Payment overdue', 'tone' => 'amber'],
            'cancelling' => ['label' => 'Cancelling', 'tone' => 'amber'],
            'cancelled', 'expired' => ['label' => 'Cancelled', 'tone' => 'red'],
            default => ['label' => 'No plan', 'tone' => 'slate'],
        };
    }

    // ── Tabs and shortcut cards ─────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tabs(bool $isOwner, bool $hasPlan): array
    {
        $planNote = 'Pick a plan in billing to open this.';

        $tabs = [
            ['key' => 'overview', 'label' => 'Overview', 'href' => route('settings.index'), 'current' => true],
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym')],
            ['key' => 'billing', 'label' => 'Member Payments', 'href' => route('settings.payments')],
            [
                'key' => 'notifications',
                'label' => 'Notifications',
                'href' => route('settings.notifications'),
                'locked' => ! $hasPlan,
                'lockedNote' => $planNote,
            ],
        ];

        if ($isOwner) {
            $tabs[] = ['key' => 'access', 'label' => 'Access & Security', 'href' => route('settings.access')];
        }

        // Language, date and time formats are edited on the general page.
        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization')];
        $tabs[] = [
            'key' => 'system',
            'label' => 'Integrations',
            'href' => route('settings.integrations'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];
        $tabs[] = [
            'key' => 'data',
            'label' => 'Data & Maintenance',
            'href' => route('settings.database-cleanup'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        return $tabs;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function shortcuts(bool $isOwner, bool $hasPlan): array
    {
        $cards = [
            [
                'key' => 'gym',
                'icon' => 'building',
                'title' => 'Gym Settings',
                'text' => 'Name, logo, contact details and opening hours.',
                'href' => route('settings.gym'),
            ],
            [
                'key' => 'billing',
                'icon' => 'card',
                'title' => 'Member Payments',
                'text' => 'How members pay you: methods, tax and Direct Debit.',
                'href' => route('settings.payments'),
            ],
            [
                'key' => 'subscription',
                'icon' => 'card',
                'title' => 'Plan & Subscription',
                'text' => 'Your plan, invoices and the card you pay us with.',
                'href' => route('settings.billing'),
            ],
            [
                'key' => 'notifications',
                'icon' => 'bell',
                'title' => 'Notifications',
                'text' => 'Which emails and texts go out to members.',
                'href' => route('settings.notifications'),
                'locked' => ! $hasPlan,
            ],
            [
                'key' => 'integrations',
                'icon' => 'plug',
                'title' => 'Integrations',
                'text' => 'Payment providers, email sending and door hardware.',
                'href' => route('settings.integrations'),
                'locked' => ! $hasPlan,
            ],
        ];

        $cards[] = $isOwner
            ? [
                'key' => 'staff',
                'icon' => 'users',
                'title' => 'Staff & Access',
                'text' => 'Who can sign in, and what each role can do.',
                'href' => route('settings.staff'),
            ]
            : [
                'key' => 'website',
                'icon' => 'globe',
                'title' => 'Website',
                'text' => 'Your public pages, images and opening times.',
                'href' => route('settings.website'),
                'locked' => ! $hasPlan,
            ];

        return $cards;
    }

    // ── Health ──────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function health(Gym $gym): array
    {
        $checks = [
            $this->databaseCheck(),
            $this->storageCheck(),
            $this->queueCheck(),
            $this->emailCheck($gym),
        ];

        $failed = count(array_filter($checks, fn (array $check) => $check['status'] === 'failed'));
        $attention = count(array_filter($checks, fn (array $check) => $check['status'] === 'attention'));

        return [
            'checks' => $checks,
            'checkedAt' => now()->toIso8601String(),
            'summary' => $this->healthSummary($failed, $attention),
        ];
    }

    /**
     * @return array{tone: string, headline: string}
     */
    private function healthSummary(int $failed, int $attention): array
    {
        if ($failed > 0) {
            return [
                'tone' => 'red',
                'headline' => $failed === 1 ? '1 check failed' : $failed.' checks failed',
            ];
        }

        if ($attention > 0) {
            return [
                'tone' => 'amber',
                'headline' => $attention === 1 ? '1 check needs a look' : $attention.' checks need a look',
            ];
        }

        return ['tone' => 'green', 'headline' => 'Everything is running normally'];
    }

    /**
     * @return array<string, string>
     */
    private function databaseCheck(): array
    {
        $result = $this->health->checkDatabase();

        return [
            'key' => 'database',
            'label' => 'Database',
            'status' => $result['status'] === 'healthy' ? 'healthy' : 'failed',
            'message' => (string) $result['message'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function storageCheck(): array
    {
        $result = $this->health->checkStorage();
        $message = (string) $result['message'];
        $status = $result['status'] === 'healthy' ? 'healthy' : 'failed';

        $usage = $this->diskUsage();
        if ($usage !== null) {
            $message = $usage['percent'].'% used ('.$usage['used'].' of '.$usage['total'].')';

            if ($status === 'healthy' && $usage['percent'] >= 90) {
                $status = 'attention';
            }
        }

        return [
            'key' => 'storage',
            'label' => 'File storage',
            'status' => $status,
            'message' => $message,
        ];
    }

    /**
     * @return array{percent: int, used: string, total: string}|null
     */
    private function diskUsage(): ?array
    {
        try {
            $path = storage_path();
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);
        } catch (\Throwable) {
            return null;
        }

        if (! is_float($total) && ! is_int($total)) {
            return null;
        }

        if ((! is_float($free) && ! is_int($free)) || $total <= 0) {
            return null;
        }

        $used = max(0, $total - $free);

        return [
            'percent' => (int) round(($used / $total) * 100),
            'used' => $this->formatBytes((float) $used),
            'total' => $this->formatBytes((float) $total),
        ];
    }

    private function formatBytes(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;

        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return round($bytes, $bytes >= 100 || $index <= 1 ? 0 : 1).' '.$units[$index];
    }

    /**
     * @return array<string, string>
     */
    private function queueCheck(): array
    {
        $connection = (string) config('queue.default', 'sync');

        try {
            $waiting = Queue::connection($connection)->size();
        } catch (\Throwable $e) {
            return [
                'key' => 'queue',
                'label' => 'Background jobs',
                'status' => 'failed',
                'message' => $e->getMessage(),
            ];
        }

        $failed = $this->failedJobCount();
        $message = $waiting === 1 ? '1 job waiting' : $waiting.' jobs waiting';

        if ($failed !== null) {
            $message .= $failed === 1 ? ', 1 failed' : ', '.$failed.' failed';
        }

        return [
            'key' => 'queue',
            'label' => 'Background jobs',
            'status' => ($failed !== null && $failed > 0) || $waiting > 250 ? 'attention' : 'healthy',
            'message' => $message,
        ];
    }

    private function failedJobCount(): ?int
    {
        try {
            if (! Schema::hasTable('failed_jobs')) {
                return null;
            }

            return (int) DB::table('failed_jobs')->count();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function emailCheck(Gym $gym): array
    {
        try {
            $since = now()->subDays(self::EMAIL_WINDOW_DAYS);
            $sent = EmailLog::query()
                ->where('gym_id', $gym->id)
                ->where('created_at', '>=', $since)
                ->count();
            $failed = EmailLog::query()
                ->where('gym_id', $gym->id)
                ->where('created_at', '>=', $since)
                ->whereIn('status', [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED])
                ->count();
        } catch (\Throwable $e) {
            return [
                'key' => 'email',
                'label' => 'Email delivery',
                'status' => 'failed',
                'message' => $e->getMessage(),
            ];
        }

        if ($sent === 0) {
            return [
                'key' => 'email',
                'label' => 'Email delivery',
                'status' => 'healthy',
                'message' => 'No email sent in the last 7 days',
            ];
        }

        $message = $sent.' sent in the last 7 days';
        $message .= $failed === 0 ? ', none failed' : ', '.$failed.' failed';

        return [
            'key' => 'email',
            'label' => 'Email delivery',
            'status' => $failed > 0 ? 'attention' : 'healthy',
            'message' => $message,
        ];
    }

    // ── Quick actions ───────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function quickActions(Gym $gym, bool $isOwner, bool $hasPlan): array
    {
        $exportEnabled = $hasPlan && (bool) data_get($gym->settings, 'features.member_import_enabled', false);

        return [
            [
                'key' => 'export-members',
                'icon' => 'download',
                'title' => 'Export members',
                'text' => 'Download every member as a CSV file.',
                'href' => route('members.export'),
                'download' => true,
                'disabled' => ! $exportEnabled,
                'disabledNote' => $hasPlan
                    ? 'Member import and export is switched off for your gym.'
                    : 'Pick a plan in billing to open this.',
            ],
            [
                'key' => 'refresh-cache',
                'icon' => 'refresh',
                'title' => 'Refresh figures',
                'text' => 'Recalculate dashboard and report numbers now.',
                'action' => 'refresh-cache',
            ],
            [
                'key' => 'database-cleanup',
                'icon' => 'broom',
                'title' => 'Database cleanup',
                'text' => 'Clear deleted records and stale fingerprints.',
                'href' => route('settings.database-cleanup'),
                'disabled' => ! $hasPlan,
                'disabledNote' => 'Pick a plan in billing to open this.',
            ],
            // Only owners can open the staff audit trail, so everyone else gets
            // the check-in feed they can actually see.
            $isOwner
                ? [
                    'key' => 'activity-log',
                    'icon' => 'list',
                    'title' => 'Activity log',
                    'text' => 'See what your staff changed and when.',
                    'href' => route('settings.staff').'?tab=activity',
                ]
                : [
                    'key' => 'activity-log',
                    'icon' => 'list',
                    'title' => 'Check-in activity',
                    'text' => 'See who signed in and when.',
                    'href' => route('dashboard.activity'),
                ],
        ];
    }

    // ── Subscription ────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function subscription(Gym $gym): array
    {
        $package = $gym->effectiveGymPackage();
        $status = $this->gymStatus($gym);
        $timezone = $this->timezone($gym);
        $onTrial = in_array((string) $gym->subscription_status, ['trial', 'active_trial'], true);

        $renewalDate = $onTrial
            ? ($gym->trial_ends_at ?? $gym->subscription_ends_at)
            : $gym->subscription_ends_at;

        return [
            'planName' => $package instanceof GymPackage ? (string) $package->name : null,
            'planPrice' => $package instanceof GymPackage ? $this->packagePriceLabel($package) : null,
            'status' => $status,
            'renewal' => [
                'label' => $onTrial
                    ? 'Trial ends'
                    : ((string) $gym->subscription_status === 'cancelling' ? 'Access ends' : 'Next payment'),
                'value' => $renewalDate instanceof CarbonInterface
                    ? $renewalDate->timezone($timezone)->isoFormat('D MMM YYYY')
                    : null,
            ],
            'paymentMethod' => $this->paymentMethodLabel($gym),
            'manageUrl' => route('settings.billing'),
            'invoicesUrl' => route('settings.billing'),
        ];
    }

    private function packagePriceLabel(GymPackage $package): ?string
    {
        $price = (float) ($package->price ?? 0);
        if ($price <= 0) {
            return null;
        }

        $currency = strtoupper((string) ($package->currency ?: 'GBP'));
        $period = $this->billingPeriodLabel((string) $package->billing_period);

        return $this->currencySymbol($currency).number_format($price, 2).($period === '' ? '' : ' / '.strtolower($period));
    }

    /**
     * The gym's own subscription is charged through the platform's Stripe
     * account. The lookup is cached because the card only changes when the
     * owner replaces it in the billing portal.
     */
    private function paymentMethodLabel(Gym $gym): ?string
    {
        $customerId = trim((string) $gym->stripe_customer_id);
        if ($customerId === '') {
            return null;
        }

        return Cache::remember(
            'settings-overview:payment-method:'.$gym->id.':'.$customerId,
            now()->addMinutes(15),
            function () use ($gym, $customerId): ?string {
                try {
                    $config = $this->stripeBillingConfig->resolveConfig();
                    $secret = (string) ($config['secret'] ?? '');
                    if (! ($config['billing_enabled'] ?? false) || $secret === '') {
                        return null;
                    }

                    Stripe::setApiKey($secret);
                    $customer = StripeCustomer::retrieve($customerId);
                    $paymentMethodId = trim((string) data_get($customer, 'invoice_settings.default_payment_method', ''));
                    if ($paymentMethodId === '') {
                        return null;
                    }

                    $paymentMethod = StripePaymentMethod::retrieve($paymentMethodId);
                    if ((string) ($paymentMethod->type ?? '') !== 'card') {
                        return null;
                    }

                    $brand = ucfirst((string) data_get($paymentMethod, 'card.brand', 'card'));
                    $last4 = (string) data_get($paymentMethod, 'card.last4', '');

                    return $last4 === '' ? $brand : $brand.' ending '.$last4;
                } catch (\Throwable $e) {
                    \Log::warning('Unable to read the subscription payment method for the settings overview', [
                        'gym_id' => $gym->id,
                        'message' => $e->getMessage(),
                    ]);

                    return null;
                }
            }
        );
    }

    // ── Recent activity ─────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activity(Gym $gym): array
    {
        $entries = AuditLog::query()
            ->where('gym_id', $gym->id)
            ->orderByDesc('id')
            ->limit(self::ACTIVITY_ROWS)
            ->get();

        if ($entries->isEmpty()) {
            return [];
        }

        $actors = User::query()
            ->whereIn('id', $entries->pluck('user_id')->filter()->unique()->all())
            ->get(['id', 'first_name', 'last_name', 'name', 'email', 'role'])
            ->keyBy('id');

        $timezone = $this->timezone($gym);

        return $entries->map(function (AuditLog $entry) use ($actors, $timezone) {
            $actor = $entry->user_id ? $actors->get($entry->user_id) : null;
            $when = $entry->created_at?->timezone($timezone);

            return [
                'id' => (int) $entry->id,
                'title' => $this->activityTitle($entry),
                'detail' => $this->activityDetail($entry),
                'actor' => $actor ? $this->displayName($actor) : 'System',
                'actorRole' => $actor ? $this->roleLabel((string) $actor->role) : null,
                'actorInitials' => $actor ? $this->initials($this->displayName($actor)) : null,
                'at' => $when?->toIso8601String(),
                'atLabel' => $when?->isoFormat('D MMM YYYY, HH:mm'),
            ];
        })->all();
    }

    private function activityTitle(AuditLog $entry): string
    {
        $subject = $this->subjectLabel($entry);
        $event = (string) $entry->event;

        return match ($event) {
            AuditLog::EVENT_LOGIN => 'Signed in',
            AuditLog::EVENT_LOGOUT => 'Signed out',
            AuditLog::EVENT_CREATED => $subject.' created',
            AuditLog::EVENT_UPDATED => $subject.' updated',
            AuditLog::EVENT_DELETED => $subject.' deleted',
            AuditLog::EVENT_RESTORED => $subject.' restored',
            AuditLog::EVENT_PAYMENT => 'Payment recorded',
            AuditLog::EVENT_MEMBERSHIP_CHANGE => 'Membership changed',
            default => ucfirst(str_replace(['_', '.'], ' ', $event)),
        };
    }

    private function subjectLabel(AuditLog $entry): string
    {
        $model = $entry->model_name;

        return match ($model) {
            'Unknown', 'System' => 'Record',
            'GymClass' => 'Class',
            'MembershipPlan' => 'Membership plan',
            'GymPaymentConnection' => 'Payment connection',
            // A user row can be a member or a staff account, so stay neutral.
            'User' => 'Account',
            default => trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $model) ?? $model),
        };
    }

    private function activityDetail(AuditLog $entry): string
    {
        $notes = trim((string) $entry->notes);
        if ($notes !== '') {
            return $notes;
        }

        $changed = $this->changedFields($entry);
        if ($changed === []) {
            return '—';
        }

        $labels = array_map(
            fn (string $field) => ucfirst(str_replace('_', ' ', $field)),
            array_slice($changed, 0, 3)
        );

        $extra = count($changed) - count($labels);

        return implode(', ', $labels).($extra > 0 ? ' and '.$extra.' more' : '');
    }

    /**
     * Fields whose stored value actually differs. Both sides are flattened to
     * strings first so `1` and `true`, or a date and its stored form, do not
     * read as an edit.
     *
     * @return array<int, string>
     */
    private function changedFields(AuditLog $entry): array
    {
        $old = $entry->old_values ?? [];
        $new = $entry->new_values ?? [];

        $changed = [];
        foreach (array_keys($new) as $field) {
            if (in_array($field, self::HIDDEN_AUDIT_FIELDS, true) || ! array_key_exists($field, $old)) {
                continue;
            }

            if ($this->flatten($old[$field]) !== $this->flatten($new[$field])) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    private function flatten(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return json_encode($value) ?: '';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        return trim((string) $value);
    }

    // ── Cache refresh ───────────────────────────────────────────────────────

    /**
     * Drop the cached dashboard, reporting and analytics figures for this gym
     * so the next page load recalculates them from the database.
     */
    public function refreshCachedFigures(Gym $gym): void
    {
        if (Cache::getStore() instanceof TaggableStore) {
            Cache::tags(['reporting', 'dashboard', 'analytics'])->flush();

            return;
        }

        // File and database stores cannot tag, so ReportingService bakes the tag
        // list into the key. Forget both spellings of every key we can name.
        foreach (self::REFRESHABLE_KEY_TEMPLATES as $template) {
            $key = sprintf($template, $gym->id);

            Cache::forget($key);
            Cache::forget('tags:reporting|dashboard:'.$key);
            Cache::forget('tags:reporting:'.$key);
            Cache::forget('tags:analytics:'.$key);
        }
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    private function timezone(Gym $gym): string
    {
        $timezone = trim((string) $gym->timezone);

        return $timezone !== '' ? $timezone : (string) config('app.timezone', 'UTC');
    }

    private function currencyLabel(Gym $gym): string
    {
        $currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));
        $symbol = trim($this->currencySymbol($currency));

        return $symbol === $currency ? $currency : $currency.' ('.$symbol.')';
    }

    private function currencySymbol(string $currency): string
    {
        return match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };
    }

    private function localeLabel(string $locale): string
    {
        $labels = config('localization.locale_labels', []);
        $labels = is_array($labels) ? $labels : [];

        $exact = $labels[$locale] ?? null;
        if (is_string($exact) && trim($exact) !== '') {
            return $exact;
        }

        // en_GB and en-GB both fall back to the base language plus the region.
        $parts = preg_split('/[_-]/', $locale) ?: [];
        $base = strtolower((string) ($parts[0] ?? $locale));
        $region = isset($parts[1]) ? strtoupper((string) $parts[1]) : '';
        $baseLabel = $labels[$base] ?? null;

        if (! is_string($baseLabel) || trim($baseLabel) === '') {
            return strtoupper($locale);
        }

        return $region === '' ? $baseLabel : $baseLabel.' ('.$region.')';
    }

    private function membersLabel(Gym $gym, ?int $memberLimit): string
    {
        // The same count the member cap is checked against (Gym::memberSlotsLeft).
        $count = $gym->memberCountForLimit();

        return $memberLimit === null
            ? number_format($count)
            : number_format($count).' of '.number_format($memberLimit);
    }

    private function packageLabel(GymPackage $package): string
    {
        $name = trim((string) $package->name);
        $period = $this->billingPeriodLabel((string) $package->billing_period);

        return $period === '' ? $name : $name.' ('.$period.')';
    }

    private function billingPeriodLabel(string $period): string
    {
        return match (strtolower($period)) {
            'monthly', 'month' => 'Monthly',
            'yearly', 'year', 'annual' => 'Yearly',
            'weekly', 'week' => 'Weekly',
            '' => '',
            default => ucfirst($period),
        };
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            User::ROLE_GYM_OWNER => 'Owner',
            User::ROLE_GYM_MANAGER => 'Manager',
            User::ROLE_GYM_FRONT_DESK => 'Front desk',
            User::ROLE_GYM_COACH => 'Coach',
            User::ROLE_MEMBER => 'Member',
            User::ROLE_SOFTWARE_ADMIN => 'Support',
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }

    private function displayName(User $user): string
    {
        $name = trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
        if ($name !== '') {
            return $name;
        }

        $fallback = trim((string) $user->name);

        return $fallback !== '' ? $fallback : (string) $user->email;
    }

    private function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
        if ($parts === []) {
            return '?';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
